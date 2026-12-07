<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserTasksStep4Test extends TestCase
{
    use DatabaseTransactions;

    public function test_show_post_quick_preview_enforces_authorization_and_merges_rejection_timeline(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }
        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        }

        $designer = User::factory()->create(['role' => Role::EMPLOYEE, 'email' => 'des-ut4@octomedia.com']);
        $reviewer = User::factory()->create(['role' => Role::EMPLOYEE, 'email' => 'rev-ut4@octomedia.com']);
        $outsider = User::factory()->create(['role' => Role::EMPLOYEE, 'email' => 'out-ut4@octomedia.com']);

        $client = Client::create(['name' => 'عميل معاينة سريعة']);
        $plan = ContentPlan::create([
            'name' => 'خطة يناير للمعاينة',
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'planned_delivery_date' => '2026-12-25 12:00:00',
            'planned_review_date' => '2026-12-22 12:00:00',
            'requires_review' => true,
            'status' => 'reviewed',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
        ]);

        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'designer_id' => $designer->id,
            'reviewer_ids' => [$reviewer->id],
            'post_type' => 'موشن',
            'target_date' => '2026-12-10',
            'objective' => 'توضيح ميزة السرعة',
            'detailed_idea' => 'فكرة مشهد ثلاثي الأبعاد مع موسيقى حماسية',
            'caption' => 'اكتشف السرعة الجديدة الآن!',
            'rejection_history' => [
                ['reason' => 'ملاحظة القسم الأولى', 'date' => '2026-12-06 10:00:00', 'reviewer_name' => 'مشرف القسم'],
            ],
            'manager_rejection_history' => [
                ['reason' => 'ملاحظة المدير الأحدث', 'date' => '2026-12-07 09:00:00', 'reviewer_name' => 'المدير العام'],
            ],
            'actual_publish_status' => 'لم يتم',
            'finance_status' => 'غير ممول',
        ]);

        // مستخدم غير ذي صلة يُمنع من المعاينة (403)
        $this->actingAs($outsider, 'sanctum')
            ->getJson("/api/plan-posts/{$post->id}")
            ->assertStatus(403);

        // المنفذ والمراجع يحصلان على التفاصيل الكاملة وسجل الرفض مرتباً من الأحدث
        $res = $this->actingAs($designer, 'sanctum')
            ->getJson("/api/plan-posts/{$post->id}")
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.client_name', 'عميل معاينة سريعة')
            ->assertJsonPath('data.detailed_idea', 'فكرة مشهد ثلاثي الأبعاد مع موسيقى حماسية')
            ->assertJsonPath('data.rejection_timeline.0.reason', 'ملاحظة المدير الأحدث')
            ->assertJsonPath('data.rejection_timeline.1.reason', 'ملاحظة القسم الأولى');

        $this->assertEquals('موشن', $res->json('data.post_type'));
    }
}
