<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PayloadOptimizationStep3Test extends TestCase
{
    use DatabaseTransactions;

    public function test_board_plans_returns_only_summary_columns_for_board_cards(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $client = Client::create([
            'name' => 'Board Card Client',
            'bank_name' => 'Secret Bank',
            'phones' => ['01012345678'],
        ]);

        $plan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'planned_delivery_date' => '2026-10-29',
            'notes' => 'Internal plan notes omitted from board card',
            'reference_links' => ['https://example.com'],
        ]);

        Sanctum::actingAs($manager);
        $res = $this->getJson('/api/plans/boards');
        $res->assertOk();

        $row = collect($res->json('data'))->firstWhere('id', $plan->id);
        $this->assertNotNull($row);
        $this->assertArrayNotHasKey('notes', $row);
        $this->assertArrayNotHasKey('reference_links', $row);
        $this->assertArrayNotHasKey('bank_name', $row['client']);
        $this->assertArrayNotHasKey('phones', $row['client']);
        $this->assertArrayHasKey('logo_url', $row['client']);
    }

    public function test_user_tasks_excludes_heavy_content_fields_while_preserving_badges_and_hours(): void
    {
        $employee = User::factory()->create(['role' => Role::EMPLOYEE]);
        $client = Client::create(['name' => 'UserTasks Client']);
        $plan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'planned_delivery_date' => '2026-10-29',
            'requires_review' => false,
        ]);

        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => '2026-11-10',
            'designer_id' => $employee->id,
            'post_type' => 'Video',
            'detailed_idea' => 'Very long internal creative brief text',
            'caption' => 'Long social caption',
            'hashtags' => '#tag1 #tag2',
            'rejection_history' => [['reason' => 'Old']],
            'manager_rejection_history' => [['reason' => 'Mgr']],
            'notes' => 'Internal note',
            'deadline' => now()->addHours(12),
        ]);

        Sanctum::actingAs($employee);
        $res = $this->getJson('/api/user-tasks');
        $res->assertOk();

        $row = collect($res->json('tasks.data'))->firstWhere('id', $post->id);
        $this->assertNotNull($row);
        $this->assertSame('Video', $row['post_type']);
        $this->assertSame($plan->name, $row['plan_name']);
        $this->assertArrayHasKey('smart_badges', $row);
        $this->assertArrayHasKey('allocated_hours_today', $row);
        $this->assertArrayNotHasKey('detailed_idea', $row);
        $this->assertArrayNotHasKey('caption', $row);
        $this->assertArrayNotHasKey('rejection_history', $row);
        $this->assertArrayNotHasKey('manager_rejection_history', $row);
        $this->assertArrayNotHasKey('notes', $row);
    }

    public function test_content_plans_index_and_broadcasting_auth_cors_preflight_succeed(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $corsRes = $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'authorization,content-type',
        ])->options('/broadcasting/auth');

        $corsRes->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');

        $plansRes = $this->withHeaders([
            'Origin' => 'http://localhost:5173',
        ])->getJson('/api/content-plans?page=1');

        $plansRes->assertOk();
        $plansRes->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
    }
}
