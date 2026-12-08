<?php

namespace Tests\Feature\Performance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Modules\Performance\Database\Seeders\PerformancePermissionSeeder;
use App\Modules\Performance\Database\Seeders\PerformanceRuleSeeder;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Enums\PointSourceType;
use App\Modules\Performance\Models\PerformancePointEntry;
use App\Modules\Performance\Models\PerformancePointRule;
use App\Modules\QuickTasks\Models\QuickTask;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PerformanceStep1SetupTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        $this->seed(PerformancePermissionSeeder::class);
        $this->seed(PerformanceRuleSeeder::class);
    }

    public function test_performance_schema_columns_permissions_and_default_rules_are_installed(): void
    {
        $this->assertTrue(Schema::hasTable('performance_point_rules'));
        $this->assertTrue(Schema::hasTable('performance_point_entries'));
        $this->assertTrue(Schema::hasColumn('tasks', 'completed_at'));
        $this->assertTrue(Schema::hasColumn('quick_tasks', 'completed_at'));

        $this->assertDatabaseHas('permissions', ['code' => 'performance.view_own']);
        $this->assertDatabaseHas('permissions', ['code' => 'performance.view_team']);
        $this->assertDatabaseHas('permissions', ['code' => 'performance.manage']);

        $this->assertSame(11, PerformancePointRule::active()->count());
        $this->assertSame(15, PerformancePointRule::where('code', 'delivery_early')->value('points'));
        $this->assertSame(10, PerformancePointRule::where('code', 'delivery_on_time')->value('points'));
        $this->assertSame(-20, PerformancePointRule::where('code', 'delivery_late_severe')->value('points'));
    }

    public function test_point_entries_enforce_idempotency_and_tasks_support_completed_at_casts(): void
    {
        $user = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'work_type' => WorkType::REMOTE,
        ]);

        $this->assertTrue($user->hasPermission('performance.view_own'));

        $project = Project::create([
            'name' => 'Perf Step1 Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);

        $completedAt = Carbon::parse('2026-12-08 12:30:00');
        $task = Task::create([
            'project_id' => $project->id,
            'created_by' => $user->id,
            'assigned_to' => $user->id,
            'title' => 'Perf Task',
            'status' => 'completed',
            'priority' => 'medium',
            'due_date' => '2026-12-08 18:00:00',
            'completed_at' => $completedAt,
        ]);

        $quickTask = QuickTask::create([
            'created_by' => $user->id,
            'assigned_to' => $user->id,
            'title' => 'Perf QuickTask',
            'status' => 'completed',
            'deadline' => '2026-12-08 18:00:00',
            'completed_at' => $completedAt,
        ]);

        $this->assertInstanceOf(Carbon::class, $task->completed_at);
        $this->assertInstanceOf(Carbon::class, $quickTask->completed_at);

        $rule = PerformancePointRule::where('code', 'delivery_on_time')->firstOrFail();

        $entry = PerformancePointEntry::where('idempotency_key', "task:{$task->id}:completion")->firstOrFail();

        $this->assertGreaterThan(0, (int) $user->performancePointEntries()->applied()->sum('points'));
        $this->assertSame(PointEntryStatus::APPLIED, $entry->status);

        $this->expectException(QueryException::class);
        PerformancePointEntry::create([
            'user_id' => $user->id,
            'rule_id' => $rule->id,
            'rule_code' => $rule->code,
            'idempotency_key' => "task:{$task->id}:completion",
            'source_type' => PointSourceType::TASK,
            'source_id' => $task->id,
            'stage' => 'completion',
            'points' => 10,
            'status' => PointEntryStatus::APPLIED,
            'work_date' => '2026-12-08',
            'reason_ar' => 'تكرار غير مسموح',
        ]);
    }
}
