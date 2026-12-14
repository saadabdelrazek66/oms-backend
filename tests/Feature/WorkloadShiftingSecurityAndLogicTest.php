<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Services\WorkloadCascadingService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WorkloadShiftingSecurityAndLogicTest extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $employeeA;
    private User $employeeB;
    private Carbon $baseSaturday;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        }

        // تثبيت اليوم إلى السبت القادم (يوم عمل صالح في النظام، والأحد والاثنين أيام عمل)
        $this->baseSaturday = Carbon::today()->next(Carbon::SATURDAY)->startOfDay();
        Carbon::setTestNow($this->baseSaturday->copy()->setTime(9, 0));

        $workingDays = ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'];

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'manager-wl@octomedia.com',
            'daily_work_hours' => 8.0,
            'working_days' => $workingDays,
        ]);

        $this->employeeA = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'email' => 'emp-a-wl@octomedia.com',
            'daily_work_hours' => 8.0,
            'working_days' => $workingDays,
        ]);

        $this->employeeB = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'email' => 'emp-b-wl@octomedia.com',
            'daily_work_hours' => 8.0,
            'working_days' => $workingDays,
        ]);

        // صلاحيات تامة للموظفين على صفحات العرض والمهام للمشاريع/المهام السريعة دون workload.manage
        $empPerms = Permission::whereIn('code', [
            'workload.view', 'tasks.view', 'tasks.edit',
            'quick_tasks.view', 'quick_tasks.create', 'quick_tasks.edit', 'quick_tasks.review',
            'posts.view', 'plans.view',
        ])->pluck('id')->all();

        $this->employeeA->permissions()->sync($empPerms);
        $this->employeeA->forceFill(['has_custom_permissions' => true])->save();
        $this->employeeB->permissions()->sync($empPerms);
        $this->employeeB->forceFill(['has_custom_permissions' => true])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeProject(string $startDate, string $endDate): Project
    {
        $project = Project::create([
            'name' => 'مشروع اختبار التشفيت',
            'status' => 'جاري التنفيذ',
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]);
        $project->users()->sync([$this->manager->id, $this->employeeA->id, $this->employeeB->id]);
        return $project;
    }

    private function makePlanAndPost(array $postOverrides = []): array
    {
        $client = Client::create(['name' => 'عميل اختبار']);
        $plan = ContentPlan::create([
            'name' => 'خطة اختبار',
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'planned_delivery_date' => $this->baseSaturday->copy()->addDays(14)->toDateTimeString(),
            'planned_review_date' => $this->baseSaturday->copy()->addDays(12)->toDateTimeString(),
            'requires_review' => false,
            'status' => 'reviewed',
            'start_date' => $this->baseSaturday->toDateString(),
            'end_date' => $this->baseSaturday->copy()->addDays(14)->toDateString(),
        ]);

        $post = PlanPost::create(array_merge([
            'content_plan_id' => $plan->id,
            'target_date' => $this->baseSaturday->copy()->addDays(3)->toDateString(),
            'deadline' => $this->baseSaturday->copy()->setTime(15, 0)->format('Y-m-d H:i:s'),
            'designer_id' => $this->employeeA->id,
            'post_type' => 'تصميم',
            'estimated_hours' => 3.0,
            'actual_publish_status' => 'لم يتم',
            'finance_status' => 'غير ممول',
        ], $postOverrides));

        return [$plan, $post];
    }

    public function test_employee_cannot_trigger_admin_cascade_or_tamper_with_colleague_tasks(): void
    {
        $sat = $this->baseSaturday->toDateString();
        $sun = $this->baseSaturday->copy()->addDay()->toDateString();

        $project = $this->makeProject($sat, $this->baseSaturday->copy()->addDays(10)->toDateString());
        $taskForB = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeB->id,
            'title' => 'مهمة الموظف ب',
            'status' => 'todo',
            'priority' => 'medium',
            'due_date' => $sat,
            'estimated_hours' => 3.0,
        ]);

        [, $postForB] = $this->makePlanAndPost([
            'designer_id' => $this->employeeB->id,
            'is_displaced' => true,
            'original_deadline' => $sat . ' 15:00:00',
        ]);

        // 1. الموظف العادي يُمنع من مسارات الطوارئ واسترجاع الموعد الأصلي
        $this->actingAs($this->employeeA, 'sanctum')
            ->postJson('/api/workload/cascade-urgent', [
                'user_id' => $this->employeeB->id,
                'date' => $sat,
                'urgent_id' => $taskForB->id,
                'urgent_type' => 'task',
                'urgent_title' => 'تلاعب',
            ])
            ->assertStatus(403);

        $this->actingAs($this->employeeA, 'sanctum')
            ->postJson('/api/workload/rollback-urgent', [
                'user_id' => $this->employeeB->id,
            ])
            ->assertStatus(403);

        $this->actingAs($this->employeeA, 'sanctum')
            ->postJson("/api/plan-posts/{$postForB->id}/restore-deadline")
            ->assertStatus(403);

        $this->actingAs($this->employeeA, 'sanctum')
            ->postJson("/api/tasks/{$taskForB->id}/restore-due-date")
            ->assertStatus(403);

        // 2. ثغرة IDOR: الموظف A يحاول ترحيل مهمة تخص الموظف B (سواء بتمرير user_id لـ B أو بانتحالها لنفسه)
        $this->actingAs($this->employeeA, 'sanctum')
            ->postJson('/api/workload/shift-hours', [
                'user_id' => $this->employeeB->id,
                'task_type' => 'task',
                'task_id' => $taskForB->id,
                'hours' => 1,
                'from_date' => $sat,
                'to_date' => $sun,
            ])
            ->assertStatus(403);

        $this->actingAs($this->employeeA, 'sanctum')
            ->postJson('/api/workload/shift-hours', [
                'task_type' => 'task',
                'task_id' => $taskForB->id,
                'hours' => 1,
                'from_date' => $sat,
                'to_date' => $sun,
            ])
            ->assertStatus(403);

        // 3. الموظف A يمكنه ترحيل مهمته الشخصية فقط بشكل صحيح
        $taskForA = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة الموظف أ',
            'status' => 'todo',
            'priority' => 'medium',
            'due_date' => $sat,
            'estimated_hours' => 3.0,
        ]);

        $this->actingAs($this->employeeA, 'sanctum')
            ->postJson('/api/workload/shift-hours', [
                'task_type' => 'task',
                'task_id' => $taskForA->id,
                'hours' => 1.5,
                'from_date' => $sat,
                'to_date' => $sun,
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_shift_boundaries_block_same_day_past_weekend_target_date_and_project_end(): void
    {
        $sat = $this->baseSaturday->toDateString();
        $sun = $this->baseSaturday->copy()->addDay()->toDateString();
        $mon = $this->baseSaturday->copy()->addDays(2)->toDateString();
        $tue = $this->baseSaturday->copy()->addDays(3)->toDateString();
        $friday = $this->baseSaturday->copy()->addDays(6)->toDateString();
        $yesterday = $this->baseSaturday->copy()->subDay()->toDateString();

        $project = $this->makeProject($sat, $sun); // المشروع ينتهي الأحد
        $task = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة مقيدة بتاريخ المشروع',
            'status' => 'todo',
            'priority' => 'medium',
            'due_date' => $sat,
            'estimated_hours' => 3.0,
        ]);

        [, $post] = $this->makePlanAndPost([
            'target_date' => $sun, // النشر المخطط الأحد
            'deadline' => $sat . ' 15:00:00',
        ]);

        // نفس التاريخ
        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/workload/shift-hours', [
                'user_id' => $this->employeeA->id,
                'task_type' => 'task',
                'task_id' => $task->id,
                'hours' => 1,
                'from_date' => $sat,
                'to_date' => $sat,
            ])->assertStatus(422);

        // تاريخ في الماضي
        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/workload/shift-hours', [
                'user_id' => $this->employeeA->id,
                'task_type' => 'task',
                'task_id' => $task->id,
                'hours' => 1,
                'from_date' => $sat,
                'to_date' => $yesterday,
            ])->assertStatus(422);

        // يوم عطلة أسبوعية للموظف (الجمعة)
        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/workload/shift-hours', [
                'user_id' => $this->employeeA->id,
                'task_type' => 'task',
                'task_id' => $task->id,
                'hours' => 1,
                'from_date' => $sat,
                'to_date' => $friday,
            ])->assertStatus(422);

        // تجاوز نهاية المشروع
        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/workload/shift-hours', [
                'user_id' => $this->employeeA->id,
                'task_type' => 'task',
                'task_id' => $task->id,
                'hours' => 1,
                'from_date' => $sat,
                'to_date' => $mon,
            ])->assertStatus(422);

        // تجاوز تاريخ النشر المخطط لمنشور الخطة
        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/workload/shift-hours', [
                'user_id' => $this->employeeA->id,
                'task_type' => 'plan_post',
                'task_id' => $post->id,
                'hours' => 1,
                'from_date' => $sat,
                'to_date' => $tue,
            ])->assertStatus(422);
    }

    public function test_manual_shifts_preserved_during_auto_rollback_and_domino_preserves_root_origin(): void
    {
        $sat = $this->baseSaturday->toDateString();
        $sun = $this->baseSaturday->copy()->addDay()->toDateString();
        $mon = $this->baseSaturday->copy()->addDays(2)->toDateString();

        $project = $this->makeProject($sat, $this->baseSaturday->copy()->addDays(10)->toDateString());

        // المهمة 1 (4 ساعات السبت): سيتم تشفيت 2 ساعة منها يدوياً إلى الأحد
        $manualTask = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة منقولة يدوياً',
            'status' => 'todo',
            'priority' => 'high',
            'due_date' => $sat,
            'estimated_hours' => 4.0,
        ]);

        // المهمة 2 (4 ساعات السبت، أولوية منخفضة)
        $normalTaskSat = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة عادية السبت',
            'status' => 'todo',
            'priority' => 'low',
            'due_date' => $sat,
            'estimated_hours' => 4.0,
        ]);

        // المهمة 3 (6 ساعات الأحد، أولوية متوسطة) -> مع الـ 2 ساعة اليدوية يصبح الأحد 8 ساعات ممتلئ
        Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة الأحد الممتلئة',
            'status' => 'todo',
            'priority' => 'medium',
            'due_date' => $sun,
            'estimated_hours' => 6.0,
        ]);

        $service = app(WorkloadCascadingService::class);
        $service->shiftTaskHours($this->employeeA->id, 'task', $manualTask->id, 2.0, $sat, $sun, 'ترحيل يدوي مقصود', 'manual');

        // إنشاء مهمة سريعة عاجلة بـ 4 ساعات يوم السبت -> يفيض السبت إلى 10 س، ثم يفيض الأحد إلى الاثنين (دومينو!)
        $urgentQuick = QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة عاجلة تكسر السعة',
            'deadline' => $sat . ' 16:00:00',
            'estimated_hours' => 4.0,
            'is_urgent' => true,
            'status' => 'pending',
        ]);

        $service->autoCascadeWorkload($this->employeeA->id, Carbon::parse($sat), $urgentQuick, $urgentQuick->title, 'quick_task');

        // الأحد كان ممتلئاً، لذلك يجب أن يظهر ترحيل ليوم الاثنين مع مصدر auto مرتبط بـ quick_task
        $monAlloc = TaskWorkloadAllocation::where('user_id', $this->employeeA->id)
            ->whereDate('work_date', $mon)
            ->first();
        $this->assertNotNull($monAlloc, 'يجب أن يمتد الترحيل المتتالي ليوم الاثنين بسبب امتلاء الأحد.');
        $this->assertEquals('auto', $monAlloc->shift_source);
        $this->assertEquals('quick_task', $monAlloc->cascade_source_type);
        $this->assertEquals($urgentQuick->id, $monAlloc->cascade_source_id);

        // الآن تكتمل المهمة السريعة العاجلة عبر endpoint المراجعة -> يعود الفائض التلقائي فقط ولا يُمس الترحيل اليدوي!
        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/quick-tasks/{$urgentQuick->id}/review", [
                'status_changed_to' => 'completed',
                'feedback_text' => 'تم الإنجاز',
            ])
            ->assertStatus(200);

        $manualAllocStillOnSun = TaskWorkloadAllocation::where('user_id', $this->employeeA->id)
            ->where('allocatable_type', 'task')
            ->where('allocatable_id', $manualTask->id)
            ->whereDate('work_date', $sun)
            ->first();

        $this->assertNotNull($manualAllocStillOnSun, 'الترحيل اليدوي يجب أن يبقى محفوظاً ولا يُرجعه autoRollback.');
        $this->assertEquals(2.0, (float) $manualAllocStillOnSun->allocated_hours);
        $this->assertEquals('manual', $manualAllocStillOnSun->shift_source);
    }

    public function test_plan_post_update_delete_and_user_tasks_cleanup(): void
    {
        $sat = $this->baseSaturday->toDateString();
        $sun = $this->baseSaturday->copy()->addDay()->toDateString();

        [$plan, $post] = $this->makePlanAndPost([
            'estimated_hours' => 4.0,
            'target_date' => $this->baseSaturday->copy()->addDays(4)->toDateString(),
            'deadline' => $sat . ' 15:00:00',
        ]);

        $service = app(WorkloadCascadingService::class);
        $service->shiftTaskHours($this->employeeA->id, 'plan_post', $post->id, 3.0, $sat, $sun, 'نقل جزئي', 'manual');

        // 1. تقليص الساعات المقدرة للمنشور من 4 إلى 2 -> يقلّص تخصيصات الساعات إلى 2 كحد أقصى
        $this->actingAs($this->manager, 'sanctum')
            ->putJson("/api/plan-posts/{$post->id}", [
                'estimated_hours' => 2.0,
            ])
            ->assertStatus(200);

        $sumAfterShrink = (float) TaskWorkloadAllocation::where('allocatable_type', 'plan_post')
            ->where('allocatable_id', $post->id)
            ->sum('allocated_hours');
        $this->assertLessThanOrEqual(2.0, $sumAfterShrink);

        // 2. تفعيل العاجل بواسطة المدير لا يقفل حقل is_urgent في locked_fields
        $this->actingAs($this->manager, 'sanctum')
            ->putJson("/api/plan-posts/{$post->id}", [
                'is_urgent' => true,
            ])
            ->assertStatus(200);

        $post->refresh();
        $locked = is_array($post->locked_fields) ? $post->locked_fields : [];
        $this->assertNotContains('is_urgent', $locked);

        // 3. تسليم المنشور ينظف الساعات المستقبلية ولا يظهر مشفتاً في getUserTasks
        $this->actingAs($this->manager, 'sanctum')
            ->putJson("/api/plan-posts/{$post->id}", [
                'delivery_links' => 'https://drive.google.com/file/d/workload-cleanup-test/view',
                'delivered_at' => now()->format('Y-m-d H:i:s'),
            ])
            ->assertStatus(200);

        $tasksRes = $this->actingAs($this->employeeA, 'sanctum')
            ->getJson('/api/user-tasks')
            ->assertStatus(200);

        $postItem = collect($tasksRes->json('tasks.data'))->firstWhere('id', $post->id);
        $this->assertNotNull($postItem);
        $this->assertEquals(0, $postItem['shifted_hours_to_future']);
        $this->assertFalse($postItem['is_partially_shifted']);

        // 4. حذف منشور مُرحّل ينظف أي تخصيصات يتيمة مرتبطة به
        [, $post2] = $this->makePlanAndPost([
            'estimated_hours' => 3.0,
            'target_date' => $this->baseSaturday->copy()->addDays(4)->toDateString(),
            'deadline' => $sat . ' 15:00:00',
        ]);
        $service->shiftTaskHours($this->employeeA->id, 'plan_post', $post2->id, 1.0, $sat, $sun, 'اختبار حذف', 'manual');

        $this->actingAs($this->manager, 'sanctum')
            ->deleteJson("/api/plan-posts/{$post2->id}")
            ->assertStatus(200);

        $remainingAllocs = TaskWorkloadAllocation::where('allocatable_type', 'plan_post')
            ->where('allocatable_id', $post2->id)
            ->count();
        $this->assertEquals(0, $remainingAllocs);
    }

    public function test_project_task_urgent_updates_and_delete_cleanup(): void
    {
        $sat = $this->baseSaturday->toDateString();
        $sun = $this->baseSaturday->copy()->addDay()->toDateString();

        $project = $this->makeProject($sat, $this->baseSaturday->copy()->addDays(10)->toDateString());

        // مهمة عادية يوم الأحد (6 ساعات)
        Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة عادية الأحد',
            'status' => 'todo',
            'priority' => 'low',
            'due_date' => $sun,
            'estimated_hours' => 6.0,
        ]);

        // إنشاء مهمة عاجلة يوم السبت ثم نقل موعدها للأحد عبر update
        $urgentTask = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة مشروع عاجلة',
            'status' => 'todo',
            'priority' => 'high',
            'due_date' => $sat,
            'estimated_hours' => 4.0,
            'is_urgent' => true,
        ]);

        $res = $this->actingAs($this->manager, 'sanctum')
            ->putJson("/api/tasks/{$urgentTask->id}", [
                'due_date' => $sun,
            ])
            ->assertStatus(200)
            ->assertJsonStructure(['displaced_items', 'rolled_back_items', 'cascade_warning']);

        $this->assertGreaterThan(0, count($res->json('displaced_items')));

        // حذف المهمة العاجلة يعيد الفائض المترتب عليها وينظف أي تخصيصات لها
        $this->actingAs($this->manager, 'sanctum')
            ->deleteJson("/api/tasks/{$urgentTask->id}")
            ->assertStatus(200);

        $this->assertEquals(0, TaskWorkloadAllocation::where('allocatable_type', 'task')->where('allocatable_id', $urgentTask->id)->count());
    }

    public function test_quick_tasks_full_lifecycle_shift_and_index_metadata(): void
    {
        $sat = $this->baseSaturday->toDateString();
        $sun = $this->baseSaturday->copy()->addDay()->toDateString();

        // مهمة سريعة عادية 6 ساعات السبت
        $normalQt = QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة سريعة عادية',
            'deadline' => $sat . ' 15:00:00',
            'estimated_hours' => 6.0,
            'is_urgent' => false,
            'status' => 'pending',
        ]);

        // مهمة سريعة ثانية تُنشأ غير عاجلة ثم تُحوّل لعاجلة عند التعديل -> تشغّل الترحيل التلقائي!
        $secondQt = QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة سريعة تصبح عاجلة',
            'deadline' => $sat . ' 16:00:00',
            'estimated_hours' => 4.0,
            'is_urgent' => false,
            'status' => 'pending',
        ]);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/quick-tasks/{$secondQt->id}", [
                'is_urgent' => true,
            ])
            ->assertStatus(200);

        $indexRes = $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/quick-tasks')
            ->assertStatus(200);

        $normalQtData = collect($indexRes->json('data.data'))->firstWhere('id', $normalQt->id);
        $this->assertNotNull($normalQtData);
        $this->assertTrue($normalQtData['is_displaced']);
        $this->assertTrue($normalQtData['is_partially_shifted']);
        $this->assertEquals(2.0, (float) $normalQtData['shifted_hours_to_future']);
        $this->assertEquals($sat, $normalQtData['shift_source_date']);
        $this->assertEquals(4.0, (float) $normalQtData['available_shift_hours']);

        // حذف المهمة العاجلة عبر API ينظف تخصيصاتها ويعيد المهمة العادية لموعدها
        $this->actingAs($this->manager, 'sanctum')
            ->deleteJson("/api/quick-tasks/{$secondQt->id}")
            ->assertStatus(200);

        $normalQt->refresh();
        $this->assertFalse((bool) $normalQt->is_displaced);
        $this->assertEquals(0, TaskWorkloadAllocation::where('allocatable_type', 'quick_task')->where('allocatable_id', $normalQt->id)->where('is_shifted', true)->count());
    }
}
