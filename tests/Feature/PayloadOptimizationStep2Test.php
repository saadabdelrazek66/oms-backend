<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Department;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PayloadOptimizationStep2Test extends TestCase
{
    use DatabaseTransactions;

    public function test_users_options_returns_lightweight_fields_and_respects_context_flags(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER, 'salary' => 15000]);
        $dept = Department::create(['name' => 'Design Dept Step2']);
        $employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'salary' => 8500,
            'commission_rate' => 12.5,
        ]);
        $employee->departments()->sync([$dept->id => ['is_primary' => true]]);

        Sanctum::actingAs($manager);

        $basicRes = $this->getJson('/api/users/options');
        $basicRes->assertOk();
        $first = collect($basicRes->json('data'))->firstWhere('id', $employee->id);
        $this->assertNotNull($first);
        $this->assertSame(['id', 'name', 'role', 'job_title', 'phone'], array_keys($first));

        $deptRes = $this->getJson('/api/users/options?with_departments=1');
        $deptRes->assertOk();
        $withDept = collect($deptRes->json('data'))->firstWhere('id', $employee->id);
        $this->assertArrayHasKey('departments', $withDept);
        $this->assertSame('Design Dept Step2', $withDept['departments'][0]['name']);

        $salaryRes = $this->getJson('/api/users/options?with_salary=1');
        $salaryRes->assertOk();
        $withSal = collect($salaryRes->json('data'))->firstWhere('id', $employee->id);
        $this->assertArrayHasKey('salary', $withSal);
        $this->assertArrayHasKey('email', $withSal);

        $commRes = $this->getJson('/api/users/options?with_commission=1');
        $commRes->assertOk();
        $withComm = collect($commRes->json('data'))->firstWhere('id', $employee->id);
        $this->assertArrayHasKey('commission_rate', $withComm);
    }

    public function test_clients_options_excludes_sensitive_or_heavy_relations(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $client = Client::create([
            'name' => 'Client Step2 Option',
            'bank_name' => 'CIB',
            'phones' => ['01000000000'],
            'group_links' => [['url' => 'https://chat.whatsapp.com/test', 'title' => 'Group']],
        ]);

        Sanctum::actingAs($manager);

        $basic = $this->getJson('/api/clients/options');
        $basic->assertOk();
        $row = collect($basic->json('data'))->firstWhere('id', $client->id);
        $this->assertSame(['id', 'name'], array_keys($row));

        $withGroups = $this->getJson('/api/clients/options?with_group_links=1');
        $withGroups->assertOk();
        $groupRow = collect($withGroups->json('data'))->firstWhere('id', $client->id);
        $this->assertArrayHasKey('group_links', $groupRow);
        $this->assertArrayNotHasKey('bank_name', $groupRow);
        $this->assertArrayNotHasKey('contacts', $groupRow);
    }

    public function test_content_plans_options_scopes_employee_access_and_returns_minimal_columns(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $employee = User::factory()->create(['role' => Role::EMPLOYEE]);
        $client = Client::create(['name' => 'Plan Option Client']);

        $assignedPlan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'planned_delivery_date' => '2026-10-28',
        ]);
        $assignedPlan->users()->sync([$employee->id => ['task_role' => 'executor']]);

        $otherPlan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'أسبوعي',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-07',
            'planned_delivery_date' => '2026-11-28',
        ]);

        Sanctum::actingAs($employee);
        $empRes = $this->getJson('/api/content-plans/options');
        $empRes->assertOk();
        $ids = collect($empRes->json('data'))->pluck('id')->all();
        $this->assertContains($assignedPlan->id, $ids);
        $this->assertNotContains($otherPlan->id, $ids);

        $sample = collect($empRes->json('data'))->firstWhere('id', $assignedPlan->id);
        $this->assertArrayHasKey('client', $sample);
        $this->assertArrayNotHasKey('review_histories', $sample);
        $this->assertArrayNotHasKey('users', $sample);
    }
}
