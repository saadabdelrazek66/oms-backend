<?php

namespace Tests\Feature\Performance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\Performance\Database\Seeders\PerformancePermissionSeeder;
use App\Modules\Performance\Database\Seeders\PerformanceRuleSeeder;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Enums\PointSourceType;
use App\Modules\Performance\Models\PerformanceMonthlySnapshot;
use App\Modules\Performance\Models\PerformancePointEntry;
use App\Modules\Performance\Services\PerformanceSweepService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceStep6AutomationTest extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $employee;
    private PerformanceSweepService $sweepService;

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

        $this->sweepService = app(PerformanceSweepService::class);

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'job_title' => 'Operations Manager',
            'work_type' => WorkType::ONSITE,
        ]);

        $this->employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_overdue_sweep_protects_shifted_items_and_prevents_double_penalty_upon_completion(): void
    {
        $project = Project::create([
            'name' => 'Step 6 Sweep Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);

        // Task A: due 4 working days ago (> 24 working hours!), NOT shifted -> should receive overdue_unclosed_penalty (-15)
        Carbon::setTestNow(Carbon::parse('2026-12-10 14:00:00'));

        $openLate = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة متروكة مفتوحة',
            'status' => 'in_progress',
            'due_date' => Carbon::parse('2026-12-06 10:00:00'),
        ]);

        // Task B: due 4 working days ago, BUT shifted via TaskWorkloadAllocation to 2026-12-12 -> MUST BE PROTECTED!
        $shiftedTask = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة مرحلة بالتشفيت',
            'status' => 'in_progress',
            'is_displaced' => true,
            'due_date' => Carbon::parse('2026-12-06 10:00:00'),
        ]);

        TaskWorkloadAllocation::create([
            'user_id' => $this->employee->id,
            'allocatable_type' => 'task',
            'allocatable_id' => $shiftedTask->id,
            'work_date' => '2026-12-12',
            'allocated_hours' => 3,
            'is_shifted' => true,
            'shift_source' => 'auto',
            'shifted_from_date' => '2026-12-06',
            'shift_reason' => 'تم الترحيل للسبت',
        ]);

        $sweep = $this->sweepService->sweepOverdueItems(200, Carbon::now());
        $this->assertGreaterThanOrEqual(1, $sweep['recorded']);

        $this->assertDatabaseHas('performance_point_entries', [
            'source_type' => PointSourceType::TASK->value,
            'source_id' => $openLate->id,
            'stage' => 'overdue_open',
            'rule_code' => 'overdue_unclosed_penalty',
            'points' => -15,
            'status' => PointEntryStatus::APPLIED->value,
        ]);

        $this->assertDatabaseMissing('performance_point_entries', [
            'source_type' => PointSourceType::TASK->value,
            'source_id' => $shiftedTask->id,
            'stage' => 'overdue_open',
        ]);

        // Employee now completes openLate task -> overdue_open (-15) reverses automatically, replaced ONLY by delivery_late_severe (-20)!
        $openLate->update(['status' => 'completed']);

        $overdueEntry = PerformancePointEntry::where('source_type', PointSourceType::TASK->value)
            ->where('source_id', $openLate->id)
            ->where('stage', 'overdue_open')
            ->firstOrFail();
        $this->assertSame(PointEntryStatus::REVERSED, $overdueEntry->status);

        $netForOpenLate = (int) PerformancePointEntry::where('source_type', PointSourceType::TASK->value)
            ->where('source_id', $openLate->id)
            ->applied()
            ->sum('points');
        $this->assertSame(-20, $netForOpenLate);
    }

    public function test_monthly_snapshot_api_commands_and_lock_protection(): void
    {
        $project = Project::create([
            'name' => 'Step 6 Snapshot Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-08 15:00:00'));

        $task = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة لقطة شهر ديسمبر',
            'status' => 'todo',
            'due_date' => Carbon::parse('2026-12-08 15:30:00'),
        ]);
        $task->update(['status' => 'completed']);

        // Artisan console commands work cleanly
        $this->artisan('performance:sweep-overdue')->assertExitCode(0);
        $this->artisan('performance:snapshot-month --month=2026-12')->assertExitCode(0);

        // Manager locks month snapshot via API
        Sanctum::actingAs($this->manager);
        $genRes = $this->postJson('/api/performance/snapshots/generate', [
            'month' => '2026-12',
            'lock' => true,
        ])->assertOk();
        $this->assertTrue($genRes->json('data.locked'));

        // Locked snapshot ignores automated non-locked re-runs
        $afterLock = $this->sweepService->generateMonthlySnapshots('2026-12', null, false);
        $this->assertSame(0, $afterLock['created_or_updated']);
        $this->assertGreaterThanOrEqual(1, $afterLock['skipped_locked']);

        // Employee can see ONLY own snapshots; blocked from generate & sweep
        Sanctum::actingAs($this->employee);
        $this->postJson('/api/performance/snapshots/generate', ['month' => '2026-12'])->assertForbidden();
        $this->postJson('/api/performance/sweep-overdue')->assertForbidden();

        $snapRes = $this->getJson('/api/performance/snapshots?month=2026-12')->assertOk();
        $rows = $snapRes->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame($this->employee->id, $rows[0]['user_id']);
        $this->assertTrue((bool) $rows[0]['is_locked']);
        $this->assertSame(10, $rows[0]['net_points']);
    }
}
