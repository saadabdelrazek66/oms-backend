<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Modules\Attendance\Models\AttendanceLocation;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep2GeoSecurityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AttendancePermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function grantPermissions(User $user, array $codes): void
    {
        $ids = Permission::whereIn('code', $codes)->pluck('id')->all();
        $user->forceFill(['has_custom_permissions' => true])->save();
        $user->permissions()->sync($ids);
    }

    public function test_branch_locations_crud_validation_and_multi_branch_onsite_check_in_out(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 09:00:00'));

        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'office_name' => 'المقر الرئيسي',
            'office_latitude' => 30.044400,
            'office_longitude' => 31.235700,
            'office_radius_meters' => 150,
            'allowed_office_ips' => ['192.168.50.0/24'],
            'onsite_verification_mode' => OnsiteVerificationMode::BOTH,
            'require_device_binding' => true,
            'auto_approve_first_device' => true,
            'enforce_onsite_location_on_checkout' => true,
        ])->save();

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
        ]);
        $this->grantPermissions($emp, ['attendance.clock', 'attendance.view_own']);

        // Employee cannot create branch locations
        Sanctum::actingAs($emp);
        $this->postJson('/api/attendance/locations', [
            'name' => 'فرع غير مصرح',
            'radius_meters' => 150,
            'allowed_ips' => ['10.20.0.1'],
        ])->assertForbidden();

        // Manager creates Branch B & validates invalid inputs
        Sanctum::actingAs($manager);
        $this->postJson('/api/attendance/locations', [
            'name' => 'فرع ناقص',
            'radius_meters' => 150,
            'allowed_ips' => [],
        ])->assertStatus(422)->assertJsonValidationErrors(['allowed_ips']);

        $this->postJson('/api/attendance/locations', [
            'name' => 'فرع باطل',
            'latitude' => 0,
            'longitude' => 0,
            'radius_meters' => 150,
            'allowed_ips' => ['10.20.0.1'],
        ])->assertStatus(422)->assertJsonValidationErrors(['latitude']);

        $branchRes = $this->postJson('/api/attendance/locations', [
            'name' => 'فرع المهندسين',
            'code' => 'BR-GIZA',
            'latitude' => 30.060900,
            'longitude' => 31.200000,
            'radius_meters' => 200,
            'allowed_ips' => ['102.40.20.0/24'],
            'is_active' => true,
        ])->assertStatus(201);
        $branchId = (int) $branchRes->json('data.location.id');

        $inactiveBranch = AttendanceLocation::create([
            'name' => 'فرع موقوف',
            'code' => 'BR-OFF',
            'latitude' => 30.100000,
            'longitude' => 31.300000,
            'radius_meters' => 200,
            'allowed_ips' => ['102.99.0.0/24'],
            'is_active' => false,
        ]);

        // Update policy strict checkout flag cleanly
        $this->putJson('/api/attendance/policy', [
            'enforce_onsite_location_on_checkout' => true,
        ])->assertOk()->assertJsonPath('data.policy.enforce_onsite_location_on_checkout', true);

        Sanctum::actingAs($emp);

        // Inactive branch rejected
        $this->withServerVariables(['REMOTE_ADDR' => '102.99.0.10'])
            ->postJson('/api/attendance/check-in', [
                'device_fingerprint' => 'geo-branch-fp-01',
                'lat' => 30.100000,
                'lng' => 31.300000,
                'gps_accuracy_meters' => 15,
            ])->assertStatus(422)->assertJsonValidationErrors(['location']);

        // Check in at active Branch B succeeds and records check_in_location_id
        $inRes = $this->withServerVariables(['REMOTE_ADDR' => '102.40.20.55'])
            ->postJson('/api/attendance/check-in', [
                'device_fingerprint' => 'geo-branch-fp-01',
                'lat' => 30.060900,
                'lng' => 31.200000,
                'gps_accuracy_meters' => 15,
            ])->assertStatus(201);

        $inRes->assertJsonPath('data.record.check_in_location_id', $branchId)
            ->assertJsonPath('data.record.check_in_location.name', 'فرع المهندسين');

        // Checkout at Branch B succeeds and records check_out_location_id
        Carbon::setTestNow(Carbon::parse('2026-12-17 17:00:00'));
        $outRes = $this->withServerVariables(['REMOTE_ADDR' => '102.40.20.55'])
            ->withHeader('X-Device-Fingerprint', 'geo-branch-fp-01')
            ->postJson('/api/attendance/check-out', [
                'lat' => 30.060900,
                'lng' => 31.200000,
                'gps_accuracy_meters' => 18,
            ])->assertOk();

        $outRes->assertJsonPath('data.record.check_out_location_id', $branchId)
            ->assertJsonPath('data.record.verification_score', 100);

        // Manager deletes unused inactive branch
        Sanctum::actingAs($manager);
        $this->deleteJson("/api/attendance/locations/{$inactiveBranch->id}")->assertOk();
    }

    public function test_mid_shift_heartbeat_and_strict_checkout_detect_offsite_and_gps_jump(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 09:00:00'));

        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'office_latitude' => 30.044400,
            'office_longitude' => 31.235700,
            'office_radius_meters' => 150,
            'allowed_office_ips' => ['192.168.50.0/24'],
            'onsite_verification_mode' => OnsiteVerificationMode::BOTH,
            'enforce_onsite_location_on_checkout' => true,
            'require_device_binding' => true,
            'auto_approve_first_device' => true,
        ])->save();

        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
        ]);
        $this->grantPermissions($emp, ['attendance.clock', 'attendance.view_own']);

        Sanctum::actingAs($emp);

        // Check in inside office
        $inRes = $this->withServerVariables(['REMOTE_ADDR' => '192.168.50.10'])
            ->postJson('/api/attendance/check-in', [
                'device_fingerprint' => 'mid-geo-fp-01',
                'lat' => 30.044400,
                'lng' => 31.235700,
                'gps_accuracy_meters' => 12,
            ])->assertStatus(201);
        $recordId = (int) $inRes->json('data.record.id');

        // 10 minutes later: heartbeat from external IP AND jumped GPS (~180 km to Alexandria!)
        Carbon::setTestNow(Carbon::parse('2026-12-17 09:10:00'));
        $hbRes = $this->withServerVariables(['REMOTE_ADDR' => '41.50.60.70'])
            ->withHeader('X-Device-Fingerprint', 'mid-geo-fp-01')
            ->postJson('/api/attendance/heartbeat', [
                'is_active' => true,
                'idle_seconds' => 0,
                'lat' => 31.200100,
                'lng' => 29.918700,
                'gps_accuracy_meters' => 20,
            ])->assertOk();

        $flags = collect($hbRes->json('data.record.fraud_flags'))->pluck('flag_type')->all();
        $this->assertContains(FraudFlagType::MID_SHIFT_OUTSIDE_OFFICE->value, $flags);
        $this->assertContains(FraudFlagType::IMPOSSIBLE_GPS_JUMP->value, $flags);

        // Strict checkout from external IP / outside GPS is blocked (422)
        Carbon::setTestNow(Carbon::parse('2026-12-17 17:00:00'));
        $this->withServerVariables(['REMOTE_ADDR' => '41.50.60.70'])
            ->withHeader('X-Device-Fingerprint', 'mid-geo-fp-01')
            ->postJson('/api/attendance/check-out', [
                'lat' => 29.950000,
                'lng' => 31.100000,
                'gps_accuracy_meters' => 20,
            ])->assertStatus(422)->assertJsonValidationErrors(['location']);

        // Record stays open until employee checks out inside office
        $this->assertNull(AttendanceRecord::findOrFail($recordId)->check_out_at);

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.50.10'])
            ->withHeader('X-Device-Fingerprint', 'mid-geo-fp-01')
            ->postJson('/api/attendance/check-out', [
                'lat' => 30.044400,
                'lng' => 31.235700,
                'gps_accuracy_meters' => 15,
            ])->assertOk();
    }

    public function test_remote_peers_at_active_branch_ip_are_exempt_from_shared_ip_fraud_flag(): void
    {
        AttendancePolicy::current()->forceFill([
            'allowed_office_ips' => ['192.168.50.1'],
            'require_webauthn_for_remote' => false,
            'require_device_binding' => true,
            'auto_approve_first_device' => true,
        ])->save();

        AttendanceLocation::create([
            'name' => 'فرع الساحل',
            'latitude' => 30.1234,
            'longitude' => 31.4321,
            'radius_meters' => 200,
            'allowed_ips' => ['102.44.88.10'],
            'is_active' => true,
        ]);

        $r1 = User::factory()->create(['role' => Role::EMPLOYEE, 'work_type' => WorkType::REMOTE]);
        $r2 = User::factory()->create(['role' => Role::EMPLOYEE, 'work_type' => WorkType::REMOTE]);
        $this->grantPermissions($r1, ['attendance.clock']);
        $this->grantPermissions($r2, ['attendance.clock']);

        Sanctum::actingAs($r1);
        $this->withServerVariables(['REMOTE_ADDR' => '102.44.88.10'])
            ->postJson('/api/attendance/check-in', ['device_fingerprint' => 'rem-branch-ip-1'])
            ->assertStatus(201);

        Sanctum::actingAs($r2);
        $res2 = $this->withServerVariables(['REMOTE_ADDR' => '102.44.88.10'])
            ->postJson('/api/attendance/check-in', ['device_fingerprint' => 'rem-branch-ip-2'])
            ->assertStatus(201);

        $this->assertSame(100, (int) $res2->json('data.record.verification_score'));
        $this->assertCount(0, $res2->json('data.flags'));
    }
}
