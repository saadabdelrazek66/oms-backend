<?php

namespace Tests\Feature\Attendance;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceAntiFraudService;
use App\Modules\Attendance\Services\AttendanceDeviceService;
use App\Modules\Attendance\Services\AttendanceGeoIpService;
use App\Modules\Attendance\Services\AttendancePolicyService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AttendanceStep2ServicesTest extends TestCase
{
    use DatabaseTransactions;

    private AttendanceGeoIpService $geoIpService;
    private AttendanceDeviceService $deviceService;
    private AttendanceAntiFraudService $antiFraudService;
    private AttendancePolicyService $policyService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->geoIpService = app(AttendanceGeoIpService::class);
        $this->deviceService = app(AttendanceDeviceService::class);
        $this->antiFraudService = app(AttendanceAntiFraudService::class);
        $this->policyService = app(AttendancePolicyService::class);
    }

    public function test_geo_ip_matching_haversine_and_onsite_modes(): void
    {
        $this->assertTrue($this->geoIpService->ipMatchesList('192.168.10.42', ['192.168.10.0/24']));
        $this->assertFalse($this->geoIpService->ipMatchesList('192.168.11.42', ['192.168.10.0/24']));
        $this->assertTrue($this->geoIpService->ipMatchesList('41.33.12.9', ['41.33.12.9']));
        $this->assertTrue($this->geoIpService->ipMatchesList('10.20.5.77', ['10.20.*']));

        // Cairo office coords vs ~50m away vs ~5km away
        $officeLat = 30.044420;
        $officeLng = 31.235712;
        $nearDistance = $this->geoIpService->calculateDistanceMeters($officeLat, $officeLng, 30.044800, 31.235900);
        $this->assertLessThan(100, $nearDistance);

        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'office_latitude' => $officeLat,
            'office_longitude' => $officeLng,
            'office_radius_meters' => 150,
            'max_gps_accuracy_meters' => 200,
            'allowed_office_ips' => ['41.33.50.10'],
        ])->save();

        // EITHER mode: office IP passes even without GPS
        $policy->onsite_verification_mode = OnsiteVerificationMode::EITHER;
        $ipOnlyPass = $this->geoIpService->verifyOnsite($policy, '41.33.50.10', null, null, null);
        $this->assertTrue($ipOnlyPass['passed']);
        $this->assertSame('office_ip', $ipOnlyPass['verification_method']);

        // GPS accuracy suspicious (>200m) prevents GPS match
        $badAccuracy = $this->geoIpService->verifyOnsite($policy, '197.1.1.1', 30.044800, 31.235900, 900);
        $this->assertFalse($badAccuracy['passed']);
        $this->assertTrue($badAccuracy['gps_accuracy_suspicious']);

        // BOTH mode requires both IP and valid GPS
        $policy->onsite_verification_mode = OnsiteVerificationMode::BOTH;
        $missingIp = $this->geoIpService->verifyOnsite($policy, '197.1.1.1', 30.044800, 31.235900, 25);
        $this->assertFalse($missingIp['passed']);

        $bothOk = $this->geoIpService->verifyOnsite($policy, '41.33.50.10', 30.044800, 31.235900, 25);
        $this->assertTrue($bothOk['passed']);
        $this->assertSame('office_ip+gps', $bothOk['verification_method']);

        // IP_ONLY ignores GPS proximity
        $policy->onsite_verification_mode = OnsiteVerificationMode::IP_ONLY;
        $ipOnlyFail = $this->geoIpService->verifyOnsite($policy, '197.1.1.1', 30.044420, 31.235712, 10);
        $this->assertFalse($ipOnlyFail['passed']);
    }

    public function test_device_binding_workflow_and_collision_detection(): void
    {
        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'require_device_binding' => true,
            'auto_approve_first_device' => true,
        ])->save();

        $userA = User::factory()->create(['role' => 'employee']);
        $userB = User::factory()->create(['role' => 'employee']);
        $manager = User::factory()->create(['role' => 'manager']);

        // 1st device for userA auto-approved
        $first = $this->deviceService->resolveDeviceForUser($userA, $policy, 'fp-alpha-111', [
            'device_label' => 'Chrome Laptop',
            'ip' => '41.10.10.1',
        ]);
        $this->assertTrue($first['allowed']);
        $this->assertTrue($first['auto_approved']);
        $this->assertSame(DeviceStatus::APPROVED, $first['device']->status);

        // 2nd device for userA stays pending and is blocked until approved
        $second = $this->deviceService->resolveDeviceForUser($userA, $policy, 'fp-beta-222', [
            'device_label' => 'Safari Phone',
            'ip' => '41.10.10.2',
        ]);
        $this->assertFalse($second['allowed']);
        $this->assertFalse($second['auto_approved']);
        $this->assertSame(DeviceStatus::PENDING, $second['device']->status);

        // Approve 2nd device -> allowed
        $this->deviceService->approveDevice($second['device'], $manager);
        $secondRetry = $this->deviceService->resolveDeviceForUser($userA, $policy, 'fp-beta-222');
        $this->assertTrue($secondRetry['allowed']);

        // userB uses userA's fingerprint -> collision detected!
        $collision = $this->deviceService->resolveDeviceForUser($userB, $policy, 'fp-alpha-111');
        $this->assertCount(1, $collision['colliding_users']);
        $this->assertSame($userA->id, $collision['colliding_users']->first()->user_id);

        // Revoke device -> denied even if binding off? revoked is always blocked
        $this->deviceService->revokeDevice($first['device'], $manager);
        $revokedAttempt = $this->deviceService->resolveDeviceForUser($userA, $policy, 'fp-alpha-111');
        $this->assertFalse($revokedAttempt['allowed']);
    }

    public function test_anti_fraud_flags_shared_ip_gps_jump_and_score_restoration(): void
    {
        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'allowed_office_ips' => ['198.51.100.1'],
            'max_gps_accuracy_meters' => 150,
        ])->save();

        $manager = User::factory()->create(['role' => 'manager']);
        $userA = User::factory()->create(['role' => 'employee', 'work_type' => WorkType::REMOTE]);
        $userB = User::factory()->create(['role' => 'employee', 'work_type' => WorkType::REMOTE]);

        // userA checked in from Cairo earlier, same external IP as userB
        AttendanceDevice::create([
            'user_id' => $userA->id,
            'device_fingerprint' => 'shared-fp-xyz',
            'status' => DeviceStatus::APPROVED,
        ]);

        AttendanceRecord::create([
            'user_id' => $userA->id,
            'work_date' => '2026-12-06',
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => now()->subMinutes(20),
            'check_in_ip' => '154.178.99.5',
            'status' => AttendanceStatus::PRESENT,
        ]);

        // userB also had a previous check-in in Cairo 10 minutes ago, now claims Alexandria (~180 km away)
        AttendanceRecord::create([
            'user_id' => $userB->id,
            'work_date' => '2026-12-05',
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => now()->subMinutes(10),
            'check_in_lat' => 30.0444,
            'check_in_lng' => 31.2357,
            'status' => AttendanceStatus::PRESENT,
        ]);

        $recordB = AttendanceRecord::create([
            'user_id' => $userB->id,
            'work_date' => '2026-12-06',
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => now(),
            'check_in_ip' => '154.178.99.5',
            'check_in_lat' => 31.2001,
            'check_in_lng' => 29.9187,
            'gps_accuracy_meters' => 450,
            'status' => AttendanceStatus::PRESENT,
        ]);

        $collidingUsers = $this->deviceService->findOtherUsersWithFingerprint($userB->id, 'shared-fp-xyz');
        $flags = $this->antiFraudService->evaluateCheckInAnomalies($recordB, $policy, [
            'colliding_users' => $collidingUsers,
        ]);

        $flagTypes = collect($flags)->map(fn ($f) => $f->flag_type)->all();
        $this->assertContains(FraudFlagType::SAME_DEVICE_COLLISION, $flagTypes);
        $this->assertContains(FraudFlagType::SHARED_IP_COLLISION, $flagTypes);
        $this->assertContains(FraudFlagType::IMPOSSIBLE_GPS_JUMP, $flagTypes);
        $this->assertContains(FraudFlagType::GPS_LOW_ACCURACY, $flagTypes);

        // 100 - (35 + 15 + 30 + 15) = 5
        $this->assertSame(5, $recordB->fresh()->verification_score);

        // Resolving flags restores the score incrementally
        foreach ($flags as $flag) {
            $this->antiFraudService->resolveFlag($flag, $manager, 'تم التحقق');
        }
        $this->assertSame(100, $recordB->fresh()->verification_score);
    }

    public function test_policy_service_validates_ips_and_bounds(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);

        $updated = $this->policyService->update([
            'office_name' => 'الفرع الرئيسي - المعادي',
            'allowed_office_ips' => [' 41.33.10.1 ', '192.168.1.0/24', '41.33.10.1'],
            'onsite_verification_mode' => 'both',
            'office_radius_meters' => 200,
        ], $manager);

        $this->assertSame('الفرع الرئيسي - المعادي', $updated->office_name);
        $this->assertSame(['41.33.10.1', '192.168.1.0/24'], $updated->allowed_office_ips);
        $this->assertSame(OnsiteVerificationMode::BOTH, $updated->onsite_verification_mode);
        $this->assertSame($manager->id, $updated->updated_by);

        $this->expectException(ValidationException::class);
        $this->policyService->update([
            'allowed_office_ips' => ['not-an-ip/99'],
        ], $manager);
    }
}
