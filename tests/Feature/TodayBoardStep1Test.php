<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Services\WorkloadCascadingService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TodayBoardStep1Test extends TestCase
{
    use DatabaseTransactions;

    private User $employee;
    private User $manager;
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

        $this->baseSaturday = Carbon::today()->next(Carbon::SATURDAY)->startOfDay();
        Carbon::setTestNow($this->baseSaturday->copy()->setTime(11, 30));

        $workingDays = ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'];

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'manager-tb-s1@octomedia.com',
            'daily_work_hours' => 8.0,
            'working_days' => $workingDays,
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
        ]);

        $this->employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'email' => 'emp-tb-s1@octomedia.com',
            'daily_work_hours' => 8.0,
            'working_days' => $workingDays,
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
        ]);

        $empPerms = Permission::whereIn('code', ['workload.view', 'tasks.view', 'quick_tasks.view', 'posts.view'])->pluck('id')->all();
        $this->employee->permissions()->sync($empPerms);
        $this->employee->forceFill(['has_custom_permissions' => true])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_fully_shifted_task_stays_in_alerts_only_and_partial_shift_exposes_target_date(): void
    {
        $sat = $this->baseSaturday->toDateString();
        $mon = $this->baseSaturday->copy()->addDays(2)->toDateString();

        $project = Project::create([
            'name' => 'مشروع لوحة اليوم',
            'status' => 'جاري التنفيذ',
            'start_date' => $sat,
            'end_date' => $this->baseSaturday->copy()->addDays(10)->toDateString(),
        ]);

        $fullShiftTask = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة مرحلة بالكامل',
            'status' => 'todo',
            'priority' => 'low',
            'due_date' => $sat,
            'estimated_hours' => 3.0,
        ]);

        $partialShiftTask = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة مرحلة جزئياً',
            'status' => 'in_progress',
            'priority' => 'medium',
            'due_date' => $sat,
            'estimated_hours' => 4.0,
        ]);

        $service = app(WorkloadCascadingService::class);
        $service->shiftTaskHours($this->employee->id, 'task', $fullShiftTask->id, 3.0, $sat, $mon, 'ضغط العمل', 'manual');
        $service->shiftTaskHours($this->employee->id, 'task', $partialShiftTask->id, 1.5, $sat, $mon, 'تأجيل جزء', 'manual');

        $res = $this->actingAs($this->employee, 'sanctum')
            ->getJson("/api/workload/today-board?date={$sat}")
            ->assertStatus(200);

        $timeline = collect($res->json('data.timeline_items'));
        $alerts = collect($res->json('data.shifts_alerts'));

        // المهمة المرحلة بالكامل لا تظهر في التايم لاين ولا تستهلك 30 دقيقة وهمية ولا تعد في الإجمالي
        $this->assertNull($timeline->firstWhere('id', $fullShiftTask->id));
        $this->assertEquals(1, $res->json('data.stats.total_tasks_count'));
        $this->assertEquals(2.5, (float) $res->json('data.stats.total_hours_today'));

        // تنبيه الترحيل الكامل موجود مع to_date و target_date الصحيحين
        $fullAlert = $alerts->firstWhere('task_id', $fullShiftTask->id);
        $this->assertNotNull($fullAlert);
        $this->assertEquals('shifted_out', $fullAlert['type']);
        $this->assertTrue($fullAlert['is_full_shift']);
        $this->assertEquals($mon, $fullAlert['to_date']);
        $this->assertEquals($mon, $fullAlert['target_date']);
        $this->assertEquals(3.0, (float) $fullAlert['hours']);

        // المهمة المرحلة جزئياً تظهر بـ 2.5 س اليوم وتحتوي على shifted_to_date = $mon
        $partialItem = $timeline->firstWhere('id', $partialShiftTask->id);
        $this->assertNotNull($partialItem);
        $this->assertEquals(2.5, (float) $partialItem['allocated_hours_today']);
        $this->assertEquals(1.5, (float) $partialItem['shifted_hours_to_future']);
        $this->assertEquals($mon, $partialItem['shifted_to_date']);
        $this->assertEquals($mon, $partialItem['restore_target_date']);

        // استرجاع الساعات باستخدام target_date من التنبيه ينجح بدون خطأ 422
        $this->actingAs($this->employee, 'sanctum')
            ->postJson('/api/workload/restore-shifted-hours', [
                'task_type' => 'task',
                'task_id' => $fullShiftTask->id,
                'target_date' => $fullAlert['target_date'],
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_timeline_places_completed_first_prioritizes_rejected_and_highlights_current_slot(): void
    {
        $sat = $this->baseSaturday->toDateString();

        $project = Project::create([
            'name' => 'مشروع الترتيب الزمني',
            'status' => 'جاري التنفيذ',
            'start_date' => $sat,
            'end_date' => $this->baseSaturday->copy()->addDays(10)->toDateString(),
        ]);

        // 1. مهمة منجزة (2 ساعة: من 9:00 ص إلى 11:00 ص)
        $completedTask = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة الصباح المنجزة',
            'status' => 'completed',
            'priority' => 'low',
            'due_date' => $sat,
            'estimated_hours' => 2.0,
        ]);

        // 2. منشور مرفوض (2 ساعة: يفترض أن يأتي قبل المنتظر، وفي ظل عدم وجود عاجل يأخذ 11:00 - 1:00 ويكون النشط عند 11:30!)
        $client = Client::create(['name' => 'عميل زمني']);
        $plan = ContentPlan::create([
            'name' => 'خطة ديسمبر',
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'planned_delivery_date' => $this->baseSaturday->copy()->addDays(14)->toDateTimeString(),
            'planned_review_date' => $this->baseSaturday->copy()->addDays(12)->toDateTimeString(),
            'requires_review' => false,
            'status' => 'reviewed',
            'start_date' => $sat,
            'end_date' => $this->baseSaturday->copy()->addDays(14)->toDateString(),
        ]);

        $rejectedPost = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => $this->baseSaturday->copy()->addDays(3)->toDateString(),
            'deadline' => $sat . ' 16:00:00',
            'designer_id' => $this->employee->id,
            'post_type' => 'تصميم',
            'estimated_hours' => 2.0,
            'manager_review_status' => 'مرفوض',
            'delivered_at' => now(),
            'actual_publish_status' => 'لم يتم',
            'finance_status' => 'غير ممول',
        ]);

        // 3. مهمة قيد التنفيذ بالعربية
        $inProgressTask = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة جارية لاحقاً',
            'status' => 'in_progress',
            'priority' => 'medium',
            'due_date' => $sat,
            'estimated_hours' => 1.5,
        ]);

        $res = $this->actingAs($this->employee, 'sanctum')
            ->getJson("/api/workload/today-board?date={$sat}")
            ->assertStatus(200);

        $timeline = $res->json('data.timeline_items');
        $this->assertCount(3, $timeline);

        // الترتيب: المنجز أولاً -> المرفوض -> الجاري
        $this->assertEquals($completedTask->id, $timeline[0]['id']);
        $this->assertEquals('09:00', $timeline[0]['start_time']);
        $this->assertEquals('11:00', $timeline[0]['end_time']);
        $this->assertFalse($timeline[0]['is_current_slot']);

        $this->assertEquals($rejectedPost->id, $timeline[1]['id']);
        $this->assertEquals('rejected', $timeline[1]['status']);
        $this->assertEquals('11:00', $timeline[1]['start_time']);
        $this->assertEquals('13:00', $timeline[1]['end_time']);
        $this->assertTrue($timeline[1]['is_current_slot'], 'عند الساعة 11:30 يجب تمييز المهمة الواقعة بين 11:00 و 13:00 كجارية الآن.');

        $this->assertEquals($inProgressTask->id, $timeline[2]['id']);
        $this->assertEquals('13:00', $timeline[2]['start_time']);

        $this->assertEquals(1, $res->json('data.stats.completed_tasks_count'));
        $this->assertEquals(1, $res->json('data.stats.rejected_tasks_count'));
        $this->assertEquals(1, $res->json('data.stats.in_progress_tasks_count'));
        $this->assertEquals(5.5, (float) $res->json('data.stats.total_hours_today'));
        $this->assertEquals(2.5, (float) $res->json('data.stats.free_capacity_hours'));
    }

    public function test_overdue_carryover_shows_unscheduled_past_due_items_on_today_only(): void
    {
        $sat = $this->baseSaturday->toDateString();
        $yesterday = $this->baseSaturday->copy()->subDay()->toDateString();
        $sun = $this->baseSaturday->copy()->addDay()->toDateString();

        $overdueQuick = QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة سريعة متأخرة من أمس',
            'deadline' => $yesterday . ' 14:00:00',
            'estimated_hours' => 3.0,
            'status' => 'pending',
            'is_urgent' => true,
        ]);

        // عند عرض اليوم تظهر المهمة المتأخرة بـ 3 ساعات
        $todayRes = $this->actingAs($this->employee, 'sanctum')
            ->getJson("/api/workload/today-board?date={$sat}")
            ->assertStatus(200);

        $this->assertEquals(1, $todayRes->json('data.overdue_carryover.count'));
        $this->assertEquals(3.0, (float) $todayRes->json('data.overdue_carryover.total_hours'));
        $this->assertEquals($overdueQuick->id, $todayRes->json('data.overdue_carryover.items.0.id'));
        $this->assertEquals($yesterday, $todayRes->json('data.overdue_carryover.items.0.origin_date'));

        // عند عرض الغد لا يظهر شريط المتأخرات الخاص باليوم
        $tomorrowRes = $this->actingAs($this->employee, 'sanctum')
            ->getJson("/api/workload/today-board?date={$sun}")
            ->assertStatus(200);

        $this->assertEquals(0, $tomorrowRes->json('data.overdue_carryover.count'));

        // تشفيت ساعتين من المهمة المتأخرة إلى اليوم يقلّص المتبقي المتأخر إلى 1 ساعة ويدخل ساعتين لليوم
        app(WorkloadCascadingService::class)->shiftTaskHours(
            $this->employee->id,
            'quick_task',
            $overdueQuick->id,
            2.0,
            $yesterday,
            $sat,
            'جدولة جزء من المتأخر لليوم',
            'manual'
        );

        $afterPartialRes = $this->actingAs($this->employee, 'sanctum')
            ->getJson("/api/workload/today-board?date={$sat}")
            ->assertStatus(200);

        $this->assertEquals(1, $afterPartialRes->json('data.overdue_carryover.count'));
        $this->assertEquals(1.0, (float) $afterPartialRes->json('data.overdue_carryover.total_hours'));
        $this->assertEquals(2.0, (float) $afterPartialRes->json('data.stats.total_hours_today'));
    }
}
