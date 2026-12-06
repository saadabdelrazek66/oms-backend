<?php

namespace Tests\Feature\Leaves;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Department;
use App\Models\User;
use App\Modules\Leaves\Database\Seeders\LeavePermissionSeeder;
use App\Modules\Leaves\Database\Seeders\LeaveTypeSeeder;
use App\Modules\Leaves\Models\LeaveType;
use App\Modules\Notifications\Notifications\SystemNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaveStep7IntegrationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_notifications_workload_today_board_and_payroll_unpaid_leave_integration(): void
    {
        Notification::fake();
        $this->seed(LeavePermissionSeeder::class);
        $this->seed(LeaveTypeSeeder::class);

        $dept = Department::create([
            'name' => 'Tech Integration S7',
            'weekend_days' => ['friday', 'saturday'],
        ]);

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
            'salary' => 9000,
        ]);
        $employee->departments()->attach($dept->id, ['is_primary' => true]);

        $unpaidType = LeaveType::where('code', 'unpaid')->firstOrFail();

        // Pick next working day >= 4 days out so min_notice_days = 2 passes
        $leaveDate = Carbon::today()->addDays(4);
        while (!$employee->isWorkingDay($leaveDate)) {
            $leaveDate->addDay();
        }
        $leaveDateStr = $leaveDate->format('Y-m-d');
        $salaryMonth = $leaveDate->format('Y-m');

        // 1. Employee submits unpaid leave -> Manager gets SystemNotification
        Sanctum::actingAs($employee);
        $createRes = $this->postJson('/api/leaves/requests', [
            'leave_type_id' => $unpaidType->id,
            'start_date' => $leaveDateStr,
            'end_date' => $leaveDateStr,
            'reason' => 'ظرف شخصي لإجازة بدون أجر لاختبار التكامل',
        ])->assertCreated();

        $reqId = $createRes->json('data.id');
        Notification::assertSentTo($manager, SystemNotification::class);

        // 2. Manager approves -> Employee gets SystemNotification
        Sanctum::actingAs($manager);
        $this->postJson("/api/leaves/requests/{$reqId}/approve")->assertOk();
        Notification::assertSentTo($employee, SystemNotification::class);

        // 3. Workload TodayBoard reflects approved active_leave & is_on_leave flag + Dept working days
        $boardRes = $this->getJson("/api/workload/today-board?user_id={$employee->id}&date={$leaveDateStr}");
        $boardRes->assertOk()
            ->assertJsonPath('data.stats.is_on_leave_today', true)
            ->assertJsonPath('data.active_leave.id', $reqId)
            ->assertJsonPath('data.active_leave.leave_type_name', $unpaidType->name);

        $empEntry = collect($boardRes->json('data.employees_list'))->firstWhere('id', $employee->id);
        $this->assertNotNull($empEntry);
        $this->assertTrue($empEntry['is_on_leave']);

        // Dynamic department working days (Sun..Thu, without Fri & Sat) reflected in TodayBoard user payload
        $boardWorkingDays = $boardRes->json('data.user.working_days');
        $this->assertNotContains('friday', $boardWorkingDays);
        $this->assertNotContains('saturday', $boardWorkingDays);

        // 4. Finance Payroll Sheet surfaces 1.0 unpaid_leave_days and 9000/30 = 300.00 estimated deduction
        $payrollRes = $this->getJson("/api/finance/salaries/payroll-sheet?month={$salaryMonth}");
        $payrollRes->assertOk();
        $payrollEmp = collect($payrollRes->json('data.employees'))->firstWhere('user_id', $employee->id);
        $this->assertNotNull($payrollEmp);
        $this->assertEquals(1.0, $payrollEmp['unpaid_leave_days']);
        $this->assertSame('300.00', $payrollEmp['unpaid_leave_deduction_estimate']);

        // 5. Rejecting another request also sends SystemNotification to employee
        $secondDate = $leaveDate->copy()->addDay();
        while (!$employee->isWorkingDay($secondDate)) {
            $secondDate->addDay();
        }
        Sanctum::actingAs($employee);
        $secondReqId = $this->postJson('/api/leaves/requests', [
            'leave_type_id' => $unpaidType->id,
            'start_date' => $secondDate->format('Y-m-d'),
            'end_date' => $secondDate->format('Y-m-d'),
            'reason' => 'طلب إجازة ثانٍ لاختبار إشعار الرفض',
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($manager);
        $this->postJson("/api/leaves/requests/{$secondReqId}/reject", [
            'rejection_reason' => 'حاجة العمل في هذا اليوم تتطلب التواجد',
        ])->assertOk();

        Notification::assertSentToTimes($employee, SystemNotification::class, 2);
    }
}
