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
use App\Modules\Performance\Models\PerformancePointEntry;
use App\Modules\Performance\Models\PerformancePointRule;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceStep4ApiTest extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $employee;
    private User $teamLead;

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

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'job_title' => 'Operations Manager',
            'work_type' => WorkType::ONSITE,
        ]);

        $this->employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'work_type' => WorkType::REMOTE,
        ]);

        $this->teamLead = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Team Leader',
            'work_type' => WorkType::ONSITE,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_role_authorization_boundaries_on_performance_endpoints(): void
    {
        // Standard employee: can view own + meta + rules, blocked from team & manage
        Sanctum::actingAs($this->employee);
        $this->getJson('/api/performance/meta')->assertOk();
        $this->getJson('/api/performance/me')->assertOk();
        $this->getJson('/api/performance/rules')->assertOk();

        $this->getJson('/api/performance/team')->assertForbidden();
        $this->getJson('/api/performance/entries')->assertForbidden();
        $this->postJson('/api/performance/entries/manual', [
            'user_id' => $this->employee->id,
            'points' => 10,
            'reason_ar' => 'تجربة',
        ])->assertForbidden();

        // Team leader: can view team & entries, blocked from manual/waive/rules update
        Sanctum::actingAs($this->teamLead);
        $this->getJson('/api/performance/team')->assertOk();
        $this->getJson('/api/performance/entries')->assertOk();
        $this->postJson('/api/performance/entries/manual', [
            'user_id' => $this->employee->id,
            'points' => 10,
            'reason_ar' => 'غير مصرح',
        ])->assertForbidden();
    }

    public function test_employee_and_manager_workflow_leaderboard_manual_adjustment_waive_and_rule_update(): void
    {
        $project = Project::create([
            'name' => 'Step 4 API Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);

        // Task 1: on time (+10)
        Carbon::setTestNow(Carbon::parse('2026-12-08 16:00:00'));
        $t1 = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة في الموعد',
            'status' => 'todo',
            'due_date' => Carbon::parse('2026-12-08 16:15:00'),
        ]);
        $t1->update(['status' => 'completed']);

        // Task 2: moderate late (6 working hours: 16:00 Tue -> 14:00 Wed) => -12
        Carbon::setTestNow(Carbon::parse('2026-12-09 14:00:00'));
        $t2 = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'مهمة متأخرة',
            'status' => 'todo',
            'due_date' => Carbon::parse('2026-12-08 16:00:00'),
        ]);
        $t2->update(['status' => 'completed']);

        $lateEntry = PerformancePointEntry::where('source_type', 'task')
            ->where('source_id', $t2->id)
            ->firstOrFail();

        // Employee inspects self summary (net = -2)
        Sanctum::actingAs($this->employee);
        $meRes = $this->getJson('/api/performance/me?month=2026-12')->assertOk();
        $this->assertSame(-2, $meRes->json('data.summary.net_points'));
        $this->assertSame(10, $meRes->json('data.summary.earned_points'));
        $this->assertSame(12, $meRes->json('data.summary.deducted_points'));
        $this->assertSame(50, $meRes->json('data.summary.on_time_rate'));

        // Manager adds manual bonus (+25)
        Sanctum::actingAs($this->manager);
        $this->postJson('/api/performance/entries/manual', [
            'user_id' => $this->employee->id,
            'points' => 0,
            'reason_ar' => 'قيمة صفرية',
        ])->assertStatus(422);

        $this->postJson('/api/performance/entries/manual', [
            'user_id' => $this->employee->id,
            'points' => 25,
            'reason_ar' => 'إبداع في حملة ديسمبر',
            'work_date' => '2026-12-08',
        ])->assertStatus(201);

        // Manager waives the -12 late penalty
        $this->postJson("/api/performance/entries/{$lateEntry->id}/waive", [
            'waived_reason' => 'توجيه عاجل من العميل أدى لتأجيل المهمة',
        ])->assertOk()
            ->assertJsonPath('data.status', PointEntryStatus::WAIVED->value);

        // Cannot waive twice
        $this->postJson("/api/performance/entries/{$lateEntry->id}/waive", [
            'waived_reason' => 'محاولة ثانية',
        ])->assertStatus(422);

        // Leaderboard reflects updated score (+10 on-time + 25 manual = +35, waived = 12) in constant queries
        DB::enableQueryLog();
        DB::flushQueryLog();
        $teamRes = $this->getJson('/api/performance/team?month=2026-12')->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(8, $queryCount);
        $row = collect($teamRes->json('data.leaderboard'))->firstWhere('user.id', $this->employee->id);
        $this->assertNotNull($row);
        $this->assertSame(35, $row['net_points']);
        $this->assertSame(12, $row['waived_points']);

        // Manager updates a rule weight
        $rule = PerformancePointRule::where('code', 'delivery_early')->firstOrFail();
        $this->putJson("/api/performance/rules/{$rule->id}", [
            'points' => 18,
            'grace_minutes' => 45,
        ])->assertOk()
            ->assertJsonPath('data.points', 18)
            ->assertJsonPath('data.grace_minutes', 45);
    }

    public function test_managers_are_excluded_from_performance_dropdowns_auto_scoring_and_manual_entries(): void
    {
        Sanctum::actingAs($this->manager);

        $optionsRes = $this->getJson('/api/users/options?exclude_managers=1')->assertOk();
        $ids = collect($optionsRes->json('data'))->pluck('id')->all();
        $this->assertNotContains($this->manager->id, $ids);
        $this->assertContains($this->employee->id, $ids);

        // Manager cannot be manually adjusted
        $this->postJson('/api/performance/entries/manual', [
            'user_id' => $this->manager->id,
            'points' => 10,
            'reason_ar' => 'تجربة مدير',
        ])->assertStatus(422);

        // Assigning & completing a task on a manager must NOT score employee points
        $project = Project::create([
            'name' => 'Manager Exclusion Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);

        $mgrTask = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->manager->id,
            'title' => 'مهمة إدارية للمدير',
            'status' => 'todo',
            'due_date' => Carbon::parse('2026-12-08 17:00:00'),
        ]);
        $mgrTask->update(['status' => 'completed']);

        $this->assertSame(
            0,
            PerformancePointEntry::where('user_id', $this->manager->id)->count()
        );
    }
}
