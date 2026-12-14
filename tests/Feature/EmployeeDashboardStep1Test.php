<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Modules\QuickTasks\Models\QuickTask;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmployeeDashboardStep1Test extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_employee_dashboard_fixes_kpi_dates_rejections_late_deliveries_and_reviewer_isolation(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00'));

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $designer = User::factory()->create(['role' => Role::EMPLOYEE]);
        $reviewer = User::factory()->create(['role' => Role::EMPLOYEE]);

        $client = Client::create(['name' => 'Dashboard Accuracy Client ' . uniqid()]);
        $project = Project::create([
            'name' => 'Dashboard Project ' . uniqid(),
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);
        $plan = ContentPlan::create([
            'name' => 'خطة ديسمبر الاختبارية',
            'client_id' => $client->id,
            'plan_type' => 'Content Marketing Plan',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-11-30 18:00:00',
        ]);

        // --- 1. Tasks: KPI must use due_date, NOT created_at ---
        $taskNovCreatedDueDec = Task::create([
            'project_id' => $project->id,
            'created_by' => $manager->id,
            'assigned_to' => $designer->id,
            'title' => 'مهمة منشأة في نوفمبر ومطلوبة في ديسمبر',
            'status' => 'completed',
            'due_date' => '2026-12-08 12:00:00',
        ]);
        $taskNovCreatedDueDec->forceFill(['created_at' => Carbon::parse('2026-11-28 10:00:00')])->saveQuietly();

        // Created in Dec, due in Jan -> should NOT enter Dec KPI, SHOULD appear in upcoming_tasks (>= now)
        Task::create([
            'project_id' => $project->id,
            'created_by' => $manager->id,
            'assigned_to' => $designer->id,
            'title' => 'مهمة ليناير',
            'status' => 'todo',
            'due_date' => '2027-01-05 12:00:00',
        ]);

        // Overdue task -> should enter shortcomings, NOT upcoming_tasks
        Task::create([
            'project_id' => $project->id,
            'created_by' => $manager->id,
            'assigned_to' => $designer->id,
            'title' => 'مهمة مشروع متأخرة',
            'status' => 'in_progress',
            'due_date' => '2026-12-09 10:00:00',
        ]);

        // --- 2. PlanPosts for Designer ---
        // Post A: delivered ON TIME and accepted -> counts completed & on-time
        $postOnTime = PlanPost::create([
            'content_plan_id' => $plan->id,
            'designer_id' => $designer->id,
            'reviewer_ids' => [$reviewer->id],
            'post_type' => 'تصميم',
            'target_date' => '2026-12-05',
            'deadline' => '2026-12-05 18:00:00',
            'delivered_at' => '2026-12-05 16:00:00',
            'review_status' => 'معتمد',
            'manager_review_status' => 'معتمد',
        ]);
        $postOnTime->forceFill(['created_at' => Carbon::parse('2026-11-27 09:00:00')])->saveQuietly();

        // Post B: delivered LATE (after deadline) -> counts completed, delivered_late = 1
        PlanPost::create([
            'content_plan_id' => $plan->id,
            'designer_id' => $designer->id,
            'reviewer_ids' => [$reviewer->id],
            'post_type' => 'تصميم',
            'target_date' => '2026-12-06',
            'deadline' => '2026-12-06 18:00:00',
            'delivered_at' => '2026-12-07 12:00:00',
            'review_status' => 'معتمد',
            'manager_review_status' => 'قيد الانتظار',
        ]);

        // Post C: delivered then REJECTED -> NOT completed, counts rejected = 1 & overdue = 1 (deadline < now)
        PlanPost::create([
            'content_plan_id' => $plan->id,
            'designer_id' => $designer->id,
            'reviewer_ids' => [$reviewer->id],
            'post_type' => 'فيديو',
            'target_date' => '2026-12-08',
            'deadline' => '2026-12-08 18:00:00',
            'delivered_at' => '2026-12-08 10:00:00',
            'review_status' => 'مرفوض',
            'manager_review_status' => 'قيد الانتظار',
        ]);

        // Post D: NOT delivered yet and past deadline -> reviewer must NOT be blamed!
        $overduePendingPost = PlanPost::create([
            'content_plan_id' => $plan->id,
            'designer_id' => $designer->id,
            'reviewer_ids' => [$reviewer->id],
            'post_type' => 'Static Posts',
            'publishing_platform' => json_encode(['Facebook', 'Instagram']),
            'target_date' => '2026-12-09',
            'deadline' => '2026-12-09 12:00:00',
            'delivered_at' => null,
            'review_status' => 'قيد الانتظار',
        ]);

        // Post E: Delivered by designer yesterday, waiting for reviewer approval -> reviewer review_queue!
        $otherDesigner = User::factory()->create(['role' => Role::EMPLOYEE]);
        $reviewPendingPost = PlanPost::create([
            'content_plan_id' => $plan->id,
            'designer_id' => $otherDesigner->id,
            'reviewer_ids' => [$reviewer->id],
            'post_type' => 'تصميم',
            'publishing_platform' => json_encode(['TikTok', 'Reels']),
            'target_date' => '2026-12-09',
            'deadline' => '2026-12-09 15:00:00',
            'delivered_at' => '2026-12-09 10:00:00',
            'review_status' => 'قيد الانتظار',
        ]);

        // --- 3. QuickTasks for Designer ---
        QuickTask::create([
            'created_by' => $manager->id,
            'assigned_to' => $designer->id,
            'title' => 'مهمة سريعة مرفوضة متأخرة',
            'deadline' => '2026-12-09 10:00:00',
            'status' => 'rejected',
        ]);

        // Verify Designer Dashboard
        Sanctum::actingAs($designer);
        $resDesigner = $this->getJson('/api/dashboard/employee')->assertOk();

        // Dec KPI for tasks must include Nov-created Dec-due task + overdue Dec task (total=2, completed=1 -> 50%)
        $resDesigner->assertJsonPath('data.kpi.tasks.total_this_month', 2)
            ->assertJsonPath('data.kpi.tasks.completion_rate', 50);

        // Posts stats: total=4, completed=2 (A & B; C is rejected!), rejected=1, pending=1 (D), overdue=2 (C & D), delivered_late=1 (B)
        $resDesigner->assertJsonPath('data.stats.posts.total', 4)
            ->assertJsonPath('data.stats.posts.completed', 2)
            ->assertJsonPath('data.stats.posts.rejected', 1)
            ->assertJsonPath('data.stats.posts.pending', 1)
            ->assertJsonPath('data.stats.posts.overdue', 2)
            ->assertJsonPath('data.stats.posts.delivered_late', 1);

        // Dec Posts KPI: 4 total, 2 completed -> 50%; 3 delivered (A,B,C), 2 on-time (A,C) -> 67% on_time_rate
        $resDesigner->assertJsonPath('data.kpi.posts.total_this_month', 4)
            ->assertJsonPath('data.kpi.posts.completion_rate', 50)
            ->assertJsonPath('data.kpi.posts.rejected_this_month', 1)
            ->assertJsonPath('data.kpi.posts.delivered_late_this_month', 1)
            ->assertJsonPath('data.kpi.posts.on_time_rate', 67);

        // QuickTasks: rejected=1, overdue=1, pending=0, completed=0
        $resDesigner->assertJsonPath('data.stats.quick_tasks.rejected', 1)
            ->assertJsonPath('data.stats.quick_tasks.overdue', 1)
            ->assertJsonPath('data.stats.quick_tasks.pending', 0)
            ->assertJsonPath('data.stats.quick_tasks.completed', 0);

        // Shortcomings must capture: 1 overdue task + 1 rejected/overdue post (C) + 1 overdue post (D) + 1 rejected/overdue quick task = 4 total (2 rejected, 4 overdue)
        $resDesigner->assertJsonPath('data.shortcomings.total_count', 4)
            ->assertJsonPath('data.shortcomings.rejected_count', 2)
            ->assertJsonPath('data.shortcomings.overdue_count', 4);
        $this->assertCount(4, $resDesigner->json('data.shortcomings.items'));
        // Rejected items must be prioritized at top of shortcomings
        $this->assertTrue($resDesigner->json('data.shortcomings.items.0.is_rejected'));

        $shortcomingTitles = collect($resDesigner->json('data.shortcomings.items'))->pluck('title')->implode(' | ');
        $this->assertStringContainsString('Static Posts — Facebook، Instagram', $shortcomingTitles);
        $this->assertStringNotContainsString('["Facebook","Instagram"]', $shortcomingTitles);

        $overduePostItem = collect($resDesigner->json('data.shortcomings.items'))
            ->firstWhere('id', $overduePendingPost->id);
        $this->assertNotNull($overduePostItem);
        $this->assertSame("/plan-board/{$plan->id}?postId={$overduePendingPost->id}", $overduePostItem['route']);

        // Strict upcoming priorities: overdue task MUST NOT appear in upcoming_tasks, only Jan 2027 task!
        $this->assertCount(1, $resDesigner->json('data.priorities.upcoming_tasks'));
        $this->assertSame('مهمة ليناير', $resDesigner->json('data.priorities.upcoming_tasks.0.title'));
        $this->assertCount(0, $resDesigner->json('data.priorities.upcoming_posts'));

        // Verify Reviewer Isolation:
        // Post D (undelivered by designer) must NOT inflate reviewer's stats.posts or review_queue!
        // Only $reviewPendingPost (delivered, awaiting reviewer) counts in review_queue (pending=1, overdue=1)!
        Sanctum::actingAs($reviewer);
        $resReviewer = $this->getJson('/api/dashboard/employee')->assertOk();

        $resReviewer->assertJsonPath('data.stats.posts.total', 0)
            ->assertJsonPath('data.stats.posts.overdue', 0)
            ->assertJsonPath('data.stats.review_queue.pending', 1)
            ->assertJsonPath('data.stats.review_queue.overdue', 1)
            ->assertJsonPath('data.review_queue.pending', 1)
            ->assertJsonCount(1, 'data.review_queue.items')
            ->assertJsonPath('data.review_queue.items.0.id', $reviewPendingPost->id)
            ->assertJsonPath('data.review_queue.items.0.title', 'تصميم — TikTok، Reels')
            ->assertJsonPath('data.review_queue.items.0.route', "/plan-board/{$plan->id}?postId={$reviewPendingPost->id}");

        // When reviewer submits their approval inside multi-reviewer status map, review_queue drops to 0
        $reviewPendingPost->forceFill([
            'reviewers_statuses' => [(string) $reviewer->id => 'معتمد'],
        ])->save();

        $this->getJson('/api/dashboard/employee')
            ->assertOk()
            ->assertJsonPath('data.stats.review_queue.pending', 0)
            ->assertJsonCount(0, 'data.review_queue.items');
    }
}
