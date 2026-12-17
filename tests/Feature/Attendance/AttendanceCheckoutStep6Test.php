<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Finance\Services\SalaryProcessingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceCheckoutStep6Test extends TestCase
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

    public function test_payroll_sheet_surfaces_incomplete_attendance_guardrail_and_clears_after_regularization(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00:00'));

        AttendancePolicy::current()->forceFill([
            'monthly_forgot_checkout_allowance' => 2,
        ])->save();

        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
            'salary' => 9000,
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
            'daily_work_hours' => 8,
        ]);

        // Forgotten checkout from 2026-12-10 (marked INCOMPLETE)
        $rec = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-10',
            'work_type_snapshot' => WorkType::ONSITE->value,
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-10 09:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
            'worked_minutes' => 0,
        ]);

        /** @var SalaryProcessingService $salaryService */
        $salaryService = app(SalaryProcessingService::class);
        $sheetBefore = $salaryService->getMonthlyPayrollSheet('2026-12');

        $this->assertGreaterThanOrEqual(1, (int) ($sheetBefore['summary']['total_incomplete_attendance_days'] ?? 0));
        $this->assertGreaterThanOrEqual(1, (int) ($sheetBefore['summary']['employees_with_incomplete_attendance_count'] ?? 0));

        $empRowBefore = collect($sheetBefore['employees'])->firstWhere('user_id', $emp->id);
        $this->assertNotNull($empRowBefore);
        $this->assertSame(1, (int) ($empRowBefore['incomplete_attendance_days'] ?? 0));
        $this->assertSame(0, (int) ($empRowBefore['attendance_summary']['present_days'] ?? 0));

        // Employee submits self-service regularization (designer worked on Photoshop until 17:00)
        AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'fp-payroll-reg-01',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);
        Sanctum::actingAs($emp);
        $this->withHeader('X-Device-Fingerprint', 'fp-payroll-reg-01')
            ->postJson("/api/attendance/records/{$rec->id}/regularize", [
                'requested_check_out_at' => '2026-12-10 17:00:00',
                'regularization_reason' => 'أنهيت التصميم على فوتوشوب الساعة 5:00 مساءً',
            ])->assertOk()->assertJsonPath('data.auto_approved', true);

        $sheetAfter = $salaryService->getMonthlyPayrollSheet('2026-12');
        $empRowAfter = collect($sheetAfter['employees'])->firstWhere('user_id', $emp->id);
        $this->assertNotNull($empRowAfter);
        $this->assertSame(0, (int) ($empRowAfter['incomplete_attendance_days'] ?? -1));
        $this->assertSame(1, (int) ($empRowAfter['attendance_summary']['present_days'] ?? 0));
        $this->assertSame(8.0, (float) ($empRowAfter['attendance_summary']['total_worked_hours'] ?? 0));
    }
}
