<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserTasksStep1Test extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $designer;
    private User $reviewerA;
    private User $reviewerB;
    private ContentPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        }

        Carbon::setTestNow(Carbon::parse('2026-12-07 12:00:00'));

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'manager-ut-s1@octomedia.com',
        ]);

        $this->designer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'email' => 'designer-ut-s1@octomedia.com',
        ]);

        $this->reviewerA = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Content Lead',
            'email' => 'reva-ut-s1@octomedia.com',
        ]);

        $this->reviewerB = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Creative Reviewer',
            'email' => 'revb-ut-s1@octomedia.com',
        ]);

        $perms = Permission::whereIn('code', ['posts.view', 'plans.view'])->pluck('id')->all();
        foreach ([$this->designer, $this->reviewerA, $this->reviewerB] as $u) {
            $u->permissions()->sync($perms);
            $u->forceFill(['has_custom_permissions' => true])->save();
        }

        $client = Client::create(['name' => 'عميل اختبارات المهام']);
        $this->plan = ContentPlan::create([
            'name' => 'خطة ديسمبر الاختبارية',
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'planned_delivery_date' => '2026-12-20 12:00:00',
            'planned_review_date' => '2026-12-18 12:00:00',
            'requires_review' => true,
            'status' => 'reviewed',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function createPost(array $overrides = []): PlanPost
    {
        return PlanPost::create(array_merge([
            'content_plan_id' => $this->plan->id,
            'designer_id' => $this->designer->id,
            'reviewer_ids' => [$this->reviewerA->id, $this->reviewerB->id],
            'post_type' => 'تصميم',
            'target_date' => '2026-12-10',
            'deadline' => '2026-12-09 15:00:00',
            'actual_publish_status' => 'لم يتم',
            'finance_status' => 'غير ممول',
        ], $overrides));
    }

    public function test_stats_reflect_all_pages_fallback_to_target_date_and_outside_range_attention(): void
    {
        // إنشاء 13 منشوراً مسلماً في ديسمبر لتجاوز حد الـ 12 في الصفحة الأولى
        for ($i = 1; $i <= 13; $i++) {
            $this->createPost([
                'deadline' => '2026-12-' . str_pad((string) ($i + 8), 2, '0', STR_PAD_LEFT) . ' 15:00:00',
                'delivered_at' => now(),
                'review_status' => 'معتمد',
                'manager_review_status' => 'معتمد',
            ]);
        }

        // منشور بديدلاين NULL لكن target_date داخل ديسمبر (عاجل وغير مسلم)
        $fallbackPost = $this->createPost([
            'deadline' => null,
            'target_date' => '2026-12-12',
            'delivered_at' => null,
            'is_urgent' => true,
        ]);

        // منشور مرفوض مع وجود delivered_at داخل ديسمبر (يجب أن يحتسب قيد التسليم + مرفوض!)
        $this->createPost([
            'deadline' => '2026-12-11 15:00:00',
            'delivered_at' => now(),
            'manager_review_status' => 'مرفوض',
        ]);

        // منشور متأخر من الشهر السابق خارج فلتر ديسمبر
        $this->createPost([
            'deadline' => '2026-11-25 15:00:00',
            'delivered_at' => null,
        ]);

        $res = $this->actingAs($this->designer, 'sanctum')
            ->getJson('/api/user-tasks?deadline_from=2026-12-01&deadline_to=2026-12-31')
            ->assertStatus(200);

        // الإجمالي الكامل داخل ديسمبر = 15 (وليس 12!)
        $this->assertEquals(15, $res->json('stats.total'));
        $this->assertEquals(13, $res->json('stats.delivered'));
        $this->assertEquals(2, $res->json('stats.pending_delivery'));
        $this->assertEquals(1, $res->json('stats.rejected'));
        $this->assertEquals(1, $res->json('stats.urgent'));
        $this->assertEquals(1, $res->json('outside_range_attention_count'));

        // المنشور الذي يعتمد على target_date موجود في النتائج عند التصفية على عاجل
        $urgentRes = $this->actingAs($this->designer, 'sanctum')
            ->getJson('/api/user-tasks?deadline_from=2026-12-01&deadline_to=2026-12-31&quick_tab=urgent')
            ->assertStatus(200);
        $this->assertEquals($fallbackPost->id, $urgentRes->json('tasks.data.0.id'));
    }

    public function test_needs_review_quick_tab_and_role_filter_for_reviewers(): void
    {
        // منشور سُلم: المراجع أ اعتمده شخصياً، المراجع ب لم يراجعه بعد
        $postWaitingB = $this->createPost([
            'delivered_at' => now(),
            'review_status' => 'قيد الانتظار',
            'reviewers_statuses' => [(string) $this->reviewerA->id => 'معتمد'],
        ]);

        // منشور لم يُسلم بعد (لا يجب أن يظهر في needs_review)
        $this->createPost([
            'delivered_at' => null,
        ]);

        // بالنسبة للمراجع أ: عدد ما ينتظر مراجعته الشخصية = 0
        $resA = $this->actingAs($this->reviewerA, 'sanctum')
            ->getJson('/api/user-tasks?quick_tab=needs_review')
            ->assertStatus(200);
        $this->assertEquals(0, $resA->json('stats.needs_my_review'));
        $this->assertCount(0, $resA->json('tasks.data'));

        // بالنسبة للمراجع ب: المنشور الأول ينتظر مراجعته الشخصية = 1
        $resB = $this->actingAs($this->reviewerB, 'sanctum')
            ->getJson('/api/user-tasks?quick_tab=needs_review&role_filter=reviewer')
            ->assertStatus(200);
        $this->assertEquals(1, $resB->json('stats.needs_my_review'));
        $this->assertCount(1, $resB->json('tasks.data'));
        $this->assertEquals($postWaitingB->id, $resB->json('tasks.data.0.id'));
    }
}
