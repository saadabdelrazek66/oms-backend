<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Department;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PayloadOptimizationStep4Test extends TestCase
{
    use DatabaseTransactions;

    public function test_projects_index_computes_progress_without_n_plus_one_queries_and_returns_light_relations(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'salary' => 9500,
        ]);
        $member = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Designer',
            'salary' => 5000,
        ]);
        $dept = Department::create(['name' => 'Design Dept']);

        $projectA = Project::create([
            'name' => 'Step4 Project A',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-11-01',
            'end_date' => '2026-12-31',
        ]);
        $projectA->departments()->attach($dept->id);
        $projectA->users()->attach($member->id);

        Task::create([
            'project_id' => $projectA->id,
            'created_by' => $manager->id,
            'assigned_to' => $member->id,
            'title' => 'Completed Task',
            'status' => 'completed',
        ]);
        Task::create([
            'project_id' => $projectA->id,
            'created_by' => $manager->id,
            'assigned_to' => $member->id,
            'title' => 'Pending Task',
            'status' => 'todo',
        ]);

        $projectB = Project::create([
            'name' => 'Step4 Project B',
            'status' => 'قيد التخطيط',
            'start_date' => '2026-11-01',
            'end_date' => '2026-12-31',
        ]);
        $projectB->users()->attach($member->id);

        Sanctum::actingAs($manager);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $res = $this->getJson('/api/projects');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk();

        $rowA = collect($res->json('data'))->firstWhere('id', $projectA->id);
        $this->assertNotNull($rowA);
        $this->assertSame(50, (int) $rowA['progress']);
        $this->assertArrayNotHasKey('tasks_count', $rowA);
        $this->assertArrayNotHasKey('completed_tasks_count', $rowA);

        $this->assertSame([['id' => $dept->id, 'name' => 'Design Dept']], array_map(
            fn ($d) => ['id' => $d['id'], 'name' => $d['name']],
            $rowA['departments']
        ));

        $memberPayload = $rowA['users'][0];
        $this->assertSame($member->id, $memberPayload['id']);
        $this->assertSame($member->name, $memberPayload['name']);
        $this->assertSame('Designer', $memberPayload['job_title']);
        $this->assertArrayNotHasKey('salary', $memberPayload);
        $this->assertArrayNotHasKey('email', $memberPayload);
        $this->assertArrayNotHasKey('permission_codes', $memberPayload);

        // Ensure no per-project count(*) queries against tasks table were triggered
        $perProjectTaskCountQueries = collect($queries)->filter(
            fn ($q) => str_contains($q['query'], 'from `tasks`') && str_contains($q['query'], '`tasks`.`project_id` = ?')
        );
        $this->assertCount(0, $perProjectTaskCountQueries);
    }

    public function test_project_show_includes_task_rate_fields_for_assignee_form_and_excludes_sensitive_user_fields(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $member = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Motion',
            'work_type' => WorkType::PER_TASK,
            'default_task_rate' => 350,
            'salary' => 6200,
        ]);

        $project = Project::create([
            'name' => 'Step4 Detail Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-11-01',
            'end_date' => '2026-12-31',
        ]);
        $project->users()->attach($member->id);

        Sanctum::actingAs($member);
        $res = $this->getJson("/api/projects/{$project->id}");
        $res->assertOk();

        $userRow = $res->json('data.users.0');
        $this->assertSame('per_task', $userRow['work_type']);
        $this->assertEquals(350, $userRow['default_task_rate']);
        $this->assertArrayNotHasKey('salary', $userRow);
        $this->assertArrayNotHasKey('permission_codes', $userRow);
    }

    public function test_project_tasks_index_and_store_return_light_relations_with_accurate_shift_hours(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER, 'phone' => '201000000001']);
        $member = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'salary' => 4500,
            'phone' => '201000000002',
        ]);

        $project = Project::create([
            'name' => 'Step4 Tasks Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-11-01',
            'end_date' => '2026-12-31',
        ]);
        $project->users()->attach($member->id);

        $task = Task::create([
            'project_id' => $project->id,
            'created_by' => $manager->id,
            'assigned_to' => $member->id,
            'title' => 'Shifted Project Task',
            'status' => 'in_progress',
            'estimated_hours' => 5,
        ]);

        TaskWorkloadAllocation::create([
            'user_id' => $member->id,
            'allocatable_type' => 'task',
            'allocatable_id' => $task->id,
            'work_date' => Carbon::tomorrow()->toDateString(),
            'allocated_hours' => 3.5,
        ]);

        Sanctum::actingAs($member);
        $indexRes = $this->getJson("/api/projects/{$project->id}/tasks");
        $indexRes->assertOk();

        $row = collect($indexRes->json('data'))->firstWhere('id', $task->id);
        $this->assertNotNull($row);
        $this->assertEquals(3.5, $row['shifted_hours_to_future']);
        $this->assertTrue($row['is_partially_shifted']);
        $this->assertSame(['id' => $member->id, 'name' => $member->name], $row['assignee']);
        $this->assertSame(['id' => $manager->id, 'name' => $manager->name], $row['creator']);

        Sanctum::actingAs($manager);
        $storeRes = $this->postJson("/api/projects/{$project->id}/tasks", [
            'title' => 'Created Light Task',
            'assigned_to' => $member->id,
            'status' => 'todo',
            'priority' => 'medium',
        ]);
        $storeRes->assertCreated();

        $created = $storeRes->json('data');
        $this->assertArrayNotHasKey('project', $created);
        $this->assertArrayNotHasKey('phone', $created['assignee']);
        $this->assertArrayNotHasKey('salary', $created['assignee']);
        $this->assertSame(['id' => $member->id, 'name' => $member->name], $created['assignee']);

        $updateRes = $this->putJson("/api/tasks/{$created['id']}", [
            'title' => 'Updated Light Task',
        ]);
        $updateRes->assertOk();

        $updated = $updateRes->json('data');
        $this->assertArrayNotHasKey('project', $updated);
        $this->assertArrayNotHasKey('phone', $updated['assignee']);
        $this->assertArrayNotHasKey('salary', $updated['assignee']);
        $this->assertSame(['id' => $member->id, 'name' => $member->name], $updated['assignee']);
    }
}
