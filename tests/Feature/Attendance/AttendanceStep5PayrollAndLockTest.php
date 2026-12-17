<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Models\AttendanceFraudFlag;
use App\Modules\Attendance\Models\AttendanceMonthLock;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialTransaction;
use App\Modules\Finance\Services\SalaryProcessingService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep5PayrollAndLockTest extends TestCase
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

    public function test_deduction_rules_exemptions_and_salary_sheet_breakdown(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-30 18:00:00'));

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $this->putJson('/api/attendance/policy', [
            'allowed_office_ips' => ['10.10.0.1'],
            'unexcused_absence_deduction_days' => 1.5,
            'late_deduction_enabled' => true,
            'late_monthly_free_minutes' => 30,
            'late_minutes_per_deduction_unit' => 60,
            'late_deduction_unit_hours' => 1.0,
        ])->assertOk()
            ->assertJsonPath('data.policy.late_deduction_enabled', true);

        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'salary' => 3000, // 100/day, 12.50/hour for 8h
            'daily_work_hours' => 8,
            'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'sunday'],
            'hire_date' => '2026-10-01',
        ]);

        // Pre-fill all Nov 2026 working days as present cleanly so inferred absences don't skew counts
        for ($day = 1; $day <= 30; $day++) {
            $d = Carbon::create(2026, 11, $day);
            if (!$emp->isWorkingDay($d)) {
                continue;
            }
            if ($day === 10 || $day === 11 || $day === 12) {
                continue;
            }
            AttendanceRecord::create([
                'user_id' => $emp->id,
                'work_date' => $d->toDateString(),
                'status' => AttendanceStatus::PRESENT,
                'check_in_at' => $d->copy()->setTime(9, 0),
                'check_out_at' => $d->copy()->setTime(17, 0),
                'worked_minutes' => 480,
                'late_minutes' => 0,
            ]);
        }

        // Day 10: unexcused ABSENT (1.5 * 100 = 150.00)
        AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-11-10',
            'status' => AttendanceStatus::ABSENT,
        ]);

        // Day 11: ABSENT but exempted by manager -> 0 deduction!
        $exemptAbsent = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-11-11',
            'status' => AttendanceStatus::ABSENT,
        ]);
        $this->postJson("/api/attendance/records/{$exemptAbsent->id}/resolve", [
            'resolution_type' => 'system_correction',
            'status' => AttendanceStatus::ABSENT->value,
            'penalty_exempted' => true,
            'penalty_exemption_reason' => 'عذر طارئ مقبول إدارياً',
        ])->assertOk()->assertJsonPath('data.record.penalty_exempted', true);

        // Day 12: 90m late -> 90 - 30 free = 60m -> 1h * 12.50 = 12.50
        AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-11-12',
            'status' => AttendanceStatus::LATE,
            'check_in_at' => Carbon::parse('2026-11-12 10:30:00'),
            'check_out_at' => Carbon::parse('2026-11-12 17:00:00'),
            'worked_minutes' => 390,
            'late_minutes' => 90,
        ]);

        /** @var SalaryProcessingService $salaryService */
        $salaryService = app(SalaryProcessingService::class);
        $sheet = $salaryService->getMonthlyPayrollSheet('2026-11');
        $row = collect($sheet['employees'])->firstWhere('user_id', $emp->id);

        $this->assertNotNull($row);
        $this->assertSame('162.50', $row['attendance_deduction_estimate']);
        $this->assertSame('2837.50', $row['estimated_net_salary']);
        $this->assertEquals(1, $row['attendance_summary']['chargeable_absent_days']);
    }

    public function test_payroll_month_lock_and_completed_salary_prevent_attendance_mutations(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00'));

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'salary' => 5000,
        ]);
        $this->grantPermissions($emp, ['attendance.clock']);

        AttendancePolicy::current()->forceFill([
            'require_device_binding' => false,
        ])->save();

        $record = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-11-20',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-11-20 09:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);

        $flag = AttendanceFraudFlag::create([
            'attendance_record_id' => $record->id,
            'user_id' => $emp->id,
            'flag_type' => FraudFlagType::OUTSIDE_OFFICE_POLICY,
            'severity' => 'medium',
            'description' => 'اختبار قفل الشهر',
            'is_resolved' => false,
        ]);

        // 1. Manager locks 2026-11 and freezes snapshot
        Sanctum::actingAs($manager);
        $lockRes = $this->postJson('/api/attendance/month-locks', [
            'month' => '2026-11',
            'notes' => 'اعتماد مسير رواتب نوفمبر',
        ])->assertStatus(201);

        $this->assertNotNull(AttendanceMonthLock::findActiveForMonth('2026-11'));
        $this->assertIsArray($lockRes->json('data.month_lock.summary_snapshot'));

        // Mutations in 2026-11 blocked for admin & employee
        $this->postJson("/api/attendance/records/{$record->id}/resolve", [
            'resolution_type' => 'manual_checkout',
            'check_out_at' => '2026-11-20 17:00:00',
        ])->assertStatus(422)->assertJsonValidationErrors(['month_lock']);

        $this->postJson("/api/attendance/fraud-flags/{$flag->id}/resolve", [
            'resolution_note' => 'محاولة أثناء القفل',
        ])->assertStatus(422)->assertJsonValidationErrors(['month_lock']);

        Sanctum::actingAs($emp);
        $this->postJson("/api/attendance/records/{$record->id}/regularize", [
            'requested_check_out_at' => '2026-11-20 17:00:00',
            'regularization_reason' => 'نسيان الانصراف',
        ])->assertStatus(422)->assertJsonValidationErrors(['month_lock']);

        // Unlock restores mutation access, UNLESS salary already paid for that employee/month
        Sanctum::actingAs($manager);
        $this->deleteJson('/api/attendance/month-locks/2026-11', [
            'unlock_reason' => 'إعادة فحص',
        ])->assertOk();
        $this->assertNull(AttendanceMonthLock::findActiveForMonth('2026-11'));

        $account = FinancialAccount::first() ?? FinancialAccount::create([
            'name' => 'خزينة الاختبار',
            'type' => 'cash',
            'currency' => 'EGP',
            'current_balance' => 50000,
        ]);
        $category = FinancialCategory::where('slug', 'salaries')->first() ?? FinancialCategory::create([
            'name' => 'رواتب',
            'slug' => 'salaries',
            'type' => TransactionType::EXPENSE,
        ]);

        FinancialTransaction::create([
            'transaction_number' => 'PAY-STEP5-001',
            'type' => TransactionType::EXPENSE,
            'status' => TransactionStatus::COMPLETED,
            'account_id' => $account->id,
            'category_id' => $category->id,
            'entity_type' => User::class,
            'entity_id' => $emp->id,
            'beneficiary_name' => $emp->name,
            'salary_month' => '2026-11',
            'description' => 'صرف راتب شهر نوفمبر',
            'amount' => 4800,
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'amount_in_base_currency' => 4800,
            'payment_method' => PaymentMethod::CASH,
            'transaction_date' => '2026-11-30',
            'created_by' => $manager->id,
        ]);

        // Even with global month unlocked, employee with paid 2026-11 salary cannot have 2026-11 attendance edited
        $this->postJson("/api/attendance/records/{$record->id}/resolve", [
            'resolution_type' => 'manual_checkout',
            'check_out_at' => '2026-11-20 17:00:00',
        ])->assertStatus(422)->assertJsonValidationErrors(['month_lock']);
    }
}
