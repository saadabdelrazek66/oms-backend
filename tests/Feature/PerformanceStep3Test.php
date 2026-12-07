<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Permission;
use App\Models\PlanItemCategory;
use App\Models\PlanItemEstimate;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Services\AttendancePolicyService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PerformanceStep3Test extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        }

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'job_title' => 'Operations Manager',
            'work_type' => WorkType::ONSITE,
        ]);

        $this->employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Designer',
            'work_type' => WorkType::REMOTE,
        ]);
    }

    public function test_phase3_composite_indexes_exist_on_hot_tables(): void
    {
        $expected = [
            'plan_posts' => ['pp_arch_designer_deadline_idx', 'pp_arch_mgr_review_idx', 'pp_arch_plan_target_idx'],
            'tasks' => ['tasks_assigned_status_idx', 'tasks_status_due_date_idx', 'tasks_project_status_idx'],
            'projects' => ['projects_arch_status_idx'],
            'activity_log' => ['activity_log_created_at_idx', 'activity_log_name_event_created_idx'],
            'attendance_fraud_flags' => ['att_flags_record_resolved_idx'],
            'attendance_records' => ['att_rec_work_date_late_idx'],
        ];

        foreach ($expected as $table => $indexNames) {
            $existing = collect(Schema::getIndexes($table))->pluck('name')->all();
            foreach ($indexNames as $name) {
                $this->assertContains($name, $existing, "Missing expected index {$name} on {$table}");
            }
        }
    }

    public function test_users_and_clients_options_use_versioned_cache_and_invalidate_on_mutations(): void
    {
        Sanctum::actingAs($this->manager);

        // Warm users cache
        $firstUsers = $this->getJson('/api/users/options')->assertOk();
        $initialCount = count($firstUsers->json('data'));

        // Repeat call hits cache with zero users SQL queries
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/api/users/options')->assertOk();
        $userQueries = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'from `users`') || str_contains($q['query'], 'from "users"'))
            ->count();
        DB::disableQueryLog();
        $this->assertSame(0, $userQueries);

        // Creating a user bumps cache version immediately
        User::factory()->create(['role' => Role::EMPLOYEE, 'name' => 'Cached Bump User']);
        $afterCreateUsers = $this->getJson('/api/users/options')->assertOk();
        $this->assertSame($initialCount + 1, count($afterCreateUsers->json('data')));

        // Security check: unauthorized employee with ?with_salary=1 must NOT see salary
        Sanctum::actingAs($this->employee);
        $empRes = $this->getJson('/api/users/options?with_salary=1')->assertOk();
        $this->assertArrayNotHasKey('salary', $empRes->json('data.0'));

        // Warm clients cache & test invalidation
        Sanctum::actingAs($this->manager);
        $firstClients = $this->getJson('/api/clients/options')->assertOk();
        $clientCount = count($firstClients->json('data'));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/api/clients/options')->assertOk();
        $clientQueries = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'from `clients`') || str_contains($q['query'], 'from "clients"'))
            ->count();
        DB::disableQueryLog();
        $this->assertSame(0, $clientQueries);

        Client::create(['name' => 'Step 3 Cached Client']);
        $afterClient = $this->getJson('/api/clients/options')->assertOk();
        $this->assertSame($clientCount + 1, count($afterClient->json('data')));
    }

    public function test_plan_categories_and_content_plans_options_cache_and_invalidate_cleanly(): void
    {
        Sanctum::actingAs($this->manager);

        $firstCats = $this->getJson('/api/plan-categories/options')->assertOk();
        $catCount = count($firstCats->json('data'));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/api/plan-categories/options')->assertOk();
        $catQueries = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'plan_item_categories'))
            ->count();
        DB::disableQueryLog();
        $this->assertSame(0, $catQueries);

        $cat = PlanItemCategory::create(['name' => 'Step 3 Cat', 'sort_order' => 99]);
        PlanItemEstimate::create(['category_id' => $cat->id, 'name' => 'Reel', 'estimated_hours' => 2.5, 'unit' => 'video']);

        $afterCats = $this->getJson('/api/plan-categories/options')->assertOk();
        $this->assertSame($catCount + 1, count($afterCats->json('data')));

        // Content plans options cache
        $client = Client::create(['name' => 'Plan Option Cache Client']);
        $firstPlans = $this->getJson('/api/content-plans/options')->assertOk();
        $planCount = count($firstPlans->json('data'));

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/api/content-plans/options')->assertOk();
        $planQueries = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'content_plans'))
            ->count();
        DB::disableQueryLog();
        $this->assertSame(0, $planQueries);

        ContentPlan::create([
            'name' => 'Cached Plan',
            'client_id' => $client->id,
            'plan_type' => 'monthly',
            'status' => 'pending',
            'requires_review' => true,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-12-25',
        ]);

        $afterPlans = $this->getJson('/api/content-plans/options')->assertOk();
        $this->assertSame($planCount + 1, count($afterPlans->json('data')));
    }

    public function test_attendance_policy_is_cached_and_invalidated_on_update(): void
    {
        AttendancePolicy::current();

        DB::enableQueryLog();
        DB::flushQueryLog();
        $cachedPolicy = AttendancePolicy::current();
        $policyQueries = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'attendance_policies'))
            ->count();
        DB::disableQueryLog();
        $this->assertSame(0, $policyQueries);

        /** @var AttendancePolicyService $service */
        $service = app(AttendancePolicyService::class);
        $newGrace = ($cachedPolicy->grace_minutes ?? 15) + 5;
        $service->update(['grace_minutes' => $newGrace], $this->manager);

        $fresh = AttendancePolicy::current();
        $this->assertSame($newGrace, $fresh->grace_minutes);
    }

    public function test_manager_dashboard_and_leaderboard_serve_from_cache_and_invalidate_when_task_created(): void
    {
        Sanctum::actingAs($this->manager);

        $firstDash = $this->getJson('/api/dashboard/manager?range=all')->assertOk();
        $initialTasks = (int) $firstDash->json('data.global_stats.tasks.total');

        $this->getJson('/api/dashboard/manager/leaderboard?range=all&page=1')->assertOk();

        // Both dashboard index & leaderboard page 2 should execute 0 task/plan_post queries on cache hit
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->getJson('/api/dashboard/manager?range=all')->assertOk();
        $this->getJson('/api/dashboard/manager/leaderboard?range=all&page=2')->assertOk();
        $hitQueries = collect(DB::getQueryLog())
            ->filter(fn ($q) => str_contains($q['query'], 'tasks') || str_contains($q['query'], 'plan_posts'))
            ->count();
        DB::disableQueryLog();
        $this->assertSame(0, $hitQueries);

        // Creating a task bumps dashboard cache automatically
        $project = Project::create([
            'name' => 'Cache Bump Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);
        Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employee->id,
            'title' => 'Cached New Task',
            'status' => 'todo',
            'priority' => 'medium',
            'estimated_hours' => 2,
        ]);

        $afterTaskDash = $this->getJson('/api/dashboard/manager?range=all')->assertOk();
        $this->assertSame($initialTasks + 1, (int) $afterTaskDash->json('data.global_stats.tasks.total'));
    }
}
