<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Department;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendanceFraudFlag;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceClockService;
use App\Modules\Attendance\Services\AttendanceMaintenanceService;
use App\Modules\Attendance\Services\AttendancePresenceService;
use App\Modules\Attendance\Services\WebAuthnVerificationService;
use App\Modules\Finance\Services\SalaryProcessingService;
use App\Modules\Leaves\Database\Seeders\LeavePermissionSeeder;
use App\Modules\Leaves\Database\Seeders\LeaveTypeSeeder;
use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveBalance;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Models\LeaveType;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceFullIntegrationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AttendancePermissionSeeder::class);
        $this->seed(LeavePermissionSeeder::class);
        $this->seed(LeaveTypeSeeder::class);
    }

    private function grantPermissions(User $user, array $codes): void
    {
        $ids = Permission::whereIn('code', $codes)->pluck('id')->all();
        $user->forceFill(['has_custom_permissions' => true])->save();
        $user->permissions()->sync($ids);
    }

    public function test_end_to_end_attendance_leaves_payroll_anti_fraud_and_validation(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);

        $dept = Department::create([
            'name' => 'E2E Attendance Dept',
            'weekend_days' => ['friday', 'saturday'],
        ]);

        // Salaried onsite employee (salary 9000 -> daily rate 300.00)
        $onsiteEmp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
            'salary' => 9000,
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
            'daily_work_hours' => 8,
            'hire_date' => '2026-01-01',
        ]);
        $onsiteEmp->departments()->attach($dept->id, ['is_primary' => true]);
        $this->grantPermissions($onsiteEmp, ['attendance.clock', 'attendance.view_own', 'leaves.view_own', 'leaves.apply']);

        // Salaried remote employee
        $remoteEmp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'salary' => 6000,
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
            'daily_work_hours' => 8,
            'hire_date' => '2026-01-01',
        ]);
        $remoteEmp->departments()->attach($dept->id, ['is_primary' => true]);
        $this->grantPermissions($remoteEmp, ['attendance.clock', 'attendance.view_own', 'leaves.view_own', 'leaves.apply']);

        // Initialize Annual Balance for onsiteEmp in 2026
        $annualType = LeaveType::where('code', 'annual')->firstOrFail();
        $unpaidType = LeaveType::where('code', 'unpaid')->firstOrFail();
        LeaveBalance::create([
            'user_id' => $onsiteEmp->id,
            'leave_type_id' => $annualType->id,
            'year' => 2026,
            'allocated_days' => 21,
            'used_days' => 0,
            'pending_days' => 0,
            'adjusted_days' => 0,
        ]);

        // ============================================================
        // 1. POLICY & VALIDATION GATES
        // ============================================================
        Sanctum::actingAs($onsiteEmp);
        $this->putJson('/api/attendance/policy', ['office_radius_meters' => 150])->assertForbidden();

        Sanctum::actingAs($manager);
        $this->putJson('/api/attendance/policy', [
            'onsite_verification_mode' => 'both',
            'allowed_office_ips' => ['192.168.50.0/24'],
            'office_latitude' => null,
            'office_longitude' => null,
        ])->assertStatus(422)->assertJsonValidationErrors(['office_latitude']);

        $this->putJson('/api/attendance/policy', [
            'office_name' => 'E2E HQ',
            'onsite_verification_mode' => 'both',
            'allowed_office_ips' => ['192.168.50.0/24', '41.40.10.20'],
            'office_latitude' => 30.044420,
            'office_longitude' => 31.235712,
            'office_radius_meters' => 150,
            'max_gps_accuracy_meters' => 200,
            'grace_minutes' => 15,
            'require_device_binding' => true,
            'auto_approve_first_device' => true,
            'require_webauthn_for_remote' => true,
            'idle_threshold_minutes' => 10,
            'remote_presence_checks_enabled' => false,
            'remote_presence_checks_count' => 3,
            'presence_check_timeout_minutes' => 10,
            'auto_close_incomplete_after_hours' => 14,
        ])->assertOk();

        // ============================================================
        // 2. ONSITE VERIFICATION (IP + GPS + ACCURACY + BREAKS)
        // ============================================================
        Sanctum::actingAs($onsiteEmp);

        // Bad/unpaired coordinates rejected at FormRequest level
        $this->postJson('/api/attendance/check-in', [
            'device_fingerprint' => 'e2e-onsite-fp-001',
            'lat' => 30.044420,
        ])->assertStatus(422)->assertJsonValidationErrors(['lng']);

        // Outside office IP blocked
        $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
            ->postJson('/api/attendance/check-in', [
                'device_fingerprint' => 'e2e-onsite-fp-001',
                'lat' => 30.044500,
                'lng' => 31.235800,
                'gps_accuracy_meters' => 25,
            ])->assertStatus(422)->assertJsonValidationErrors(['location']);

        // Valid IP but bad GPS accuracy (>200m) blocked in `both` mode
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.50.15'])
            ->postJson('/api/attendance/check-in', [
                'device_fingerprint' => 'e2e-onsite-fp-001',
                'lat' => 30.044500,
                'lng' => 31.235800,
                'gps_accuracy_meters' => 600,
            ])->assertStatus(422)->assertJsonValidationErrors(['location']);

        // Valid IP + accurate GPS within 150m succeeds -> auto-approves 1st device
        $onsiteCheckIn = $this->withServerVariables(['REMOTE_ADDR' => '192.168.50.15'])
            ->postJson('/api/attendance/check-in', [
                'device_fingerprint' => 'e2e-onsite-fp-001',
                'device_label' => 'Chrome Office Win',
                'lat' => 30.044500,
                'lng' => 31.235800,
                'gps_accuracy_meters' => 20,
            ])->assertStatus(201);

        $this->assertSame('office_ip+gps', $onsiteCheckIn->json('data.record.verification_method'));
        $this->assertSame(100, $onsiteCheckIn->json('data.record.verification_score'));

        // Duplicate check-in today rejected
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.50.15'])
            ->postJson('/api/attendance/check-in', [
                'device_fingerprint' => 'e2e-onsite-fp-001',
                'lat' => 30.044500,
                'lng' => 31.235800,
                'gps_accuracy_meters' => 20,
            ])->assertStatus(422);

        $this->withHeader('X-Device-Fingerprint', 'e2e-onsite-fp-001')
            ->postJson('/api/attendance/breaks/start', ['notes' => 'استراحة غداء'])
            ->assertStatus(201);
        $this->withHeader('X-Device-Fingerprint', 'e2e-onsite-fp-001')
            ->postJson('/api/attendance/breaks/end')
            ->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.50.15'])
            ->withHeader('X-Device-Fingerprint', 'e2e-onsite-fp-001')
            ->postJson('/api/attendance/check-out', [
                'lat' => 30.044500,
                'lng' => 31.235800,
                'gps_accuracy_meters' => 20,
            ])
            ->assertOk();

        // ============================================================
        // 3. REMOTE + WEBAUTHN + DEVICE BINDING + ANTI-FRAUD + PRESENCE
        // ============================================================
        Sanctum::actingAs($remoteEmp);

        // Missing WebAuthn rejected
        $this->withServerVariables(['REMOTE_ADDR' => '156.200.50.10'])
            ->postJson('/api/attendance/check-in', [
                'device_fingerprint' => 'e2e-remote-fp-001',
            ])->assertStatus(422)->assertJsonValidationErrors(['webauthn_verified']);

        // Bind real ECDSA keypair on approved devices for remoteEmp and peerRemote
        $remoteEc = $this->createEcDeviceAndBind($remoteEmp, 'e2e-remote-fp-001', 'cred-remote-e2e-01', 'Edge Remote Laptop');
        $remoteAssertion1 = $this->issueSignedAssertionViaApi('e2e-remote-fp-001', 'cred-remote-e2e-01', $remoteEc['key'], 1);

        $remoteIn = $this->withServerVariables(['REMOTE_ADDR' => '156.200.50.10'])
            ->postJson('/api/attendance/check-in', array_merge([
                'device_fingerprint' => 'e2e-remote-fp-001',
                'device_label' => 'Edge Remote Laptop',
            ], $remoteAssertion1))->assertStatus(201);

        $remoteRecId = (int) $remoteIn->json('data.record.id');
        $remoteDevId = (int) $remoteIn->json('data.device.id');

        // Test device collision + shared IP collision on a 3rd remote peer using same IP and same fingerprint!
        $peerRemote = User::factory()->create(['role' => Role::EMPLOYEE, 'work_type' => WorkType::REMOTE]);
        $this->grantPermissions($peerRemote, ['attendance.clock']);
        Sanctum::actingAs($peerRemote);
        $peerEc = $this->createEcDeviceAndBind($peerRemote, 'e2e-remote-fp-001', 'cred-peer-e2e-02', 'Peer Remote Device');
        $peerAssertion = $this->issueSignedAssertionViaApi('e2e-remote-fp-001', 'cred-peer-e2e-02', $peerEc['key'], 1);

        $peerIn = $this->withServerVariables(['REMOTE_ADDR' => '156.200.50.10'])
            ->postJson('/api/attendance/check-in', array_merge([
                'device_fingerprint' => 'e2e-remote-fp-001',
            ], $peerAssertion))->assertStatus(201);

        $peerFlags = collect($peerIn->json('data.flags'))->pluck('flag_type')->all();
        $this->assertContains(FraudFlagType::SAME_DEVICE_COLLISION->value, $peerFlags);
        $this->assertContains(FraudFlagType::SHARED_IP_COLLISION->value, $peerFlags);
        // 100 - (35 + 15) = 50
        $this->assertSame(50, $peerIn->json('data.record.verification_score'));

        // Manager dispatches presence check for remoteEmp & resolves peer fraud flags
        Sanctum::actingAs($manager);
        $dispatchRes = $this->postJson("/api/attendance/records/{$remoteRecId}/dispatch-presence-check")->assertStatus(201);
        $checkId = (int) $dispatchRes->json('data.presence_check.id');
        $challengeCode = $dispatchRes->json('data.presence_check.challenge_code');

        // Wrong code rejected, empty rejected, valid cryptographic assertion confirmed
        Sanctum::actingAs($remoteEmp);
        $this->withHeader('X-Device-Fingerprint', 'e2e-remote-fp-001')
            ->postJson("/api/attendance/presence-checks/{$checkId}/respond", [])
            ->assertStatus(422)->assertJsonValidationErrors(['challenge_code']);
        $wrongPresenceAssertion = $this->issueSignedAssertionViaApi('e2e-remote-fp-001', 'cred-remote-e2e-01', $remoteEc['key'], 2);
        $this->withHeader('X-Device-Fingerprint', 'e2e-remote-fp-001')
            ->postJson("/api/attendance/presence-checks/{$checkId}/respond", array_merge([
                'challenge_code' => 'WRONG1',
            ], $wrongPresenceAssertion))
            ->assertStatus(422)->assertJsonValidationErrors(['challenge_code']);
        $validPresenceAssertion = $this->issueSignedAssertionViaApi('e2e-remote-fp-001', 'cred-remote-e2e-01', $remoteEc['key'], 3);
        $this->withHeader('X-Device-Fingerprint', 'e2e-remote-fp-001')
            ->postJson("/api/attendance/presence-checks/{$checkId}/respond", array_merge([
                'challenge_code' => $challengeCode,
            ], $validPresenceAssertion))
            ->assertOk()->assertJsonPath('data.presence_check.status', PresenceCheckStatus::CONFIRMED->value);

        // Manager resolves peer flags -> score restored to 100
        Sanctum::actingAs($manager);
        foreach ($peerIn->json('data.flags') as $flagRow) {
            $this->postJson("/api/attendance/fraud-flags/{$flagRow['id']}/resolve", [
                'resolution_note' => 'تم التحقق من عملهم من مكتب مشترك بشكل طارئ',
            ])->assertOk();
        }
        $this->assertSame(100, AttendanceRecord::findOrFail($peerIn->json('data.record.id'))->verification_score);

        // Approve a pending 2nd device vs revoke it
        $pendingDev = AttendanceDevice::create([
            'user_id' => $remoteEmp->id,
            'device_fingerprint' => 'e2e-second-dev-002',
            'status' => DeviceStatus::PENDING,
        ]);
        $this->postJson("/api/attendance/devices/{$pendingDev->id}/approve")
            ->assertOk()->assertJsonPath('data.device.status', DeviceStatus::APPROVED->value);
        $this->postJson("/api/attendance/devices/{$remoteDevId}/revoke")
            ->assertOk()->assertJsonPath('data.device.status', DeviceStatus::REVOKED->value);

        // ============================================================
        // 4. LEAVES + PAYROLL + MAINTENANCE SWEEP INTEGRATION (HISTORICAL MONTH)
        // ============================================================
        $clockService = app(AttendanceClockService::class);
        $maintenanceService = app(AttendanceMaintenanceService::class);
        $salaryService = app(SalaryProcessingService::class);

        // Pick a clean past working month window: 2026-11 (Sunday..Thursday working days)
        // 2026-11-01 (Sun): Unpaid leave (1 day) -> deduction = 300.00 from 9000 salary
        // 2026-11-02 (Mon): Half-day morning approved leave -> check in 13:05 => 0 late_minutes, HALF_DAY_LEAVE
        // 2026-11-03 (Tue): Official holiday -> check in 11:00 => 0 late_minutes
        // 2026-11-04 (Wed): Regular shift 09:25 - 17:00 (25m late, 455m worked)
        // 2026-11-05 (Thu): Stale forgotten checkout checked in 09:00 -> marked INCOMPLETE by sweep -> manually resolved
        // 2026-11-08 (Sun): Unexcused absence -> marked ABSENT by sweep
        LeaveRequest::create([
            'request_number' => 'LVR-E2E-UNPAID',
            'user_id' => $onsiteEmp->id,
            'leave_type_id' => $unpaidType->id,
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-01',
            'is_half_day' => false,
            'working_days_count' => 1,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'إجازة بدون أجر اختبارية',
        ]);

        // Full-day leave blocks check-in on 2026-11-01
        $unpaidSweep = $maintenanceService->markAbsencesForDate(Carbon::parse('2026-11-01'));
        $this->assertGreaterThanOrEqual(1, $unpaidSweep['marked_on_leave']);
        $this->assertDatabaseHas('attendance_records', [
            'user_id' => $onsiteEmp->id,
            'work_date' => '2026-11-01',
            'status' => AttendanceStatus::ON_LEAVE->value,
        ]);

        // Half-day morning leave on 2026-11-02 -> check-in 13:05 has 0 late minutes
        LeaveRequest::create([
            'request_number' => 'LVR-E2E-HALF',
            'user_id' => $onsiteEmp->id,
            'leave_type_id' => $annualType->id,
            'start_date' => '2026-11-02',
            'end_date' => '2026-11-02',
            'is_half_day' => true,
            'half_day_period' => HalfDayPeriod::MORNING,
            'working_days_count' => 0.5,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'نصف يوم صباحي',
        ]);

        $halfRes = $clockService->checkIn($onsiteEmp, [
            'device_fingerprint' => 'e2e-onsite-fp-001',
            'ip' => '192.168.50.15',
            'lat' => 30.0445,
            'lng' => 31.2358,
            'gps_accuracy_meters' => 15,
        ], Carbon::parse('2026-11-02 13:05:00'));
        $this->assertSame(AttendanceStatus::HALF_DAY_LEAVE, $halfRes['record']->status);
        $this->assertSame(0, $halfRes['record']->late_minutes);
        $clockService->checkOut($onsiteEmp, [
            'ip' => '192.168.50.15',
            'lat' => 30.0445,
            'lng' => 31.2358,
            'gps_accuracy_meters' => 15,
        ], Carbon::parse('2026-11-02 17:05:00'));

        // Public holiday on 2026-11-03 -> check-in at 11:00 has 0 lateness
        LeaveHoliday::create([
            'name' => 'عطلة نوفمبر التجريبية',
            'holiday_date' => '2026-11-03',
            'year' => 2026,
            'is_recurring' => false,
        ]);
        $holRes = $clockService->checkIn($onsiteEmp, [
            'device_fingerprint' => 'e2e-onsite-fp-001',
            'ip' => '192.168.50.15',
            'lat' => 30.0445,
            'lng' => 31.2358,
            'gps_accuracy_meters' => 15,
        ], Carbon::parse('2026-11-03 11:00:00'));
        $this->assertSame(0, $holRes['record']->late_minutes);
        $clockService->checkOut($onsiteEmp, [
            'ip' => '192.168.50.15',
            'lat' => 30.0445,
            'lng' => 31.2358,
            'gps_accuracy_meters' => 15,
        ], Carbon::parse('2026-11-03 15:00:00'));

        // Regular late workday on 2026-11-04 (09:25 -> 17:00 = 25m late, 455m worked)
        $clockService->checkIn($onsiteEmp, [
            'device_fingerprint' => 'e2e-onsite-fp-001',
            'ip' => '192.168.50.15',
            'lat' => 30.0445,
            'lng' => 31.2358,
            'gps_accuracy_meters' => 15,
        ], Carbon::parse('2026-11-04 09:25:00'));
        $clockService->checkOut($onsiteEmp, [
            'ip' => '192.168.50.15',
            'lat' => 30.0445,
            'lng' => 31.2358,
            'gps_accuracy_meters' => 15,
        ], Carbon::parse('2026-11-04 17:00:00'));

        // Forgotten checkout on 2026-11-05 -> sweep converts to INCOMPLETE -> manager resolves
        $incRes = $clockService->checkIn($onsiteEmp, [
            'device_fingerprint' => 'e2e-onsite-fp-001',
            'ip' => '192.168.50.15',
            'lat' => 30.0445,
            'lng' => 31.2358,
            'gps_accuracy_meters' => 15,
        ], Carbon::parse('2026-11-05 09:00:00'));

        $maintenanceService->closeIncompleteShifts(Carbon::parse('2026-11-06 05:00:00'));
        $this->assertSame(AttendanceStatus::INCOMPLETE, $incRes['record']->fresh()->status);

        Sanctum::actingAs($manager);
        $this->postJson("/api/attendance/records/{$incRes['record']->id}/resolve", [
            'check_out_at' => '2026-11-05 17:00:00',
            'resolution_type' => 'manual_checkout',
            'resolution_notes' => 'تم اعتماد الانصراف بعد مراجعة كاميرا المقر',
        ])->assertOk()->assertJsonPath('data.record.worked_minutes', 480);

        // Unexcused absence on 2026-11-08 via Artisan command
        $exitCode = Artisan::call('attendance:sweep', ['--date' => '2026-11-08']);
        $this->assertSame(0, $exitCode);
        $this->assertDatabaseHas('attendance_records', [
            'user_id' => $onsiteEmp->id,
            'work_date' => '2026-11-08',
            'status' => AttendanceStatus::ABSENT->value,
        ]);

        // Verify Payroll Sheet for 2026-11 connects Salaries + Leaves + Attendance cleanly!
        $payrollSheet = $salaryService->getMonthlyPayrollSheet('2026-11');
        $onsitePayroll = collect($payrollSheet['payroll_items'])->firstWhere('user_id', $onsiteEmp->id);

        $this->assertNotNull($onsitePayroll);
        $this->assertEquals(1.0, $onsitePayroll['unpaid_leave_days']);
        $this->assertSame('300.00', $onsitePayroll['unpaid_leave_deduction_estimate']);
        $this->assertNotNull($onsitePayroll['attendance_summary']);
        $this->assertSame(4, $onsitePayroll['attendance_summary']['present_days']);
        $this->assertSame(25, $onsitePayroll['attendance_summary']['total_late_minutes']);
        $this->assertGreaterThanOrEqual(1, $onsitePayroll['attendance_summary']['absent_days']);
        $this->assertEquals(1.0, $onsitePayroll['attendance_summary']['unpaid_leave_days']);
        $this->assertEquals(0.5, $onsitePayroll['attendance_summary']['paid_leave_days']);
        $this->assertSame(100, $onsitePayroll['attendance_summary']['avg_verification_score']);
    }

    private function createEcDeviceAndBind(User $user, string $fingerprint, string $credId, string $label): array
    {
        $cnf = getenv('OPENSSL_CONF') ?: 'C:/xampp/php/extras/ssl/openssl.cnf';
        $config = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        if (file_exists($cnf)) {
            $config['config'] = $cnf;
        }
        $key = openssl_pkey_new($config);
        $pem = openssl_pkey_get_details($key)['key'];

        $device = AttendanceDevice::updateOrCreate([
            'user_id' => $user->id,
            'device_fingerprint' => $fingerprint,
        ], [
            'device_label' => $label,
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
            'webauthn_credential_id' => $credId,
            'webauthn_public_key' => $pem,
            'webauthn_public_key_alg' => -7,
            'webauthn_sign_count' => 0,
        ]);

        return ['device' => $device, 'key' => $key, 'pem' => $pem];
    }

    private function issueSignedAssertionViaApi(string $fingerprint, string $credId, mixed $privateKey, int $signCount): array
    {
        $res = $this->postJson('/api/attendance/webauthn/challenge', [
            'purpose' => 'assertion',
            'device_fingerprint' => $fingerprint,
        ])->assertOk();

        $challengeId = $res->json('data.challenge_id');
        $challenge = $res->json('data.challenge');
        $clientDataRaw = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
        ]);
        $authDataRaw = hash('sha256', 'localhost', true) . "\x01" . pack('N', $signCount);
        $signedBytes = $authDataRaw . hash('sha256', $clientDataRaw, true);
        openssl_sign($signedBytes, $signatureRaw, $privateKey, OPENSSL_ALGO_SHA256);

        return [
            'webauthn_verified' => true,
            'webauthn_challenge_id' => $challengeId,
            'webauthn_credential_id' => $credId,
            'webauthn_client_data_json' => WebAuthnVerificationService::base64UrlEncode($clientDataRaw),
            'webauthn_authenticator_data' => WebAuthnVerificationService::base64UrlEncode($authDataRaw),
            'webauthn_signature' => WebAuthnVerificationService::base64UrlEncode($signatureRaw),
        ];
    }
}
