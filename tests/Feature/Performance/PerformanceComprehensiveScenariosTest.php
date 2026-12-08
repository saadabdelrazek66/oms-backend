<?php

namespace Tests\Feature\Performance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Department;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Models\LeaveType;
use App\Modules\Performance\Database\Seeders\PerformancePermissionSeeder;
use App\Modules\Performance\Database\Seeders\PerformanceRuleSeeder;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Enums\PointSourceType;
use App\Modules\Performance\Models\PerformanceMonthlySnapshot;
use App\Modules\Performance\Models\PerformancePointEntry;
use App\Modules\Performance\Models\PerformancePointRule;
use App\Modules\Performance\Services\PerformanceSweepService;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Services\ContentPlanService;
use App\Services\WorkloadCascadingService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceComprehensiveScenariosTest extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $designerA;
    private User $designerB;
    private User $teamLead;
    private Project $project;
    private Client $client;
    private LeaveType $leaveType;
    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        }

        $this->seed(PerformancePermissionSeeder::class);
        $this->seed(PerformanceRuleSeeder::class);

        $this->department = Department::create([
            'name' => 'Creative Performance Test Dept',
            'weekend_days' => ['friday'],
        ]);

        $this->manager = User::factory()->create([
            'name' => 'أحمد المدير',
            'role' => Role::MANAGER,
            'job_title' => 'Managing Director',
            'work_type' => WorkType::ONSITE,
        ]);

        $this->designerA = User::factory()->create([
            'name' => 'سارة المصممة',
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'daily_work_hours' => 8,
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);
        $this->designerA->departments()->sync([$this->department->id => ['is_primary' => true]]);

        $this->designerB = User::factory()->create([
            'name' => 'كريم المونتير',
            'role' => Role::EMPLOYEE,
            'job_title' => 'Video Editor',
            'work_type' => WorkType::ONSITE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'daily_work_hours' => 8,
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);
        $this->designerB->departments()->sync([$this->department->id => ['is_primary' => true]]);

        $this->teamLead = User::factory()->create([
            'name' => 'ندى قائدة الفريق',
            'role' => Role::EMPLOYEE,
            'job_title' => 'Team Leader',
            'work_type' => WorkType::ONSITE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        $this->project = Project::create([
            'name' => 'مشروع الاختبار الشامل للنقاط',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2027-01-31',
        ]);

        $this->client = Client::create(['name' => 'عميل الاختبار الشامل']);

        $this->leaveType = LeaveType::first() ?: LeaveType::create([
            'name' => 'إجازة اختبارية',
            'code' => 'perf_test_leave_' . uniqid(),
            'annual_days' => 10,
            'is_paid' => true,
            'requires_attachment' => false,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_scenario_01_all_exact_time_boundaries_early_grace_minor_moderate_severe(): void
    {
        // Employee shift: 10:00 - 18:00 (480 working minutes/day, Fri weekend)
        $due = Carbon::parse('2026-12-08 12:00:00');
        $cases = [
            // [completedAt string, expectedRule, expectedPoints, expectedWorkingDelay]
            ['2026-12-08 11:00:00', 'delivery_early', 15, -60],         // 60m working early -> early bonus
            ['2026-12-08 11:01:00', 'delivery_on_time', 10, -59],       // 59m working early -> on time
            ['2026-12-08 12:00:00', 'delivery_on_time', 10, 0],         // exact deadline -> on time
            ['2026-12-08 12:30:00', 'delivery_on_time', 10, 30],        // edge of 30m grace -> on time
            ['2026-12-08 12:31:00', 'delivery_late_minor', -5, 31],     // 1m past grace -> minor late
            ['2026-12-08 16:00:00', 'delivery_late_minor', -5, 240],    // exactly 4 working hrs -> minor late
            ['2026-12-08 16:01:00', 'delivery_late_moderate', -12, 241],// 4h 1m working hrs -> moderate late
            ['2026-12-12 12:00:00', 'delivery_late_moderate', -12, 1440], // exactly 24 working hrs (skipping Fri!) -> moderate
            ['2026-12-12 12:01:00', 'delivery_late_severe', -20, 1441],   // > 24 working hrs -> severe
        ];

        foreach ($cases as $idx => [$completedStr, $expectedRule, $expectedPoints, $expectedWorkingDelay]) {
            $task = Task::create([
                'project_id' => $this->project->id,
                'created_by' => $this->manager->id,
                'assigned_to' => $this->designerA->id,
                'title' => "Boundary Task #{$idx}",
                'status' => 'todo',
                'due_date' => $due,
            ]);

            Carbon::setTestNow(Carbon::parse($completedStr));
            $task->update(['status' => 'completed']);

            $entry = PerformancePointEntry::where('source_type', PointSourceType::TASK->value)
                ->where('source_id', $task->id)
                ->applied()
                ->firstOrFail();

            $this->assertSame($expectedRule, $entry->rule_code, "Failed rule at {$completedStr}");
            $this->assertSame($expectedPoints, $entry->points, "Failed points at {$completedStr}");
            $this->assertSame($expectedWorkingDelay, $entry->delay_minutes, "Failed delay at {$completedStr}");
        }
    }

    public function test_scenario_01b_overnight_shift_gap_weekend_gap_and_same_evening_fairness(): void
    {
        // Case 1 (exact user example): Due 16:00 today, delivered 10:00 tomorrow -> ONLY 2 working hrs (120m = minor -5, NOT -12!)
        $due4pm = Carbon::parse('2026-12-08 16:00:00');
        $tOvernight = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'تسليم 10 ص اليوم التالي',
            'status' => 'todo',
            'due_date' => $due4pm,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00'));
        $tOvernight->update(['status' => 'completed']);

        $e1 = PerformancePointEntry::where('source_id', $tOvernight->id)->applied()->firstOrFail();
        $this->assertSame(120, $e1->delay_minutes);
        $this->assertSame('delivery_late_minor', $e1->rule_code);
        $this->assertSame(-5, $e1->points);

        // Case 2: Due 16:00 today, delivered same evening 21:00 after shift ends -> ONLY 120 working min (-5)!
        $tEvening = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'تسليم 9 م نفس اليوم',
            'status' => 'todo',
            'due_date' => $due4pm,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-08 21:00:00'));
        $tEvening->update(['status' => 'completed']);

        $e2 = PerformancePointEntry::where('source_id', $tEvening->id)->applied()->firstOrFail();
        $this->assertSame(120, $e2->delay_minutes);
        $this->assertSame(-5, $e2->points);

        // Case 3: Due Thursday 17:30, Friday weekend, delivered Saturday 10:00 AM -> ONLY 30 working min (on time +10)!
        $tWeekend = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'تسليم السبت بعد إجازة الجمعة',
            'status' => 'todo',
            'due_date' => Carbon::parse('2026-12-10 17:30:00'),
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00'));
        $tWeekend->update(['status' => 'completed']);

        $e3 = PerformancePointEntry::where('source_id', $tWeekend->id)->applied()->firstOrFail();
        $this->assertSame(30, $e3->delay_minutes);
        $this->assertSame('delivery_on_time', $e3->rule_code);
        $this->assertSame(10, $e3->points);

        // Case 4: Early delivery across overnight gap: Due tomorrow 11:00, delivered today 17:30 -> -90 working min (+15)!
        $tEarlyAcrossNight = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'تسليم مبكر قبل الليل',
            'status' => 'todo',
            'due_date' => Carbon::parse('2026-12-09 11:00:00'),
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-08 17:30:00'));
        $tEarlyAcrossNight->update(['status' => 'completed']);

        $e4 = PerformancePointEntry::where('source_id', $tEarlyAcrossNight->id)->applied()->firstOrFail();
        $this->assertSame(-90, $e4->delay_minutes);
        $this->assertSame('delivery_early', $e4->rule_code);
        $this->assertSame(15, $e4->points);
    }

    public function test_scenario_02_urgent_bonus_only_when_timely_and_reverses_if_later_marked_late(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 15:00:00'));

        // Urgent completed on time -> +10 + +5 = +15
        $urgentTask = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'عاجل في موعده',
            'status' => 'todo',
            'is_urgent' => true,
            'due_date' => Carbon::parse('2026-12-08 15:30:00'),
        ]);
        $urgentTask->update(['status' => 'completed']);

        $this->assertSame(
            15,
            (int) PerformancePointEntry::where('source_type', 'task')->where('source_id', $urgentTask->id)->applied()->sum('points')
        );

        // Urgent completed moderate late (15:00 Day 1 -> 14:00 Day 2 = 7 working hrs) -> -12 ONLY (NO +5 urgent bonus)
        Carbon::setTestNow(Carbon::parse('2026-12-09 14:00:00'));
        $urgentLate = QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'مهمة سريعة عاجلة متأخرة',
            'status' => 'pending',
            'is_urgent' => true,
            'deadline' => Carbon::parse('2026-12-08 15:00:00'),
        ]);
        $urgentLate->update(['status' => 'completed']);

        $this->assertSame(
            -12,
            (int) PerformancePointEntry::where('source_type', 'quick_task')->where('source_id', $urgentLate->id)->applied()->sum('points')
        );

        // If urgent task's deadline was later tightened making it late, urgent bonus reverses cleanly too
        $urgentTask->update(['due_date' => Carbon::parse('2026-12-08 12:00:00')]);
        $this->assertSame(
            -5,
            (int) PerformancePointEntry::where('source_type', 'task')->where('source_id', $urgentTask->id)->applied()->sum('points')
        );
    }

    public function test_scenario_03_reopening_and_assignee_transfer_reverse_previous_entries_cleanly(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 15:00:00'));

        $task = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'مهمة إعادة إسناد وفتح',
            'status' => 'todo',
            'due_date' => Carbon::parse('2026-12-08 15:15:00'),
        ]);

        // 1. Designer A completes on time -> +10
        $task->update(['status' => 'completed']);
        $this->assertSame(10, (int) $this->designerA->performancePointEntries()->applied()->sum('points'));

        // 2. Task reassigned to Designer B -> Designer A's +10 REVERSED, Designer B gets +10
        $task->update(['assigned_to' => $this->designerB->id]);
        $this->assertSame(0, (int) $this->designerA->performancePointEntries()->applied()->sum('points'));
        $this->assertSame(10, (int) $this->designerB->performancePointEntries()->applied()->sum('points'));

        // 3. Reopened to in_progress -> Designer B's +10 REVERSED & completed_at cleared
        $task->update(['status' => 'in_progress']);
        $task->refresh();
        $this->assertNull($task->completed_at);
        $this->assertSame(0, (int) $this->designerB->performancePointEntries()->applied()->sum('points'));

        // 4. Re-completed later (7 working hrs late: 15:15 Day 1 -> 14:15 Day 2) -> -12
        Carbon::setTestNow(Carbon::parse('2026-12-09 14:15:00'));
        $task->update(['status' => 'completed']);
        $this->assertSame(-12, (int) $this->designerB->performancePointEntries()->applied()->sum('points'));
    }

    public function test_scenario_04_real_workload_cascading_shifting_and_restore_cycle(): void
    {
        // Fill Designer A's capacity on Saturday 2026-12-12 with 8h regular task
        $day1 = Carbon::parse('2026-12-12'); // Saturday
        $day2 = Carbon::parse('2026-12-13'); // Sunday

        $regularTask = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'مهمة أساسية 8 ساعات',
            'status' => 'in_progress',
            'estimated_hours' => 8,
            'due_date' => $day1->copy()->setTime(17, 0),
        ]);

        // Shift 4 hours via WorkloadCascadingService onto Sunday 2026-12-13
        /** @var WorkloadCascadingService $cascade */
        $cascade = app(WorkloadCascadingService::class);
        $cascade->shiftTaskHours(
            userId: $this->designerA->id,
            taskType: 'task',
            taskId: $regularTask->id,
            hoursToShift: 4.0,
            fromDate: $day1->toDateString(),
            toDate: $day2->toDateString(),
            reason: 'ضغط عمل طارئ في السبت',
            shiftSource: 'auto'
        );

        // Complete on Sunday afternoon 16:30 (nearly 24h after original Saturday deadline, BEFORE Sunday 18:00 shift end!)
        Carbon::setTestNow($day2->copy()->setTime(16, 30));
        $regularTask->update(['status' => 'completed']);

        $entry = PerformancePointEntry::where('source_type', 'task')
            ->where('source_id', $regularTask->id)
            ->applied()
            ->firstOrFail();

        $this->assertSame('delivery_early', $entry->rule_code); // 90m before 18:00 shifted end
        $this->assertSame(15, $entry->points);
        $this->assertTrue($entry->is_displaced_snapshot);

        // If allocation shift record is manually deleted (restored back to Saturday), re-evaluation restores raw due_date reality
        TaskWorkloadAllocation::where('allocatable_type', 'task')
            ->where('allocatable_id', $regularTask->id)
            ->get()
            ->each
            ->delete();
        $regularTask->update(['is_displaced' => false, 'displaced_reason' => null]);

        $revertedEntry = PerformancePointEntry::where('source_type', 'task')
            ->where('source_id', $regularTask->id)
            ->applied()
            ->firstOrFail();
        $this->assertSame('delivery_late_moderate', $revertedEntry->rule_code);
        $this->assertSame(-12, $revertedEntry->points);
    }

    public function test_scenario_05_approved_full_leave_and_holidays_protect_while_pending_rejected_halfday_do_not(): void
    {
        $targetDate = Carbon::parse('2026-12-16 17:00:00'); // Wednesday

        // Pending leave MUST NOT extend deadline
        $pendingLeave = LeaveRequest::create([
            'request_number' => 'LR-PEND-' . uniqid(),
            'user_id' => $this->designerA->id,
            'leave_type_id' => $this->leaveType->id,
            'start_date' => '2026-12-16',
            'end_date' => '2026-12-16',
            'is_half_day' => false,
            'working_days_count' => 1,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::PENDING,
            'reason' => 'طلب معلق للاختبار',
        ]);

        // Public holiday on Thursday 2026-12-17 + Friday weekend 2026-12-18
        LeaveHoliday::create([
            'name' => 'عطلة رسمية اختبارية',
            'holiday_date' => '2026-12-17',
            'year' => 2026,
            'is_recurring' => false,
        ]);

        // Half-day approved leave on 2026-12-16 MUST NOT give full-day extension
        $halfLeave = LeaveRequest::create([
            'request_number' => 'LR-HALF-' . uniqid(),
            'user_id' => $this->designerA->id,
            'leave_type_id' => $this->leaveType->id,
            'start_date' => '2026-12-16',
            'end_date' => '2026-12-16',
            'is_half_day' => true,
            'working_days_count' => 0.5,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'نصف يوم للاختبار',
        ]);

        $t1 = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'إجازة معلقة/نصف يوم لا تمدد',
            'status' => 'todo',
            'due_date' => $targetDate,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-16 21:00:00')); // 4h late
        $t1->update(['status' => 'completed']);
        $this->assertSame(-5, (int) PerformancePointEntry::where('source_id', $t1->id)->applied()->sum('points'));

        // Now approve full-day leave on 2026-12-16 -> skips Wed (leave), Thu (holiday), Fri (weekend) => extended to Saturday 2026-12-19 18:00!
        $pendingLeave->delete();
        $halfLeave->delete();

        LeaveRequest::create([
            'request_number' => 'LR-APP-' . uniqid(),
            'user_id' => $this->designerA->id,
            'leave_type_id' => $this->leaveType->id,
            'start_date' => '2026-12-16',
            'end_date' => '2026-12-16',
            'is_half_day' => false,
            'working_days_count' => 1,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'إجازة معتمدة كاملة للاختبار',
        ]);

        $t2 = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'إجازة معتمدة + عطلة + ويك إند',
            'status' => 'todo',
            'due_date' => $targetDate,
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-19 17:30:00')); // Saturday before 18:00
        $t2->update(['status' => 'completed']);

        $entryT2 = PerformancePointEntry::where('source_id', $t2->id)->applied()->firstOrFail();
        $this->assertSame('delivery_on_time', $entryT2->rule_code);
        $this->assertSame(10, $entryT2->points);
        $this->assertSame('2026-12-19 18:00:00', $entryT2->effective_deadline->format('Y-m-d H:i:s'));
    }

    public function test_scenario_06_plan_post_multiple_rejections_clean_approval_and_clearing_delivery(): void
    {
        $plan = ContentPlan::create([
            'name' => 'خطة سيناريوهات البوستات',
            'client_id' => $this->client->id,
            'plan_type' => 'monthly',
            'status' => 'reviewed',
            'requires_review' => true,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-12-28',
        ]);

        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => '2026-12-08',
            'deadline' => Carbon::parse('2026-12-08 17:00:00'),
            'designer_id' => $this->designerA->id,
            'post_type' => 'فيديو ريلز',
        ]);

        // 1. Delivered on time (+10), Dept approves cleanly (+5) => +15
        $post->update(['delivered_at' => Carbon::parse('2026-12-08 16:40:00')]);
        $post->update(['department_approved_at' => Carbon::parse('2026-12-08 16:50:00')]);
        $this->assertSame(15, (int) PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $post->id)->applied()->sum('points'));

        // 2. Dept rejects first time -> clean_approval reversed (+5 gone), dept_1 penalty (-4) => net +6
        $post->update([
            'review_status' => 'rejected',
            'rejection_history' => [['reason' => 'حجم الخط']],
        ]);
        $this->assertSame(6, (int) PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $post->id)->applied()->sum('points'));

        // 3. Manager also rejects twice -> mgr_1 (-4), then another update mgr_2 (-4) => net -2
        $post->update([
            'manager_review_status' => 'rejected',
            'manager_rejection_history' => [['reason' => 'تعديل أول']],
        ]);
        $post->update(['manager_review_status' => 'pending']); // reset before second reject
        $post->update([
            'manager_review_status' => 'rejected',
            'manager_rejection_history' => [['reason' => 'تعديل أول'], ['reason' => 'تعديل ثاني']],
        ]);
        $this->assertSame(-2, (int) PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $post->id)->applied()->sum('points'));

        // 4. Clearing delivered_at reverses delivery (+10) leaving only quality penalties (-12)
        $post->update(['delivered_at' => null]);
        $this->assertSame(-12, (int) PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $post->id)->applied()->sum('points'));
    }

    public function test_scenario_07_content_plan_stages_credit_employees_and_ignore_managers(): void
    {
        $plan = ContentPlan::create([
            'name' => 'خطة تقييم المراحل متعددة المستخدمين',
            'client_id' => $this->client->id,
            'plan_type' => 'monthly',
            'status' => 'pending',
            'requires_review' => true,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_initial_delivery_date' => '2026-12-10 00:00:00',
            'planned_review_date' => '2026-12-12 00:00:00',
            'planned_delivery_date' => '2026-12-15 00:00:00',
        ]);

        // Attach TWO responsibles (designerA + designerB) AND a manager as reviewer
        $plan->users()->attach($this->designerA->id, ['task_role' => 'responsible']);
        $plan->users()->attach($this->designerB->id, ['task_role' => 'responsible']);
        $plan->users()->attach($this->manager->id, ['task_role' => 'reviewer']);
        $plan->users()->attach($this->teamLead->id, ['task_role' => 'reviewer']);

        /** @var ContentPlanService $service */
        $service = app(ContentPlanService::class);

        // On-time initial delivery -> BOTH designerA (+12) and designerB (+12) credited independently
        Carbon::setTestNow(Carbon::parse('2026-12-10 18:00:00'));
        $service->submitForReview($plan, $this->designerA->id, 'https://drive.google.com/drive/folders/init1');

        // Late review -> teamLead gets -10; manager receives NOTHING!
        Carbon::setTestNow(Carbon::parse('2026-12-14 12:00:00'));
        $service->approvePlan($plan->fresh(), $this->teamLead->id);

        $this->assertSame(12, (int) $this->designerA->performancePointEntries()->applied()->sum('points'));
        $this->assertSame(12, (int) $this->designerB->performancePointEntries()->applied()->sum('points'));
        $this->assertSame(-10, (int) $this->teamLead->performancePointEntries()->applied()->sum('points'));
        $this->assertSame(0, PerformancePointEntry::where('user_id', $this->manager->id)->count());
    }

    public function test_scenario_08_overdue_sweep_buffer_idempotency_shift_reversal_and_anti_double_penalty(): void
    {
        /** @var PerformanceSweepService $sweep */
        $sweep = app(PerformanceSweepService::class);

        Carbon::setTestNow(Carbon::parse('2026-12-13 12:00:00'));

        // Due < 24 working hours ago (16 working hours = Fri weekend skipped) -> NOT flagged yet!
        $withinBuffer = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'تأخير أقل من 24 ساعة عمل',
            'status' => 'in_progress',
            'due_date' => Carbon::parse('2026-12-10 12:00:00'),
        ]);

        // Due > 24 working hours ago (Tue 12/08 10:00 -> Sun 12/13 12:00 = 34 working hrs) -> Flagged -15 ONCE
        $overduePost = PlanPost::create([
            'content_plan_id' => ContentPlan::create([
                'name' => 'خطة متأخرات',
                'client_id' => $this->client->id,
                'plan_type' => 'monthly',
                'status' => 'reviewed',
                'requires_review' => true,
                'start_date' => '2026-12-01',
                'end_date' => '2026-12-31',
                'planned_delivery_date' => '2026-12-31',
            ])->id,
            'target_date' => '2026-12-08',
            'deadline' => Carbon::parse('2026-12-08 10:00:00'),
            'designer_id' => $this->designerA->id,
            'post_type' => 'بوست متأخر',
        ]);

        // Run sweep TWICE -> withinBuffer clean, overduePost has ONLY 1 entry (-15)
        $sweep->sweepOverdueItems(200, Carbon::now());
        $sweep->sweepOverdueItems(200, Carbon::now());

        $this->assertSame(0, PerformancePointEntry::where('source_id', $withinBuffer->id)->count());
        $this->assertSame(1, PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $overduePost->id)->applied()->count());
        $this->assertSame(-15, (int) PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $overduePost->id)->applied()->sum('points'));

        // Scenario 8B: Later overduePost gets shifted via TaskWorkloadAllocation to 2026-12-14 -> sweep reverses -15 automatically!
        $alloc = TaskWorkloadAllocation::create([
            'user_id' => $this->designerA->id,
            'allocatable_type' => 'plan_post',
            'allocatable_id' => $overduePost->id,
            'work_date' => '2026-12-14',
            'allocated_hours' => 2,
            'is_shifted' => true,
            'shift_source' => 'auto',
            'shifted_from_date' => '2026-12-08',
        ]);
        $sweep->sweepOverdueItems(200, Carbon::now());
        $this->assertSame(0, (int) PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $overduePost->id)->applied()->sum('points'));

        // Remove shift and flag again, then deliver post -> overdue_open reverses cleanly and replaced ONLY by -20!
        $alloc->delete();
        $sweep->sweepOverdueItems(200, Carbon::now());
        $this->assertSame(-15, (int) PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $overduePost->id)->applied()->sum('points'));

        $overduePost->update(['delivered_at' => Carbon::now()]);
        $this->assertSame(-20, (int) PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $overduePost->id)->applied()->sum('points'));
    }

    public function test_scenario_09_rule_customization_toggles_waive_protection_and_manual_controls(): void
    {
        Sanctum::actingAs($this->manager);

        // Update delivery_on_time rule to +25 pts and 60 min grace
        $onTimeRule = PerformancePointRule::where('code', 'delivery_on_time')->firstOrFail();
        $this->putJson("/api/performance/rules/{$onTimeRule->id}", [
            'points' => 25,
            'grace_minutes' => 60,
        ])->assertOk();

        // Disable rejection penalty rule
        $rejectRule = PerformancePointRule::where('code', 'post_rejection_penalty')->firstOrFail();
        $this->putJson("/api/performance/rules/{$rejectRule->id}", [
            'points' => -4,
            'is_active' => false,
        ])->assertOk();

        // Task delivered 50 mins past due -> uses custom 60m grace & +25 points!
        $due = Carbon::parse('2026-12-08 16:00:00');
        Carbon::setTestNow($due->copy()->addMinutes(50));
        $customTask = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'مهمة بأوزان معدلة',
            'status' => 'completed',
            'due_date' => $due,
        ]);
        $this->assertSame(25, (int) PerformancePointEntry::where('source_id', $customTask->id)->applied()->sum('points'));

        // Disabled rejection rule skips penalty
        $plan = ContentPlan::create([
            'name' => 'خطة بدون خصم رفض',
            'client_id' => $this->client->id,
            'plan_type' => 'monthly',
            'status' => 'reviewed',
            'requires_review' => true,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-12-31',
        ]);
        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => '2026-12-08',
            'designer_id' => $this->designerA->id,
            'post_type' => 'بوست',
        ]);
        $post->update(['review_status' => 'rejected', 'rejection_history' => [['reason' => 'تجربة']]]);
        $this->assertSame(0, PerformancePointEntry::where('source_type', 'plan_post')->where('source_id', $post->id)->count());

        // Severe late task (> 24 working hrs) waived by manager MUST stay WAIVED across re-evaluation & manual bonus stacks cleanly
        Carbon::setTestNow(Carbon::parse('2026-12-13 13:00:00'));
        $lateTask = Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'مهمة متأخرة ثم معفاة',
            'status' => 'completed',
            'due_date' => Carbon::parse('2026-12-08 12:00:00'),
        ]);
        $lateEntry = PerformancePointEntry::where('source_id', $lateTask->id)->firstOrFail();
        $this->postJson("/api/performance/entries/{$lateEntry->id}/waive", [
            'waived_reason' => 'سبب عميل خارج الإرادة',
        ])->assertOk();

        // Touch task deadline -> WAIVED decision preserved!
        $lateTask->update(['due_date' => Carbon::parse('2026-12-08 10:00:00')]);
        $this->assertSame(PointEntryStatus::WAIVED, $lateEntry->fresh()->status);

        // Manual penalty & manual bonus validations
        $this->postJson('/api/performance/entries/manual', [
            'user_id' => $this->manager->id,
            'points' => 15,
            'reason_ar' => 'ممنوع للمدير',
        ])->assertStatus(422);

        $this->postJson('/api/performance/entries/manual', [
            'user_id' => $this->designerA->id,
            'points' => -8,
            'reason_ar' => 'خصم عدم حضور اجتماع المراجعة',
            'work_date' => '2026-12-12',
        ])->assertStatus(201);

        // Total for designerA in Dec: +25 - 8 = +17 (lateEntry waived)
        Sanctum::actingAs($this->designerA);
        $me = $this->getJson('/api/performance/me?month=2026-12')->assertOk();
        $this->assertSame(17, $me->json('data.summary.net_points'));
        $this->assertSame(20, $me->json('data.summary.waived_points'));
    }

    public function test_scenario_10_cross_month_isolation_department_filter_and_locked_snapshot_freeze(): void
    {
        // December task (+10) + January 2027 task (+15 early)
        Carbon::setTestNow(Carbon::parse('2026-12-15 15:00:00'));
        Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'مهمة ديسمبر',
            'status' => 'completed',
            'due_date' => Carbon::parse('2026-12-15 15:10:00'),
        ]);

        Carbon::setTestNow(Carbon::parse('2027-01-10 12:00:00'));
        Task::create([
            'project_id' => $this->project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designerA->id,
            'title' => 'مهمة يناير',
            'status' => 'completed',
            'due_date' => Carbon::parse('2027-01-10 15:00:00'),
        ]);

        Sanctum::actingAs($this->designerA);
        $dec = $this->getJson('/api/performance/me?month=2026-12')->assertOk();
        $jan = $this->getJson('/api/performance/me?month=2027-01')->assertOk();

        $this->assertSame(10, $dec->json('data.summary.net_points'));
        $this->assertSame(15, $jan->json('data.summary.net_points'));
        $this->assertSame(25, $dec->json('data.summary.lifetime_points'));
        $this->assertSame(25, $jan->json('data.summary.lifetime_points'));

        // Team filter by department & lock December snapshot
        Sanctum::actingAs($this->manager);
        $teamRes = $this->getJson("/api/performance/team?month=2026-12&department_id={$this->department->id}")->assertOk();
        $ids = collect($teamRes->json('data.leaderboard'))->pluck('user.id')->all();
        $this->assertContains($this->designerA->id, $ids);
        $this->assertContains($this->designerB->id, $ids);
        $this->assertNotContains($this->teamLead->id, $ids);

        $this->postJson('/api/performance/snapshots/generate', [
            'month' => '2026-12',
            'lock' => true,
        ])->assertOk();

        // Adding a late manual entry for Dec does NOT alter the already-locked Dec snapshot!
        $this->postJson('/api/performance/entries/manual', [
            'user_id' => $this->designerA->id,
            'points' => 50,
            'reason_ar' => 'إضافة بعد إغلاق الشهر',
            'work_date' => '2026-12-20',
        ])->assertStatus(201);

        app(PerformanceSweepService::class)->generateMonthlySnapshots('2026-12', null, false);

        $lockedSnap = PerformanceMonthlySnapshot::where('user_id', $this->designerA->id)
            ->where('month', '2026-12')
            ->firstOrFail();
        $this->assertTrue($lockedSnap->is_locked);
        $this->assertSame(10, $lockedSnap->net_points);
    }
}
