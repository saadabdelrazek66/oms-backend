<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SystemLogsContextTest extends TestCase
{
    use DatabaseTransactions;

    public function test_content_plan_and_plan_post_updates_capture_plan_post_ids_human_changes_and_technical_trace(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER, 'name' => 'مدير الاختبار']);
        $designer = User::factory()->create(['role' => Role::EMPLOYEE, 'name' => 'أحمد المصمم']);
        $client = Client::create(['name' => 'عميل تجربة السجلات']);

        $plan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'خطة سوشيال',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-11-30 23:00:00',
            'status' => 'reviewed',
            'requires_review' => true,
        ]);

        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => '2026-12-10',
            'post_type' => 'Video',
            'objective' => 'زيادة التفاعل',
        ]);

        Sanctum::actingAs($manager);

        // 1. Update post via API endpoint
        $this->putJson("/api/plan-posts/{$post->id}", [
            'post_type' => 'Reel/Shorts',
            'designer_id' => $designer->id,
            'objective' => 'تعزيز الوعي بالعلامة التجارية',
        ])->assertOk();

        $postUpdateLog = Activity::where('log_name', 'PlanPost')
            ->where('subject_id', $post->id)
            ->where('event', 'updated')
            ->latest('id')
            ->first();

        $this->assertNotNull($postUpdateLog);
        $this->assertStringContainsString("تم تعديل المنشور #{$post->id}", $postUpdateLog->description);
        $this->assertStringContainsString($plan->name, $postUpdateLog->description);
        $this->assertStringContainsString("#{$plan->id}", $postUpdateLog->description);
        $this->assertSame($plan->id, $postUpdateLog->properties['context']['plan_id'] ?? null);
        $this->assertSame($plan->name, $postUpdateLog->properties['context']['plan_name'] ?? null);
        $this->assertSame($post->id, $postUpdateLog->properties['context']['post_id'] ?? null);
        $this->assertSame('PUT', $postUpdateLog->properties['technical']['method'] ?? null);
        $this->assertSame("/api/plan-posts/{$post->id}", $postUpdateLog->properties['technical']['endpoint'] ?? null);

        // 2. Inspect /api/system-logs/{id} details endpoint for human + technical layers
        $detailData = $this->getJson("/api/system-logs/{$postUpdateLog->id}")
            ->assertOk()
            ->json('data');

        $this->assertSame($plan->id, $detailData['context']['plan_id'] ?? null);
        $this->assertSame($plan->name, $detailData['context']['plan_name'] ?? null);
        $this->assertSame($post->id, $detailData['context']['post_id'] ?? null);
        $this->assertSame('PUT', $detailData['technical']['method'] ?? null);
        $this->assertSame("/api/plan-posts/{$post->id}", $detailData['technical']['endpoint'] ?? null);

        $designerChange = collect($detailData['changes'] ?? [])->firstWhere('field', 'designer_id');
        $this->assertNotNull($designerChange);
        $this->assertSame('المنفذ / المصمم', $designerChange['label']);
        $this->assertStringContainsString('أحمد المصمم', $designerChange['new_display']);
        $this->assertStringContainsString("#{$designer->id}", $designerChange['new_display']);
    }

    public function test_legacy_logs_are_enriched_on_read_and_searchable_by_plan_name_and_post_id(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $client = Client::create(['name' => 'شركة البحث ' . uniqid()]);

        $plan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'Social Campaign',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-11-30 23:00:00',
            'status' => 'reviewed',
        ]);

        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => '2026-12-15',
            'post_type' => 'Carousel',
        ]);

        // Simulate an old historical log saved prior to context enrichment
        $legacyLog = Activity::create([
            'log_name' => 'PlanPost',
            'description' => 'قام المستخدم بـ updated منشور داخل الخطة',
            'subject_type' => PlanPost::class,
            'subject_id' => $post->id,
            'event' => 'updated',
            'causer_type' => User::class,
            'causer_id' => $manager->id,
            'properties' => [
                'old' => ['post_type' => 'Infograph'],
                'attributes' => ['post_type' => 'Carousel'],
            ],
        ]);

        Sanctum::actingAs($manager);

        $searchByPlanRes = $this->getJson('/api/system-logs?search=' . urlencode($plan->name))
            ->assertOk()
            ->json('data.data');

        $foundLegacy = collect($searchByPlanRes)->firstWhere('id', $legacyLog->id);
        $this->assertNotNull($foundLegacy);
        $this->assertSame($plan->id, $foundLegacy['context']['plan_id'] ?? null);
        $this->assertSame($plan->name, $foundLegacy['context']['plan_name'] ?? null);
        $this->assertSame($post->id, $foundLegacy['context']['post_id'] ?? null);
        $this->assertStringNotContainsString('updated', $foundLegacy['description']);
        $this->assertStringContainsString($plan->name, $foundLegacy['description']);
        $this->assertStringContainsString("#{$post->id}", $foundLegacy['description']);

        // Search by #post_id and filter by plan_id
        $searchByPost = $this->getJson("/api/system-logs?search=%23{$post->id}")
            ->assertOk()
            ->json('data.data');
        $this->assertNotNull(collect($searchByPost)->firstWhere('id', $legacyLog->id));

        $filterByPlan = $this->getJson("/api/system-logs?plan_id={$plan->id}")
            ->assertOk()
            ->json('data.data');
        $this->assertNotNull(collect($filterByPlan)->firstWhere('id', $legacyLog->id));
    }
}
