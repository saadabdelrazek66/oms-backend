<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ContentPlan;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContentPlanPermissionsIsolationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
    }

    private function grantPermissions(User $user, array $codes): void
    {
        $ids = Permission::whereIn('code', $codes)->pluck('id')->all();
        $user->forceFill(['has_custom_permissions' => true])->save();
        $user->permissions()->sync($ids);
    }

    public function test_designer_without_plans_view_can_open_assigned_plan_board_and_deliver_posts_with_scoped_data(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $responsible = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Account Manager',
        ]);
        $designer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
        ]);
        $this->grantPermissions($designer, ['posts.view', 'posts.edit_media']);

        $client = Client::create([
            'name' => 'عميل معزول ' . uniqid(),
            'phones' => ['01000000000'],
        ]);
        ClientContact::create([
            'client_id' => $client->id,
            'contact_name' => 'مسؤول التسويق',
            'contact_method' => 'phone',
            'contact_details' => '01000000000',
        ]);

        $assignedPlan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'Social Campaign',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-11-30 23:00:00',
            'status' => 'reviewed',
            'requires_review' => true,
            'notes' => 'ملاحظات إدارية سرية',
            'final_link' => 'https://drive.google.com/file/d/secretPlan/view',
        ]);
        $assignedPlan->users()->attach([
            $responsible->id => ['task_role' => 'responsible'],
            $designer->id => ['task_role' => 'executor'],
        ]);

        $assignedPost = PlanPost::create([
            'content_plan_id' => $assignedPlan->id,
            'designer_id' => $designer->id,
            'target_date' => '2026-12-20',
            'post_type' => 'Static Posts',
        ]);

        $unrelatedPlan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'Video Plan',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-11-30 23:00:00',
            'status' => 'reviewed',
            'requires_review' => true,
        ]);

        Sanctum::actingAs($designer);

        // 1. Content Plans Management index remains blocked without plans.view
        $this->getJson('/api/content-plans')->assertForbidden();

        // 2. Plan show succeeds for assigned board, while hiding managerial/client-private fields
        $showRes = $this->getJson("/api/content-plans/{$assignedPlan->id}")
            ->assertOk()
            ->json('data');

        $this->assertSame($assignedPlan->id, $showRes['id']);
        $this->assertSame($assignedPlan->name, $showRes['name']);
        $this->assertArrayNotHasKey('notes', $showRes);
        $this->assertArrayNotHasKey('final_link', $showRes);
        $this->assertArrayNotHasKey('planned_delivery_date', $showRes);
        $this->assertArrayNotHasKey('phones', $showRes['client'] ?? []);
        $this->assertArrayNotHasKey('contacts', $showRes['client'] ?? []);

        // 3. Unrelated plan show remains forbidden
        $this->getJson("/api/content-plans/{$unrelatedPlan->id}")->assertForbidden();

        // 4. Designer sees & delivers assigned post
        $this->getJson("/api/content-plans/{$assignedPlan->id}/posts")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->getJson("/api/plan-posts/{$assignedPost->id}")->assertOk();

        $this->putJson("/api/plan-posts/{$assignedPost->id}", [
            'delivery_links' => 'https://drive.google.com/file/d/designerFile1/view',
            'delivered_at' => '2026-12-14 10:30:00',
        ])->assertOk();

        $this->assertNotNull($assignedPost->fresh()->delivered_at);
    }

    public function test_designer_without_plans_or_posts_sidebar_permissions_can_still_open_assigned_post_from_my_tasks(): void
    {
        $designer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
        ]);
        // Custom permissions with NEITHER plans.view NOR posts.view
        $this->grantPermissions($designer, []);

        $client = Client::create(['name' => 'عميل مهامي ' . uniqid()]);
        $plan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'Monthly Social',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-11-30 23:00:00',
            'status' => 'reviewed',
            'requires_review' => true,
        ]);

        // Designer is only assigned at the PlanPost level (not in content_plan_user)
        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'designer_id' => $designer->id,
            'target_date' => '2026-12-22',
            'post_type' => 'Static Posts',
        ]);

        Sanctum::actingAs($designer);

        $this->getJson("/api/content-plans/{$plan->id}")->assertOk();
        $this->getJson("/api/content-plans/{$plan->id}/posts")
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->getJson("/api/plan-posts/{$post->id}")->assertOk();
    }

    public function test_only_manager_or_responsible_can_submit_plan_for_review_or_final_delivery_never_executor(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $responsible = User::factory()->create(['role' => Role::EMPLOYEE]);
        $executor = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
        ]);
        $client = Client::create(['name' => 'عميل حوكمة الخطط ' . uniqid()]);

        $plan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'Social Campaign',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-11-30 23:00:00',
            'status' => 'pending',
            'requires_review' => true,
        ]);
        $plan->users()->attach([
            $responsible->id => ['task_role' => 'responsible'],
            $executor->id => ['task_role' => 'executor'],
        ]);

        // Executor cannot submit plan for review or final delivery
        Sanctum::actingAs($executor);
        $this->postJson("/api/content-plans/{$plan->id}/submit-review", [
            'link' => 'https://drive.google.com/file/d/execTry1/view',
        ])->assertForbidden();

        $this->postJson("/api/content-plans/{$plan->id}/final-delivery", [
            'link' => 'https://drive.google.com/file/d/execTry2/view',
        ])->assertForbidden();

        // Responsible CAN submit plan for review
        Sanctum::actingAs($responsible);
        $this->postJson("/api/content-plans/{$plan->id}/submit-review", [
            'link' => 'https://drive.google.com/file/d/respSubmit1/view',
        ])->assertOk();

        // Manager approves, marks client approved, and responsible submits final delivery
        Sanctum::actingAs($manager);
        $this->postJson("/api/content-plans/{$plan->id}/approve")->assertOk();
        $this->postJson("/api/content-plans/{$plan->id}/client-approval")->assertOk();

        Sanctum::actingAs($responsible);
        $this->postJson("/api/content-plans/{$plan->id}/final-delivery", [
            'link' => 'https://drive.google.com/file/d/respFinal1/view',
        ])->assertOk();
    }
}
