<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceBreak;
use App\Modules\Attendance\Models\AttendanceFraudFlag;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class AttendanceStep6ReportingAndTimelineTest extends TestCase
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

    public function test_record_timeline_returns_chronological_events_without_leaking_secrets(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 18:00:00'));

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $this->grantPermissions($manager, ['attendance.view_team', 'attendance.manage_reviews']);

        $employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
        ]);
        $this->grantPermissions($employee, ['attendance.clock', 'attendance.view_own']);

        $record = AttendanceRecord::create([
            'user_id' => $employee->id,
            'work_date' => '2026-12-08',
            'work_type_snapshot' => 'onsite',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => '2026-12-08 09:05:00',
            'check_out_at' => '2026-12-08 17:30:00',
            'check_in_ip' => '192.168.1.25',
            'check_out_ip' => '192.168.1.25',
            'worked_minutes' => 480,
            'break_minutes' => 25,
            'late_minutes' => 5,
            'overtime_minutes' => 30,
            'overtime_approved' => true,
            'verification_score' => 92,
            'status' => AttendanceStatus::LATE->value,
            'resolved_by' => $manager->id,
            'resolved_at' => '2026-12-08 17:45:00',
            'resolution_type' => 'manual_checkout',
            'resolution_notes' => 'تم اعتماد الإضافي',
        ]);

        AttendanceBreak::create([
            'attendance_record_id' => $record->id,
            'user_id' => $employee->id,
            'started_at' => '2026-12-08 13:00:00',
            'ended_at' => '2026-12-08 13:25:00',
            'duration_minutes' => 25,
            'notes' => 'غداء',
        ]);

        $secretCode = 'XYZ987';
        AttendancePresenceCheck::create([
            'attendance_record_id' => $record->id,
            'user_id' => $employee->id,
            'challenge_code' => $secretCode,
            'dispatched_at' => '2026-12-08 14:15:00',
            'expires_at' => '2026-12-08 14:25:00',
            'responded_at' => '2026-12-08 14:17:00',
            'response_ip' => '192.168.1.25',
            'status' => PresenceCheckStatus::CONFIRMED->value,
            'webauthn_verified' => true,
        ]);

        $flag = AttendanceFraudFlag::create([
            'attendance_record_id' => $record->id,
            'user_id' => $employee->id,
            'flag_type' => FraudFlagType::EXCESSIVE_BREAK_TIME->value,
            'severity' => 'medium',
            'description' => 'تجاوز الحد اليومي المسموح للاستراحات',
            'is_resolved' => true,
            'resolved_by' => $manager->id,
            'resolved_at' => '2026-12-08 16:00:00',
            'resolution_note' => 'تم التحقق',
        ]);
        $flag->forceFill(['created_at' => '2026-12-08 15:10:00'])->save();

        // Plain employee must be forbidden (403)
        Sanctum::actingAs($employee);
        $this->getJson("/api/attendance/records/{$record->id}/timeline")
            ->assertStatus(403);

        // Authorized manager gets full chronological timeline without challenge_code leak
        Sanctum::actingAs($manager);
        $response = $this->getJson("/api/attendance/records/{$record->id}/timeline");
        $response->assertStatus(200)
            ->assertJsonPath('data.record.id', $record->id)
            ->assertJsonPath('data.record.user.name', $employee->name);

        $rawBody = $response->getContent();
        $this->assertStringNotContainsString($secretCode, (string) $rawBody);

        $events = $response->json('data.events');
        $this->assertNotEmpty($events);

        $types = array_column($events, 'type');
        $this->assertEquals([
            'check_in',
            'break_start',
            'break_end',
            'presence_dispatched',
            'presence_responded',
            'fraud_flag',
            'fraud_resolved',
            'check_out',
            'admin_resolution',
        ], $types);
    }

    public function test_monthly_excel_export_generates_valid_company_and_individual_workbooks(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 17:00:00'));

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $this->grantPermissions($manager, ['attendance.view_team']);

        $employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
            'salary' => 9000,
        ]);
        $this->grantPermissions($employee, ['attendance.clock', 'attendance.view_own']);

        AttendanceRecord::create([
            'user_id' => $employee->id,
            'work_date' => '2026-12-09',
            'work_type_snapshot' => 'onsite',
            'check_in_at' => '2026-12-09 09:10:00',
            'check_out_at' => '2026-12-09 17:30:00',
            'worked_minutes' => 500,
            'break_minutes' => 20,
            'late_minutes' => 10,
            'overtime_minutes' => 30,
            'overtime_approved' => true,
            'verification_score' => 95,
            'status' => AttendanceStatus::LATE->value,
        ]);

        // Plain employee is forbidden
        Sanctum::actingAs($employee);
        $this->get('/api/attendance/reports/monthly/export?month=2026-12')
            ->assertStatus(403);

        Sanctum::actingAs($manager);

        // 1. Company-wide workbook
        $companyResponse = $this->get('/api/attendance/reports/monthly/export?month=2026-12');
        $companyResponse->assertStatus(200);
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $companyResponse->headers->get('content-type')
        );

        $tmpCompany = tempnam(sys_get_temp_dir(), 'att_cmp_') . '.xlsx';
        file_put_contents($tmpCompany, $companyResponse->streamedContent());
        $companyBook = IOFactory::load($tmpCompany);
        $this->assertSame(['ملخص الحضور الشهري'], $companyBook->getSheetNames());
        $this->assertTrue($companyBook->getSheet(0)->getRightToLeft());
        @unlink($tmpCompany);

        // 2. Individual employee workbook includes daily breakdown tab
        $empResponse = $this->get("/api/attendance/reports/monthly/export?month=2026-12&user_id={$employee->id}");
        $empResponse->assertStatus(200);

        $tmpEmp = tempnam(sys_get_temp_dir(), 'att_emp_') . '.xlsx';
        file_put_contents($tmpEmp, $empResponse->streamedContent());
        $empBook = IOFactory::load($tmpEmp);
        $this->assertSame(['ملخص الحضور الشهري', 'السجل اليومي للموظف'], $empBook->getSheetNames());
        $this->assertStringContainsString('2026-12-09', (string) $empBook->getSheet(1)->getCell('A4')->getValue());
        @unlink($tmpEmp);
    }

    public function test_my_records_summary_includes_break_early_leave_and_overtime_metrics(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 18:00:00'));

        $employee = User::factory()->create(['role' => Role::EMPLOYEE]);
        $this->grantPermissions($employee, ['attendance.clock', 'attendance.view_own']);

        AttendanceRecord::create([
            'user_id' => $employee->id,
            'work_date' => '2026-12-09',
            'work_type_snapshot' => 'onsite',
            'check_in_at' => '2026-12-09 09:00:00',
            'check_out_at' => '2026-12-09 18:00:00',
            'worked_minutes' => 510,
            'break_minutes' => 30,
            'late_minutes' => 0,
            'early_leave_minutes' => 15,
            'overtime_minutes' => 45,
            'overtime_approved' => true,
            'verification_score' => 100,
            'status' => AttendanceStatus::PRESENT->value,
        ]);

        Sanctum::actingAs($employee);
        $this->getJson('/api/attendance/my-records?month=2026-12')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.total_break_minutes', 30)
            ->assertJsonPath('data.summary.total_early_leave_minutes', 15)
            ->assertJsonPath('data.summary.total_approved_overtime_minutes', 45);
    }
}
