<?php

namespace Tests\Feature\Leaves;

use App\Enums\Role;
use App\Models\Department;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Leaves\Database\Seeders\LeavePermissionSeeder;
use App\Modules\Leaves\Database\Seeders\LeaveTypeSeeder;
use App\Modules\Leaves\Enums\LeaveDeductionSource;
use App\Modules\Leaves\Enums\LeaveLedgerAction;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveBalance;
use App\Modules\Leaves\Models\LeaveBalanceLedger;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Models\LeaveType;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveStep1SchemaAndScheduleTest extends TestCase
{
    use DatabaseTransactions;

    public function test_seeders_meta_endpoint_and_models_work_end_to_end(): void
    {
        $this->seed(LeavePermissionSeeder::class);
        $this->seed(LeaveTypeSeeder::class);

        $this->assertSame(6, Permission::where('module', 'leaves')->count());

        $annual = LeaveType::where('code', 'annual')->firstOrFail();
        $casual = LeaveType::where('code', 'casual')->firstOrFail();
        $sick = LeaveType::where('code', 'sick')->firstOrFail();
        $unpaid = LeaveType::where('code', 'unpaid')->firstOrFail();

        $this->assertSame(LeaveDeductionSource::INDEPENDENT, $annual->deduction_source);
        $this->assertGreaterThan(0, $annual->min_notice_days);
        $this->assertSame(LeaveDeductionSource::FROM_ANNUAL, $casual->deduction_source);
        $this->assertSame(2, $casual->max_consecutive_days);
        $this->assertSame(2, $sick->attachment_after_days);
        $this->assertSame(LeaveDeductionSource::UNPAID, $unpaid->deduction_source);
        $this->assertFalse($unpaid->is_paid);

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $metaRes = $this->getJson('/api/leaves/meta');
        $metaRes->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonCount(3, 'data.deduction_sources')
            ->assertJsonCount(4, 'data.request_statuses')
            ->assertJsonCount(7, 'data.weekdays');

        $holiday = LeaveHoliday::create([
            'name' => 'عيد تحرير سيناء اختبار',
            'holiday_date' => '2026-04-25',
            'year' => 2026,
            'is_recurring' => true,
            'created_by' => $manager->id,
        ]);
        $this->assertDatabaseHas('leave_holidays', ['id' => $holiday->id, 'year' => 2026]);

        $balance = LeaveBalance::create([
            'user_id' => $manager->id,
            'leave_type_id' => $annual->id,
            'year' => 2026,
            'allocated_days' => '21.00',
            'carried_over_days' => '2.00',
            'adjusted_days' => '-1.00',
            'pending_days' => '1.50',
            'used_days' => '3.00',
        ]);

        $this->assertSame('22.00', $balance->total_entitlement);
        $this->assertSame('17.50', $balance->available_days);

        $request = LeaveRequest::create([
            'request_number' => 'LVR-STEP1-0001',
            'user_id' => $manager->id,
            'leave_type_id' => $annual->id,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-21',
            'is_half_day' => false,
            'working_days_count' => '2.00',
            'calendar_days_count' => 2,
            'effective_weekend_days' => ['friday'],
            'excluded_days_snapshot' => [],
            'status' => LeaveRequestStatus::PENDING,
            'reason' => 'اختبار خطوة 1',
        ]);

        $ledger = LeaveBalanceLedger::create([
            'leave_balance_id' => $balance->id,
            'user_id' => $manager->id,
            'leave_type_id' => $annual->id,
            'year' => 2026,
            'action' => LeaveLedgerAction::RESERVE,
            'days_delta' => '-2.00',
            'balance_after' => '15.50',
            'leave_request_id' => $request->id,
            'reason' => 'حجز مبدئي للاختبار',
            'created_by' => $manager->id,
        ]);

        $this->assertSame(LeaveRequestStatus::PENDING, $request->fresh()->status);
        $this->assertSame(LeaveLedgerAction::RESERVE, $ledger->fresh()->action);
    }

    public function test_three_tier_dynamic_weekend_hierarchy_works_cleanly(): void
    {
        $originalWeekend = SettingService::get('weekend_days', ['friday']);
        SettingService::setBatch(['weekend_days' => ['friday']]);

        try {
            $opsDept = Department::create([
                'name' => 'Operations Test Dept',
                'weekend_days' => null, // inherits company default (Friday only)
            ]);

            $techDept = Department::create([
                'name' => 'Engineering Test Dept',
                'weekend_days' => ['friday', 'saturday'],
            ]);

            // 1. Company fallback employee (belongs to opsDept which has null weekend_days)
            $opsUser = User::factory()->create(['role' => Role::EMPLOYEE, 'working_days' => null]);
            $opsUser->departments()->attach($opsDept->id, ['is_primary' => true]);

            $opsSchedule = $opsUser->fresh('departments')->getEffectiveSchedule();
            $this->assertSame('company', $opsSchedule['source']);
            $this->assertSame(['friday'], $opsSchedule['weekend_days']);
            $this->assertFalse($opsUser->isWorkingDay('2026-12-11')); // Friday
            $this->assertTrue($opsUser->isWorkingDay('2026-12-12'));  // Saturday

            // 2. Department schedule employee (primary = techDept with Fri + Sat off)
            $techUser = User::factory()->create(['role' => Role::EMPLOYEE, 'working_days' => null]);
            $techUser->departments()->attach($opsDept->id, ['is_primary' => false]);
            $techUser->departments()->attach($techDept->id, ['is_primary' => true]);

            $techSchedule = $techUser->fresh('departments')->getEffectiveSchedule();
            $this->assertSame('department', $techSchedule['source']);
            $this->assertSame('Engineering Test Dept', $techSchedule['department_name']);
            $this->assertEqualsCanonicalizing(['friday', 'saturday'], $techSchedule['weekend_days']);
            $this->assertFalse($techUser->isWorkingDay('2026-12-11')); // Friday
            $this->assertFalse($techUser->isWorkingDay('2026-12-12')); // Saturday
            $this->assertTrue($techUser->isWorkingDay('2026-12-13'));  // Sunday

            // 3. Employee personal override beats department Fri+Sat
            $customUser = User::factory()->create([
                'role' => Role::EMPLOYEE,
                'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'friday'], // only Thursday off
            ]);
            $customUser->departments()->attach($techDept->id, ['is_primary' => true]);

            $customSchedule = $customUser->fresh('departments')->getEffectiveSchedule();
            $this->assertSame('employee', $customSchedule['source']);
            $this->assertSame(['thursday'], $customSchedule['weekend_days']);
            $this->assertFalse($customUser->isWorkingDay('2026-12-10')); // Thursday off
            $this->assertTrue($customUser->isWorkingDay('2026-12-11'));  // Friday working
            $this->assertTrue($customUser->isWorkingDay('2026-12-12'));  // Saturday working
        } finally {
            SettingService::setBatch(['weekend_days' => $originalWeekend]);
            SettingService::clearCache();
        }
    }
}
