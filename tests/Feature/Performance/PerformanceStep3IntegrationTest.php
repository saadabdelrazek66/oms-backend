<?php

namespace Tests\Feature\Performance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\Performance\Database\Seeders\PerformanceRuleSeeder;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Enums\PointSourceType;
use App\Modules\Performance\Models\PerformancePointEntry;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Services\ContentPlanService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PerformanceStep3IntegrationTest extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $designer;
    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        $this->seed(PerformanceRuleSeeder::class);

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'job_title' => 'Operations Manager',
            'work_type' => WorkType::ONSITE,
        ]);

        $this->designer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        $this->reviewer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Account Manager',
            'work_type' => WorkType::ONSITE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_project_task_sets_completed_at_scores_automatically_and_reverses_when_reopened(): void
    {
        $project = Project::create([
            'name' => 'Step 3 Task Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-08 15:30:00'));

        $task = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designer->id,
            'title' => 'تصميم بنر الرئيسية',
            'status' => 'todo',
            'priority' => 'high',
            'is_urgent' => true,
            'due_date' => Carbon::parse('2026-12-08 17:00:00'),
        ]);

        $task->update(['status' => 'completed']);
        $task->refresh();

        $this->assertNotNull($task->completed_at);
        // 90 mins early => delivery_early (+15) + urgent_on_time_bonus (+5) = +20
        $this->assertSame(
            20,
            (int) PerformancePointEntry::where('source_type', PointSourceType::TASK->value)
                ->where('source_id', $task->id)
                ->applied()
                ->sum('points')
        );

        // Reopening task reverses applied entries cleanly
        $task->update(['status' => 'in_progress']);
        $task->refresh();

        $this->assertNull($task->completed_at);
        $this->assertSame(
            0,
            (int) PerformancePointEntry::where('source_type', PointSourceType::TASK->value)
                ->where('source_id', $task->id)
                ->applied()
                ->sum('points')
        );
    }

    public function test_quick_task_respects_workload_shifting_on_automatic_completion(): void
    {
        $qt = QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->designer->id,
            'title' => 'مهمة سريعة مشفتة',
            'status' => 'in_progress',
            'deadline' => Carbon::parse('2026-12-08 16:00:00'),
            'estimated_hours' => 2,
            'is_displaced' => true,
        ]);

        TaskWorkloadAllocation::create([
            'user_id' => $this->designer->id,
            'allocatable_type' => 'quick_task',
            'allocatable_id' => $qt->id,
            'work_date' => '2026-12-09',
            'allocated_hours' => 2,
            'is_shifted' => true,
            'shift_source' => 'auto',
            'shifted_from_date' => '2026-12-08',
            'shift_reason' => 'تم ترحيل الساعات لليوم التالي',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-09 17:30:00'));
        $qt->update(['status' => 'completed']);

        $entry = PerformancePointEntry::where('source_type', PointSourceType::QUICK_TASK->value)
            ->where('source_id', $qt->id)
            ->applied()
            ->firstOrFail();

        $this->assertSame('delivery_on_time', $entry->rule_code);
        $this->assertSame(10, $entry->points);
        $this->assertTrue($entry->is_displaced_snapshot);
    }

    public function test_plan_post_evaluates_delivery_clean_approval_and_rejection_reversal(): void
    {
        $client = Client::create(['name' => 'Step 3 Post Client']);
        $plan = ContentPlan::create([
            'name' => 'خطة بوستات التقييم',
            'client_id' => $client->id,
            'plan_type' => 'monthly',
            'status' => 'reviewed',
            'requires_review' => true,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-12-25',
        ]);

        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => '2026-12-08',
            'deadline' => Carbon::parse('2026-12-08 17:00:00'),
            'designer_id' => $this->designer->id,
            'post_type' => 'تصميم',
        ]);

        // Delivered on time => +10
        $post->update(['delivered_at' => Carbon::parse('2026-12-08 16:45:00')]);
        // Approved cleanly => +5
        $post->update(['department_approved_at' => Carbon::parse('2026-12-08 17:10:00')]);

        $this->assertSame(
            15,
            (int) PerformancePointEntry::where('source_type', PointSourceType::PLAN_POST->value)
                ->where('source_id', $post->id)
                ->applied()
                ->sum('points')
        );

        // Manager rejects post -> clean_approval bonus reversed, rejection penalty (-4) applied -> net +6
        $post->update([
            'manager_review_status' => 'rejected',
            'manager_rejection_history' => [['reason' => 'تعديل ألوان']],
        ]);

        $cleanEntry = PerformancePointEntry::where('idempotency_key', "plan_post:{$post->id}:clean_approval")->first();
        $this->assertSame(PointEntryStatus::REVERSED, $cleanEntry?->status);

        $this->assertSame(
            6,
            (int) PerformancePointEntry::where('source_type', PointSourceType::PLAN_POST->value)
                ->where('source_id', $post->id)
                ->applied()
                ->sum('points')
        );
    }

    public function test_content_plan_stages_evaluate_responsible_and_reviewer_separately(): void
    {
        $client = Client::create(['name' => 'Step 3 Plan Client']);
        $plan = ContentPlan::create([
            'name' => 'خطة التقييم التلقائي',
            'client_id' => $client->id,
            'plan_type' => 'monthly',
            'status' => 'pending',
            'requires_review' => true,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_initial_delivery_date' => '2026-12-10 00:00:00',
            'planned_review_date' => '2026-12-12 00:00:00',
            'planned_delivery_date' => '2026-12-15 00:00:00',
        ]);

        $plan->users()->attach($this->designer->id, ['task_role' => 'responsible']);
        $plan->users()->attach($this->reviewer->id, ['task_role' => 'reviewer']);

        /** @var ContentPlanService $service */
        $service = app(ContentPlanService::class);

        // Same day afternoon 2026-12-10 16:00:00 must be ON TIME (+12 for responsible)
        Carbon::setTestNow(Carbon::parse('2026-12-10 16:00:00'));
        $service->submitForReview($plan, $this->designer->id, 'https://drive.google.com/drive/folders/abc123');

        // Reviewer approves late on 2026-12-14 (2 days after planned_review_date 2026-12-12) => -10 for reviewer
        Carbon::setTestNow(Carbon::parse('2026-12-14 11:00:00'));
        $service->approvePlan($plan->fresh(), $this->reviewer->id);

        // Final delivery on 2026-12-15 => +12 for responsible
        Carbon::setTestNow(Carbon::parse('2026-12-15 15:00:00'));
        $service->submitFinalDelivery($plan->fresh(), 'https://drive.google.com/drive/folders/final123');

        $designerPlanPoints = (int) PerformancePointEntry::where('source_type', PointSourceType::CONTENT_PLAN->value)
            ->where('source_id', $plan->id)
            ->where('user_id', $this->designer->id)
            ->applied()
            ->sum('points');

        $reviewerPlanPoints = (int) PerformancePointEntry::where('source_type', PointSourceType::CONTENT_PLAN->value)
            ->where('source_id', $plan->id)
            ->where('user_id', $this->reviewer->id)
            ->applied()
            ->sum('points');

        $this->assertSame(24, $designerPlanPoints);
        $this->assertSame(-10, $reviewerPlanPoints);
    }
}
