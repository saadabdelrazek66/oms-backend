<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Permission;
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

class TodayBoardStep2Test extends TestCase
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

        $this->baseSaturday = Carbon::today()->next(Carbon::SATURDAY)->startOfDay();
        Carbon::setTestNow($this->baseSaturday->copy()->setTime(10, 0));

        $workingDays = ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'];

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'name' => 'Manager Step2',
            'email' => 'manager-tb-s2@octomedia.com',
            'daily_work_hours' => 8.0,
            'working_days' => $workingDays,
        ]);

        $this->employeeA = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'name' => 'Ahmed Step2',
            'email' => 'emp-a-tb-s2@octomedia.com',
            'daily_work_hours' => 8.0,
            'working_days' => $workingDays,
        ]);

        $this->employeeB = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'name' => 'Sara Step2',
            'email' => 'emp-b-tb-s2@octomedia.com',
            'daily_work_hours' => 6.0,
            'working_days' => $workingDays,
        ]);

        $empPerms = Permission::whereIn('code', ['workload.view', 'tasks.view', 'quick_tasks.view', 'posts.view'])->pluck('id')->all();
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

    public function test_manager_receives_batch_team_loads_and_self_pill(): void
    {
        $sat = $this->baseSaturday->toDateString();

        // الموظفة ب عليها ضغط عمل (7 ساعات من أصل 6 س)
        QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeB->id,
            'title' => 'مهمة ضغط لسارة',
            'deadline' => $sat . ' 15:00:00',
            'estimated_hours' => 7.0,
            'status' => 'pending',
        ]);

        // الموظف أ لديه 3 ساعات من أصل 8 س
        QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة لأحمد',
            'deadline' => $sat . ' 15:00:00',
            'estimated_hours' => 3.0,
            'status' => 'in_progress',
        ]);

        $res = $this->actingAs($this->manager, 'sanctum')
            ->getJson("/api/workload/today-board?date={$sat}&user_id={$this->employeeA->id}")
            ->assertStatus(200);

        $employeesList = collect($res->json('data.employees_list'));

        $empAEntry = $employeesList->firstWhere('id', $this->employeeA->id);
        $this->assertNotNull($empAEntry);
        $this->assertEquals(3.0, (float) $empAEntry['total_hours_today']);
        $this->assertEquals(5.0, (float) $empAEntry['free_capacity_hours']);
        $this->assertFalse($empAEntry['is_overloaded']);

        $empBEntry = $employeesList->firstWhere('id', $this->employeeB->id);
        $this->assertNotNull($empBEntry);
        $this->assertEquals(7.0, (float) $empBEntry['total_hours_today']);
        $this->assertEquals(6.0, (float) $empBEntry['max_daily_capacity']);
        $this->assertTrue($empBEntry['is_overloaded']);

        // عند عرض المدير جدوله الخاص يظهر أيضاً في القائمة حتى يتمكن من الرجوع لنفسه
        $selfRes = $this->actingAs($this->manager, 'sanctum')
            ->getJson("/api/workload/today-board?date={$sat}")
            ->assertStatus(200);
        $selfList = collect($selfRes->json('data.employees_list'));
        $this->assertNotNull($selfList->firstWhere('id', $this->manager->id));
    }

    public function test_week_strip_shift_target_days_and_restore_all_from_source_date(): void
    {
        $sat = $this->baseSaturday->toDateString();
        $sun = $this->baseSaturday->copy()->addDay()->toDateString();
        $mon = $this->baseSaturday->copy()->addDays(2)->toDateString();

        $project = Project::create([
            'name' => 'مشروع الأسبوع',
            'status' => 'جاري التنفيذ',
            'start_date' => $sat,
            'end_date' => $this->baseSaturday->copy()->addDays(10)->toDateString(),
        ]);

        $task = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employeeA->id,
            'title' => 'مهمة مقسمة على يومين',
            'status' => 'todo',
            'priority' => 'medium',
            'due_date' => $sat,
            'estimated_hours' => 5.0,
        ]);

        $service = app(WorkloadCascadingService::class);
        $service->shiftTaskHours($this->employeeA->id, 'task', $task->id, 2.0, $sat, $sun, 'نقل للأحد', 'manual');
        $service->shiftTaskHours($this->employeeA->id, 'task', $task->id, 1.5, $sat, $mon, 'نقل للاثنين', 'manual');

        $res = $this->actingAs($this->employeeA, 'sanctum')
            ->getJson("/api/workload/today-board?date={$sat}")
            ->assertStatus(200);

        $weekStrip = collect($res->json('data.week_strip'));
        $shiftTargetDays = collect($res->json('data.shift_target_days'));

        $this->assertCount(7, $weekStrip);
        $sunStrip = $weekStrip->firstWhere('date', $sun);
        $monStrip = $weekStrip->firstWhere('date', $mon);
        $this->assertEquals(2.0, (float) $sunStrip['total_hours']);
        $this->assertEquals(1.5, (float) $monStrip['total_hours']);

        // shift_target_days لا تتضمن الجمعة ولا اليوم المختار ($sat) وتعرض السعة المتاحة بدقة
        $this->assertNull($shiftTargetDays->firstWhere('date', $sat));
        $sunTarget = $shiftTargetDays->firstWhere('date', $sun);
        $this->assertNotNull($sunTarget);
        $this->assertEquals(2.0, (float) $sunTarget['total_hours']);
        $this->assertEquals(6.0, (float) $sunTarget['free_capacity_hours']);

        // استرجاع كافة الساعات المشفتة من السبت دفعة واحدة (من الأحد والاثنين معاً)
        $restoreRes = $this->actingAs($this->employeeA, 'sanctum')
            ->postJson('/api/workload/restore-shifted-hours', [
                'task_type' => 'task',
                'task_id' => $task->id,
                'from_date' => $sat,
                'restore_all' => true,
            ])
            ->assertStatus(200)
            ->assertJsonPath('success', true);

        $this->assertEquals(3.5, (float) $restoreRes->json('data.restored_hours'));
        $this->assertCount(2, $restoreRes->json('data.restored_dates'));

        $afterRes = $this->actingAs($this->employeeA, 'sanctum')
            ->getJson("/api/workload/today-board?date={$sat}")
            ->assertStatus(200);
        $this->assertEquals(5.0, (float) $afterRes->json('data.stats.total_hours_today'));
    }
}
