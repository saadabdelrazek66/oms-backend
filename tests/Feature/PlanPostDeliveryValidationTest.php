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

class PlanPostDeliveryValidationTest extends TestCase
{
    use DatabaseTransactions;

    private function createAssignedPost(User $designer, ?string $initialLinks = null): PlanPost
    {
        $client = Client::create(['name' => 'عميل اختبار التسليم ' . uniqid()]);
        $plan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'Social Media',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-11-30 23:00:00',
            'status' => 'reviewed',
            'requires_review' => true,
        ]);

        return PlanPost::create([
            'content_plan_id' => $plan->id,
            'designer_id' => $designer->id,
            'target_date' => '2026-12-20',
            'post_type' => 'Static Posts',
            'delivery_links' => $initialLinks,
        ]);
    }

    public function test_executor_cannot_set_delivered_at_when_delivery_links_are_empty(): void
    {
        $designer = User::factory()->create(['role' => Role::EMPLOYEE]);
        $post = $this->createAssignedPost($designer, null);

        Sanctum::actingAs($designer);

        $this->putJson("/api/plan-posts/{$post->id}", [
            'delivered_at' => '2026-12-14 10:00:00',
        ])->assertStatus(422);

        $this->assertNull($post->fresh()->delivered_at);

        // Whitespace / non-URL text must also be rejected
        $this->putJson("/api/plan-posts/{$post->id}", [
            'delivery_links' => 'تم الرفع على الدرايف',
            'delivered_at' => '2026-12-14 10:00:00',
        ])->assertStatus(422);

        $this->assertNull($post->fresh()->delivered_at);
    }

    public function test_executor_can_submit_delivery_links_and_delivered_at_atomically_in_one_request(): void
    {
        $designer = User::factory()->create(['role' => Role::EMPLOYEE]);
        $post = $this->createAssignedPost($designer, null);
        $validLink = 'https://drive.google.com/file/d/abc123XYZ/view';

        Sanctum::actingAs($designer);

        $this->putJson("/api/plan-posts/{$post->id}", [
            'delivery_links' => $validLink,
            'delivered_at' => '2026-12-14 10:05:00',
        ])->assertOk();

        $fresh = $post->fresh();
        $this->assertSame($validLink, $fresh->delivery_links);
        $this->assertNotNull($fresh->delivered_at);
    }

    public function test_resubmit_requires_valid_delivery_link_and_saves_updated_link_atomically(): void
    {
        $designer = User::factory()->create(['role' => Role::EMPLOYEE]);
        $post = $this->createAssignedPost($designer, null);
        $post->forceFill([
            'review_status' => 'مرفوض',
        ])->save();

        Sanctum::actingAs($designer);

        $this->postJson("/api/plan-posts/{$post->id}/resubmit", [])
            ->assertStatus(422);

        $newLink = 'https://drive.google.com/file/d/fixed999XYZ/view';
        $this->postJson("/api/plan-posts/{$post->id}/resubmit", [
            'delivery_links' => $newLink,
        ])->assertOk();

        $fresh = $post->fresh();
        $this->assertSame($newLink, $fresh->delivery_links);
        $this->assertNotNull($fresh->delivered_at);
        $this->assertSame('قيد الانتظار', $fresh->review_status);
    }
}
