<?php

namespace Tests\Feature\Attendance;

use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceMaintenanceService;
use App\Modules\Attendance\Services\AttendanceReportingService;
use App\Modules\Leaves\Enums\LeaveDeductionSource;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Models\LeaveType;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep5SweepAndReportTest extends TestCase
{
    use DatabaseTransactions;

    private AttendanceMaintenanceService $maintenanceService;
    private AttendanceReportingService $reportingService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AttendancePermissionSeeder::class);
        $this->maintenanceService = app(AttendanceMaintenanceService::class);
        $this->reportingService = app(AttendanceReportingService::class);
    }

    public function test_close_incomplete_shifts_and_mark_absences_respect_leaves_holidays_and_weekends(): void
    {
        $policy = AttendancePolicy::current();
        $policy->forceFill(['auto_close_incomplete_after_hours' => 14])->save();

        $empStale = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
            'working_days' => ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        $empLeave = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::ONSITE,
            'working_days' => ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        $empAbsent = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::ONSITE,
            'working_days' => ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        // Stale shift checked in 20 hours ago without check-out
        $staleRecord = AttendanceRecord::create([
            'user_id' => $empStale->id,
            'work_date' => '2026-12-03',
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => Carbon::parse('2026-12-03 09:00:00'),
            'status' => AttendanceStatus::PRESENT,
        ]);

        $closeResult = $this->maintenanceService->closeIncompleteShifts(Carbon::parse('2026-12-04 05:00:00'));
        $this->assertGreaterThanOrEqual(1, $closeResult['closed_count']);
        $this->assertSame(AttendanceStatus::INCOMPLETE, $staleRecord->fresh()->status);

        // Create approved leave for $empLeave on Thursday 2026-12-03
        $leaveType = LeaveType::create([
            'name' => 'إجازة اختبار المسح',
            'code' => 'SWEEP_' . uniqid(),
            'default_annual_days' => 21,
            'is_paid' => true,
            'deduction_source' => LeaveDeductionSource::INDEPENDENT,
            'is_active' => true,
        ]);

        LeaveRequest::create([
            'request_number' => 'LVR-SWP-' . uniqid(),
            'user_id' => $empLeave->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => '2026-12-03',
            'end_date' => '2026-12-03',
            'is_half_day' => false,
            'working_days_count' => 1,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'سبب اختباري',
        ]);

        // Run absence sweep for Thursday 2026-12-03
        $sweep = $this->maintenanceService->markAbsencesForDate(Carbon::parse('2026-12-03'));
        $this->assertFalse($sweep['is_holiday']);

        $this->assertDatabaseHas('attendance_records', [
            'user_id' => $empLeave->id,
            'work_date' => '2026-12-03',
            'status' => AttendanceStatus::ON_LEAVE->value,
        ]);

        $this->assertDatabaseHas('attendance_records', [
            'user_id' => $empAbsent->id,
            'work_date' => '2026-12-03',
            'status' => AttendanceStatus::ABSENT->value,
        ]);

        // Holiday skips absence marking cleanly
        LeaveHoliday::create([
            'name' => 'عطلة رسمية اختبارية',
            'holiday_date' => '2026-12-02',
            'year' => 2026,
            'is_recurring' => false,
        ]);
        $holidaySweep = $this->maintenanceService->markAbsencesForDate(Carbon::parse('2026-12-02'));
        $this->assertTrue($holidaySweep['is_holiday']);
        $this->assertSame(0, $holidaySweep['marked_absent']);
    }

    public function test_monthly_summary_report_and_command_execution(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $emp = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
            'working_days' => ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
            'hire_date' => '2026-11-01',
            'has_custom_permissions' => true,
        ]);
        $clockPerm = Permission::where('code', 'attendance.clock')->firstOrFail();
        $emp->permissions()->sync([$clockPerm->id]);

        $unpaidType = LeaveType::create([
            'name' => 'بدون أجر اختبارية',
            'code' => 'UNPAID_ATT_' . uniqid(),
            'default_annual_days' => 10,
            'is_paid' => false,
            'deduction_source' => LeaveDeductionSource::UNPAID,
            'is_active' => true,
        ]);

        // Approved 1-day unpaid leave on 2026-12-02
        LeaveRequest::create([
            'request_number' => 'LVR-REP-' . uniqid(),
            'user_id' => $emp->id,
            'leave_type_id' => $unpaidType->id,
            'start_date' => '2026-12-02',
            'end_date' => '2026-12-02',
            'is_half_day' => false,
            'working_days_count' => 1,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'ظرف شخصي',
        ]);

        // Present day on 2026-12-01 (450 worked mins, 20 late mins, score 90)
        AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-01',
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => Carbon::parse('2026-12-01 09:20:00'),
            'check_out_at' => Carbon::parse('2026-12-01 16:50:00'),
            'worked_minutes' => 450,
            'late_minutes' => 20,
            'verification_score' => 90,
            'status' => AttendanceStatus::LATE,
        ]);

        $report = $this->reportingService->getMonthlySummary('2026-12', null, $emp->id, Carbon::parse('2026-12-06'));
        $this->assertCount(1, $report['employees']);

        $row = $report['employees'][0];
        $this->assertSame(1, $row['present_days']);
        $this->assertSame(1, $row['late_days']);
        $this->assertSame(20, $row['total_late_minutes']);
        $this->assertEquals(1.0, $row['unpaid_leave_days']);
        $this->assertSame(450, $row['total_worked_minutes']);
        $this->assertSame(7.5, $row['total_worked_hours']);
        $this->assertSame(90, $row['avg_verification_score']);

        // Employee without view_team forbidden on API report endpoint; manager gets 200
        Sanctum::actingAs($emp);
        $this->getJson('/api/attendance/reports/monthly?month=2026-12')->assertForbidden();

        Sanctum::actingAs($manager);
        $this->getJson('/api/attendance/reports/monthly?month=2026-12&user_id=' . $emp->id)
            ->assertOk()
            ->assertJsonPath('data.employees.0.user.id', $emp->id)
            ->assertJsonPath('data.employees.0.total_worked_minutes', 450);

        // Verify Artisan sweep command executes cleanly
        $exitCode = Artisan::call('attendance:sweep', ['--date' => '2026-12-03']);
        $this->assertSame(0, $exitCode);
    }
}
