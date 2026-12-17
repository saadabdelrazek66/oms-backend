<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceClockService;
use App\Modules\Finance\Services\SalaryProcessingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AttendanceStep7SecurityAuditTest extends TestCase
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

    public function test_unauthenticated_and_idor_and_privilege_escalation_are_blocked(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00'));

        // 1. Unauthenticated requests rejected
        $this->getJson('/api/attendance/my-status')->assertStatus(401);
        $this->getJson('/api/attendance/team/live')->assertStatus(401);

        $empA = User::factory()->create(['role' => Role::EMPLOYEE]);
        $empB = User::factory()->create(['role' => Role::EMPLOYEE]);
        $this->grantPermissions($empA, ['attendance.clock', 'attendance.view_own']);
        $this->grantPermissions($empB, ['attendance.clock', 'attendance.view_own']);

        $deviceB = AttendanceDevice::create([
            'user_id' => $empB->id,
            'device_fingerprint' => 'empb-device-fp-1234',
            'device_label' => 'Emp B Laptop',
            'status' => DeviceStatus::APPROVED->value,
        ]);

        $recordB = AttendanceRecord::create([
            'user_id' => $empB->id,
            'work_date' => '2026-12-11',
            'work_type_snapshot' => 'onsite',
            'check_in_at' => '2026-12-11 09:00:00',
            'device_id' => $deviceB->id,
            'status' => AttendanceStatus::PRESENT->value,
        ]);

        $checkB = AttendancePresenceCheck::create([
            'attendance_record_id' => $recordB->id,
            'user_id' => $empB->id,
            'challenge_code' => 'AB12CD',
            'dispatched_at' => '2026-12-11 09:45:00',
            'expires_at' => '2026-12-11 09:59:00',
            'status' => PresenceCheckStatus::PENDING->value,
        ]);

        // 2. Service-level IDOR guard on submitRegularization
        try {
            app(AttendanceClockService::class)->submitRegularization(
                $empA,
                $recordB,
                Carbon::parse('2026-12-11 17:00:00'),
                'محاولة تعديل سجل زميل'
            );
            $this->fail('Expected ValidationException when Employee A regularizes Employee B record.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('record', $e->errors());
        }

        // 3. HTTP-level IDOR checks as Employee A against Employee B resources
        Sanctum::actingAs($empA);

        $this->postJson("/api/attendance/records/{$recordB->id}/regularize", [
            'requested_check_out_at' => '2026-12-11 17:00:00',
            'regularization_reason' => 'سبب تجريبي طويل',
        ])->assertStatus(422);

        $this->postJson("/api/attendance/presence-checks/{$checkB->id}/respond", [
            'challenge_code' => 'AB12CD',
        ])->assertStatus(422);

        $this->postJson("/api/attendance/my-devices/{$deviceB->id}/webauthn", [
            'challenge_id' => '00000000-0000-0000-0000-000000000000',
            'webauthn_credential_id' => 'cred-idor-test',
            'webauthn_public_key' => str_repeat('A', 64),
            'client_data_json' => base64_encode('{"challenge":"x"}'),
        ])->assertStatus(404);

        // 4. Plain employee blocked from admin endpoints
        $this->getJson('/api/attendance/team/live')->assertStatus(403);
        $this->getJson('/api/attendance/devices')->assertStatus(403);
        $this->getJson('/api/attendance/fraud-flags')->assertStatus(403);
        $this->getJson('/api/attendance/month-locks')->assertStatus(403);
        $this->postJson('/api/attendance/month-locks', ['month' => '2026-12'])->assertStatus(403);
        $this->postJson('/api/attendance/locations', [
            'name' => 'Rogue Branch',
            'gps_lat' => 30.0,
            'gps_lng' => 31.0,
            'geofence_radius_meters' => 100,
        ])->assertStatus(403);
    }

    public function test_sensitive_credentials_and_challenge_codes_never_leak_and_excel_neutralizes_formulas(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-12 14:00:00'));

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $this->grantPermissions($manager, ['attendance.view_team', 'attendance.manage_reviews']);

        $employee = User::factory()->create([
            'name' => '=SUM(1,2) Malicious Employee',
            'job_title' => '+cmd|\' /C calc\'!A0',
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'salary' => 6000,
        ]);
        $this->grantPermissions($employee, ['attendance.clock', 'attendance.view_own']);

        $secretPubKey = "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEFAKEKEYSECRET999\n-----END PUBLIC KEY-----";
        $device = AttendanceDevice::create([
            'user_id' => $employee->id,
            'device_fingerprint' => 'sec-audit-fp-001',
            'device_label' => 'Audit Laptop',
            'webauthn_credential_id' => 'cred-sec-audit-001',
            'webauthn_public_key' => $secretPubKey,
            'webauthn_public_key_alg' => -7,
            'status' => DeviceStatus::APPROVED->value,
        ]);

        $record = AttendanceRecord::create([
            'user_id' => $employee->id,
            'work_date' => '2026-12-12',
            'work_type_snapshot' => 'remote',
            'check_in_at' => '2026-12-12 09:00:00',
            'device_id' => $device->id,
            'status' => AttendanceStatus::PRESENT->value,
            'resolution_notes' => '@HYPERLINK("http://evil.test","click")',
        ]);

        $secretCode = 'H7K9M2';
        AttendancePresenceCheck::create([
            'attendance_record_id' => $record->id,
            'user_id' => $employee->id,
            'challenge_code' => $secretCode,
            'challenge_payload' => ['secret_nonce' => 'DO_NOT_LEAK_NONCE'],
            'dispatched_at' => '2026-12-12 13:55:00',
            'expires_at' => '2026-12-12 14:15:00',
            'status' => PresenceCheckStatus::PENDING->value,
        ]);

        Sanctum::actingAs($employee);

        $statusRes = $this->getJson('/api/attendance/my-status')->assertStatus(200);
        $this->assertStringNotContainsString($secretCode, (string) $statusRes->getContent());
        $this->assertStringNotContainsString('DO_NOT_LEAK_NONCE', (string) $statusRes->getContent());
        $this->assertNotEmpty($statusRes->json('data.pending_presence_check.challenge_svg_data_uri'));

        $devicesRes = $this->getJson('/api/attendance/my-devices')->assertStatus(200);
        $this->assertStringNotContainsString('FAKEKEYSECRET999', (string) $devicesRes->getContent());
        $this->assertTrue((bool) $devicesRes->json('data.devices.0.has_webauthn_public_key'));

        $recordsRes = $this->getJson('/api/attendance/my-records?month=2026-12')->assertStatus(200);
        $this->assertStringNotContainsString($secretCode, (string) $recordsRes->getContent());

        // Check Excel formula injection protection (cell types must stay TYPE_STRING, never TYPE_FORMULA)
        Sanctum::actingAs($manager);
        $excelRes = $this->get("/api/attendance/reports/monthly/export?month=2026-12&user_id={$employee->id}")
            ->assertStatus(200);

        $tmp = tempnam(sys_get_temp_dir(), 'att_sec_') . '.xlsx';
        file_put_contents($tmp, $excelRes->streamedContent());
        $book = IOFactory::load($tmp);

        $summarySheet = $book->getSheet(0);
        $empRow = null;
        for ($r = 8; $r <= 50; $r++) {
            if (str_contains((string) $summarySheet->getCell("A{$r}")->getValue(), 'Malicious Employee')) {
                $empRow = $r;
                break;
            }
        }
        $this->assertNotNull($empRow, 'Expected malicious-named employee row in exported Excel.');
        $this->assertSame(DataType::TYPE_STRING, $summarySheet->getCell("A{$empRow}")->getDataType());
        $this->assertSame(DataType::TYPE_STRING, $summarySheet->getCell("B{$empRow}")->getDataType());

        $dailySheet = $book->getSheet(1);
        $this->assertSame(DataType::TYPE_STRING, $dailySheet->getCell('M4')->getDataType());

        @unlink($tmp);
    }

    public function test_full_end_to_end_shift_presence_payroll_and_month_lock_lifecycle(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-15 09:00:00'));

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $this->grantPermissions($manager, [
            'attendance.view_team',
            'attendance.manage_reviews',
            'attendance.manage_settings',
        ]);

        $employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
            'daily_work_hours' => 8,
            'salary' => 9000,
        ]);
        $this->grantPermissions($employee, ['attendance.clock', 'attendance.view_own']);

        $fp = 'e2e-emp-device-99';
        Sanctum::actingAs($employee);

        // 1. Check in on time (remote)
        $checkInRes = $this->postJson('/api/attendance/check-in', [
            'device_fingerprint' => $fp,
            'device_label' => 'E2E Laptop',
        ])->assertStatus(201);
        $recordId = (int) $checkInRes->json('data.record.id');

        // 2. Break start & end after 15 mins
        Carbon::setTestNow(Carbon::parse('2026-12-15 12:00:00'));
        $this->postJson('/api/attendance/breaks/start', ['notes' => 'استراحة'], ['X-Device-Fingerprint' => $fp])
            ->assertStatus(201);

        Carbon::setTestNow(Carbon::parse('2026-12-15 12:15:00'));
        $this->postJson('/api/attendance/breaks/end', [], ['X-Device-Fingerprint' => $fp])
            ->assertStatus(200);

        // 3. Manager dispatches random presence check & employee confirms with hidden DB code
        Sanctum::actingAs($manager);
        $dispatchRes = $this->postJson("/api/attendance/records/{$recordId}/dispatch-presence-check")
            ->assertStatus(201);
        $checkId = (int) $dispatchRes->json('data.presence_check.id');
        $dbCode = (string) AttendancePresenceCheck::findOrFail($checkId)->challenge_code;

        Sanctum::actingAs($employee);
        $this->postJson("/api/attendance/presence-checks/{$checkId}/respond", [
            'challenge_code' => $dbCode,
        ], ['X-Device-Fingerprint' => $fp])->assertStatus(200);

        // 4. Heartbeat telemetry & Check-out with 45 min overtime
        Carbon::setTestNow(Carbon::parse('2026-12-15 17:45:00'));
        $this->postJson('/api/attendance/heartbeat', [
            'had_dom_activity' => true,
        ], ['X-Device-Fingerprint' => $fp])->assertStatus(200);

        $this->postJson('/api/attendance/check-out', [], ['X-Device-Fingerprint' => $fp])
            ->assertStatus(200)
            ->assertJsonPath('data.record.break_minutes', 15)
            ->assertJsonPath('data.record.overtime_minutes', 45);

        // 5. Manager views timeline & verifies payroll sheet & locks month
        Sanctum::actingAs($manager);
        $timelineRes = $this->getJson("/api/attendance/records/{$recordId}/timeline")
            ->assertStatus(200);
        $this->assertStringNotContainsString($dbCode, (string) $timelineRes->getContent());
        $this->assertGreaterThanOrEqual(5, count($timelineRes->json('data.events')));

        $payrollSheet = app(SalaryProcessingService::class)->getMonthlyPayrollSheet('2026-12');
        $empPayrollItem = collect($payrollSheet['payroll_items'])->firstWhere('user_id', $employee->id);
        $this->assertNotNull($empPayrollItem);
        $this->assertArrayHasKey('attendance_deduction_estimate', $empPayrollItem);

        // 6. Lock month & confirm subsequent mutation fails
        $this->postJson('/api/attendance/month-locks', ['month' => '2026-12'])->assertStatus(201);
        $this->postJson("/api/attendance/records/{$recordId}/resolve", [
            'resolution_type' => 'mark_present',
            'status' => AttendanceStatus::PRESENT->value,
        ])->assertStatus(422);
    }
}
