<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\User;
use App\Services\WorkloadCascadingService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UserTasksStep2Test extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $designer;
    private User $reviewer;
    private User $mediaBuyer;
    private Client $client;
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

        $saturday = Carbon::today()->next(Carbon::SATURDAY)->setTime(10, 0);
        Carbon::setTestNow($saturday);

        $workingDays = ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'];

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'manager-ut-s2@octomedia.com',
            'working_days' => $workingDays,
        ]);

        $this->designer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'email' => 'designer-ut-s2@octomedia.com',
            'working_days' => $workingDays,
        ]);

        $this->reviewer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Content Lead',
            'email' => 'reviewer-ut-s2@octomedia.com',
            'working_days' => $workingDays,
        ]);

        $this->mediaBuyer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Media Buyer',
            'email' => 'mediabuyer-ut-s2@octomedia.com',
            'working_days' => $workingDays,
        ]);

        $perms = Permission::whereIn('code', ['posts.view', 'plans.view'])->pluck('id')->all();
        foreach ([$this->designer, $this->reviewer, $this->mediaBuyer] as $u) {
            $u->permissions()->sync($perms);
            $u->forceFill(['has_custom_permissions' => true])->save();
        }

        $this->client = Client::create(['name' => 'شركة النور للتجارة']);
        $this->plan = ContentPlan::create([
            'name' => 'خطة النور الشهرية',
            'client_id' => $this->client->id,
            'plan_type' => 'شهري',
            'planned_delivery_date' => $saturday->copy()->addDays(14)->toDateTimeString(),
            'planned_review_date' => $saturday->copy()->addDays(12)->toDateTimeString(),
            'requires_review' => true,
            'status' => 'reviewed',
            'start_date' => $saturday->copy()->subDays(2)->toDateString(),
            'end_date' => $saturday->copy()->addDays(20)->toDateString(),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_today_hours_only_counted_for_today_and_delivery_filter_treats_rejected_as_pending(): void
    {
        $today = Carbon::today()->toDateString();
        $tomorrow = Carbon::today()->addDay()->toDateString();
        $nextWeek = Carbon::today()->addDays(5)->toDateString();

        // 1. منشور ديدلاينه بعد 5 أيام: ساعات اليوم = 0 رغم عدم اكتماله
        $futurePost = PlanPost::create([
            'content_plan_id' => $this->plan->id,
            'designer_id' => $this->designer->id,
            'reviewer_ids' => [$this->reviewer->id],
            'post_type' => 'فيديو',
            'target_date' => Carbon::today()->addDays(7)->toDateString(),
            'deadline' => $nextWeek . ' 16:00:00',
            'estimated_hours' => 4.0,
            'objective' => 'إبراز مميزات المنتج الجديد بطريقة سريعة وجذابة للجمهور',
            'detailed_idea' => 'تفصيل نصي ثقيل يجب ألا يظهر في القائمة',
            'actual_publish_status' => 'لم يتم',
            'finance_status' => 'ممول',
        ]);

        // 2. منشور ديدلاينه اليوم وتم تشفيت 1.5 ساعة منه للغد -> يتبقى 1.5 س اليوم
        $todayPost = PlanPost::create([
            'content_plan_id' => $this->plan->id,
            'designer_id' => $this->designer->id,
            'reviewer_ids' => [$this->reviewer->id],
            'post_type' => 'تصميم',
            'target_date' => Carbon::today()->addDays(4)->toDateString(),
            'deadline' => $today . ' 16:00:00',
            'estimated_hours' => 3.0,
            'actual_publish_status' => 'لم يتم',
            'finance_status' => 'غير ممول',
        ]);
        app(WorkloadCascadingService::class)->shiftTaskHours(
            $this->designer->id,
            'plan_post',
            $todayPost->id,
            1.5,
            $today,
            $tomorrow,
            'تخفيف ضغط اليوم',
            'manual'
        );

        // 3. منشور مرفوض مع وجود delivered_at وسبب رفض
        $rejectedPost = PlanPost::create([
            'content_plan_id' => $this->plan->id,
            'designer_id' => $this->designer->id,
            'reviewer_ids' => [$this->reviewer->id],
            'post_type' => 'كاروسيل',
            'target_date' => Carbon::today()->addDays(4)->toDateString(),
            'deadline' => $tomorrow . ' 16:00:00',
            'estimated_hours' => 2.5,
            'delivered_at' => now()->subHour(),
            'manager_review_status' => 'مرفوض',
            'manager_rejection_history' => [
                ['reason' => 'ألوان الهوية تحتاج تعديل', 'date' => now()->toDateTimeString(), 'reviewer_name' => 'أحمد المدير'],
            ],
            'actual_publish_status' => 'لم يتم',
            'finance_status' => 'غير ممول',
        ]);

        // فحص قائمة المصمم
        $res = $this->actingAs($this->designer, 'sanctum')
            ->getJson('/api/user-tasks')
            ->assertStatus(200);

        $rows = collect($res->json('tasks.data'));
        $futureRow = $rows->firstWhere('id', $futurePost->id);
        $todayRow = $rows->firstWhere('id', $todayPost->id);
        $rejectedRow = $rows->firstWhere('id', $rejectedPost->id);

        $this->assertNotNull($futureRow);
        $this->assertEquals(0.0, (float) $futureRow['allocated_hours_today']);
        $this->assertFalse($futureRow['is_scheduled_today']);
        $this->assertEquals(4.0, (float) $futureRow['total_estimated_hours']);
        $this->assertEquals('شركة النور للتجارة', $futureRow['client_name']);
        $this->assertEquals('designer', $futureRow['role_in_post']);
        $this->assertNotEmpty($futureRow['objective_excerpt']);
        $this->assertArrayNotHasKey('detailed_idea', $futureRow);
        $this->assertArrayNotHasKey('manager_rejection_history', $futureRow);

        $this->assertNotNull($todayRow);
        $this->assertEquals(1.5, (float) $todayRow['allocated_hours_today']);
        $this->assertTrue($todayRow['is_scheduled_today']);
        $this->assertEquals($tomorrow, $todayRow['shifted_to_date']);
        $this->assertEquals(1.5, (float) $todayRow['shifted_targets'][0]['hours']);

        $this->assertNotNull($rejectedRow);
        $this->assertTrue($rejectedRow['is_rejected']);
        $this->assertTrue($rejectedRow['needs_resubmission']);
        $this->assertEquals('ألوان الهوية تحتاج تعديل', $rejectedRow['latest_rejection_reason']);
        $this->assertEquals('أحمد المدير', $rejectedRow['latest_rejection_by']);

        $this->assertContains('كاروسيل', $res->json('available_post_types'));

        // فلتر pending يضم المرفوضة حتى لو سبق تسليمها، و delivered يستبعدها
        $pendingRes = $this->actingAs($this->designer, 'sanctum')
            ->getJson('/api/user-tasks?delivery_status=pending')
            ->assertStatus(200);
        $this->assertNotNull(collect($pendingRes->json('tasks.data'))->firstWhere('id', $rejectedPost->id));

        $deliveredRes = $this->actingAs($this->designer, 'sanctum')
            ->getJson('/api/user-tasks?delivery_status=delivered')
            ->assertStatus(200);
        $this->assertNull(collect($deliveredRes->json('tasks.data'))->firstWhere('id', $rejectedPost->id));

        // فحص الدور للمراجع وللميديا باير
        $revRes = $this->actingAs($this->reviewer, 'sanctum')
            ->getJson('/api/user-tasks')
            ->assertStatus(200);
        $revRow = collect($revRes->json('tasks.data'))->firstWhere('id', $todayPost->id);
        $this->assertEquals('reviewer', $revRow['role_in_post']);
        $this->assertEquals('قيد الانتظار', $revRow['my_review_status']);

        $mbRes = $this->actingAs($this->mediaBuyer, 'sanctum')
            ->getJson('/api/user-tasks')
            ->assertStatus(200);
        $mbRow = collect($mbRes->json('tasks.data'))->firstWhere('id', $futurePost->id);
        $this->assertEquals('media_buyer', $mbRow['role_in_post']);
    }
}
