<?php

namespace Tests\Feature\Leaves;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Department;
use App\Models\User;
use App\Modules\Leaves\Database\Seeders\LeavePermissionSeeder;
use App\Modules\Leaves\Database\Seeders\LeaveTypeSeeder;
use App\Modules\Leaves\Models\LeaveBalance;
use App\Modules\Leaves\Models\LeaveBalanceLedger;
use App\Modules\Leaves\Models\LeaveType;
use App\Modules\Leaves\Services\LeaveBalanceService;
use App\Modules\Leaves\Services\LeaveCalculatorService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveStep2SettingsAndCalculatorTest extends TestCase
{
    use DatabaseTransactions;

    public function test_calculator_respects_dynamic_department_employee_weekends_and_recurring_holidays(): void
    {
        $this->seed(LeavePermissionSeeder::class);
        $this->seed(LeaveTypeSeeder::class);

        $originalWeekend = SettingService::get('weekend_days', ['friday']);
        SettingService::setBatch(['weekend_days' => ['friday']]);

        try {
            $manager = User::factory()->create(['role' => Role::MANAGER]);
            Sanctum::actingAs($manager);

            // Add a recurring public holiday on Dec 13 (stored under 2025, recurring into 2026!)
            $this->postJson('/api/leaves/holidays', [
                'name' => 'يوم تأسيس اختبار متكرر',
                'holiday_date' => '2025-12-13',
                'is_recurring' => true,
            ])->assertCreated();

            // Duplicate date rejected cleanly
            $this->postJson('/api/leaves/holidays', [
                'name' => 'مكرر',
                'holiday_date' => '2025-12-13',
            ])->assertStatus(422)->assertJsonValidationErrors(['holiday_date']);

            $opsDept = Department::create(['name' => 'Ops S2']);
            $techDept = Department::create(['name' => 'Tech S2']);

            // Update Tech dept weekend via API -> Friday + Saturday
            $this->putJson("/api/leaves/schedules/departments/{$techDept->id}", [
                'weekend_days' => ['friday', 'saturday'],
            ])->assertOk()->assertJsonPath('data.inherits_company_default', false);

            // Reject setting all 7 days as weekend
            $this->putJson("/api/leaves/schedules/departments/{$techDept->id}", [
                'weekend_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday'],
            ])->assertStatus(422)->assertJsonValidationErrors(['weekend_days']);

            $annual = LeaveType::where('code', 'annual')->firstOrFail();
            $calculator = app(LeaveCalculatorService::class);

            // Range: Thu 2026-12-10 to Sun 2026-12-13 (4 calendar days; Dec 13 is recurring holiday)
            // A) Ops employee (Company Friday off) -> Thu working, Fri weekend, Sat working, Sun holiday => 2 working days
            $opsUser = User::factory()->create(['role' => Role::EMPLOYEE, 'working_days' => null]);
            $opsUser->departments()->attach($opsDept->id, ['is_primary' => true]);
            $opsCalc = $calculator->calculateDays($opsUser, $annual, '2026-12-10', '2026-12-13');
            $this->assertSame(4, $opsCalc['calendar_days_count']);
            $this->assertSame('2.00', $opsCalc['working_days_count']);
            $this->assertSame(['2026-12-10', '2026-12-12'], $opsCalc['working_dates']);
            $this->assertSame('company', $opsCalc['schedule_source']);

            // B) Tech employee (Dept Fri + Sat off) -> Thu working, Fri weekend, Sat weekend, Sun holiday => 1 working day
            $techUser = User::factory()->create(['role' => Role::EMPLOYEE, 'working_days' => null]);
            $techUser->departments()->attach($techDept->id, ['is_primary' => true]);
            $techCalc = $calculator->calculateDays($techUser, $annual, '2026-12-10', '2026-12-13');
            $this->assertSame('1.00', $techCalc['working_days_count']);
            $this->assertSame(['2026-12-10'], $techCalc['working_dates']);
            $this->assertSame('department', $techCalc['schedule_source']);

            // C) Override individual employee to Thursday off via API -> Thu off, Fri working, Sat working, Sun holiday => 2 days
            $this->putJson("/api/leaves/schedules/employees/{$techUser->id}", [
                'weekend_days' => ['thursday'],
            ])->assertOk()->assertJsonPath('data.effective_schedule.source', 'employee');

            $customCalc = $calculator->calculateDays($techUser->fresh('departments'), $annual, '2026-12-10', '2026-12-13');
            $this->assertSame('2.00', $customCalc['working_days_count']);
            $this->assertSame(['2026-12-11', '2026-12-12'], $customCalc['working_dates']);
            $this->assertSame('employee', $customCalc['schedule_source']);

            // Half-day on single working day (Dec 11) -> 0.50
            $halfCalc = $calculator->calculateDays($techUser->fresh('departments'), $annual, '2026-12-11', '2026-12-11', true);
            $this->assertSame('0.50', $halfCalc['working_days_count']);
        } finally {
            SettingService::setBatch(['weekend_days' => $originalWeekend]);
            SettingService::clearCache();
        }
    }

    public function test_leave_type_validation_balances_proration_adjustments_and_casual_pool_cap(): void
    {
        $this->seed(LeavePermissionSeeder::class);
        $this->seed(LeaveTypeSeeder::class);

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        // Cross-field validation: cannot combine min_notice_days > 0 AND allow_backdated_days > 0
        $this->postJson('/api/leaves/types', [
            'code' => 'invalid_combo',
            'name' => 'نوع متناقض',
            'deduction_source' => 'independent',
            'default_annual_days' => 5,
            'min_notice_days' => 3,
            'allow_backdated_days' => 2,
        ])->assertStatus(422)->assertJsonValidationErrors(['allow_backdated_days']);

        // Unpaid cannot have is_paid = true or positive default_annual_days
        $this->postJson('/api/leaves/types', [
            'code' => 'bad_unpaid',
            'name' => 'بدون أجر خاطئ',
            'deduction_source' => 'unpaid',
            'default_annual_days' => 10,
            'min_notice_days' => 1,
            'allow_backdated_days' => 0,
            'is_paid' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['is_paid', 'default_annual_days']);

        // System type cannot be deleted
        $annual = LeaveType::where('code', 'annual')->firstOrFail();
        $this->deleteJson("/api/leaves/types/{$annual->id}")
            ->assertStatus(422);

        // Employee hired mid-year gets prorated annual balance (Jul 2 -> ~10.5 days out of 21)
        $midYearEmp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
            'hire_date' => '2026-07-02',
        ]);

        // Freelancer per_task is excluded from annual/casual leave initialization
        $freelancer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::PER_TASK,
        ]);

        $this->postJson('/api/leaves/balances/initialize', [
            'year' => 2026,
            'prorate_new_hires' => true,
            'user_ids' => [$midYearEmp->id, $freelancer->id],
        ])->assertOk();

        $this->assertSame(0, LeaveBalance::where('user_id', $freelancer->id)->where('year', 2026)->count());

        $annualBal = LeaveBalance::where('user_id', $midYearEmp->id)->where('leave_type_id', $annual->id)->where('year', 2026)->firstOrFail();
        $this->assertEquals(10.5, (float) $annualBal->allocated_days);

        // Manually adjust annual down by -6.5 (leaves 4.00 annual available, while casual sub-cap is ~3.5 or higher)
        $annualBal->used_days = '2.00';
        $annualBal->save();

        // Reject adjustment pushing total below used_days (2.00) -> 10.5 - 9.0 = 1.5 < 2.0
        $this->postJson("/api/leaves/balances/{$annualBal->id}/adjust", [
            'days_delta' => -9,
            'reason' => 'خصم غير مسموح به أقل من المستخدم',
        ])->assertStatus(422)->assertJsonValidationErrors(['days_delta']);

        // Reject invalid decimal (e.g., 1.33)
        $this->postJson("/api/leaves/balances/{$annualBal->id}/adjust", [
            'days_delta' => 1.33,
            'reason' => 'اختبار كسر غير مسموح',
        ])->assertStatus(422)->assertJsonValidationErrors(['days_delta']);

        // Valid adjustment: -6.5 -> total = 4.00, used = 2.00, available = 2.00
        $this->postJson("/api/leaves/balances/{$annualBal->id}/adjust", [
            'days_delta' => -6.5,
            'reason' => 'تسوية إدارية لاختبار السقف المشترك مع العارضة',
        ])->assertOk()->assertJsonPath('data.available_days', '2.00');

        $this->assertSame(
            2,
            LeaveBalanceLedger::where('leave_balance_id', $annualBal->id)->count()
        );

        // Employee self-service /my-balances reflects Casual effective_available_days capped by Annual available (2.00)!
        Sanctum::actingAs($midYearEmp);
        $myRes = $this->getJson('/api/leaves/my-balances?year=2026');
        $myRes->assertOk();
        $balances = collect($myRes->json('data.balances'));
        $casualRow = $balances->firstWhere('leave_type.code', 'casual');
        $this->assertNotNull($casualRow);
        $this->assertSame('2.00', $casualRow['effective_available_days']);
    }
}
