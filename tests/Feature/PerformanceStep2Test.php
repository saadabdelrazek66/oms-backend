<?php

namespace Tests\Feature;

use App\Enums\DriveLinkType;
use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Client;
use App\Models\ClientDriveLink;
use App\Models\ClientFollowUp;
use App\Models\ContentPlan;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\PlanReviewHistory;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceBreak;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendanceFraudFlag;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PerformanceStep2Test extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        }

        $this->seed(AttendancePermissionSeeder::class);

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'job_title' => 'Operations Manager',
            'work_type' => WorkType::ONSITE,
        ]);

        $this->employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'work_type' => WorkType::REMOTE,
        ]);
    }

    public function test_content_plans_index_omits_heavy_nested_histories_and_duplicate_drive_links_while_show_loads_them(): void
    {
        Sanctum::actingAs($this->manager);

        $client = Client::create([
            'name' => 'Step2 Client',
            'phones' => ['01000000001'],
        ]);

        ClientDriveLink::create([
            'client_id' => $client->id,
            'title' => DriveLinkType::PLAN_REVIEW->value,
            'url' => 'https://drive.google.com/drive/folders/review123',
        ]);

        ClientDriveLink::create([
            'client_id' => $client->id,
            'title' => DriveLinkType::PLAN_FINAL_DELIVERY->value,
            'url' => 'https://drive.google.com/drive/folders/final123',
        ]);

        $plan = ContentPlan::create([
            'name' => 'خطة المرحلة الثانية',
            'client_id' => $client->id,
            'plan_type' => 'monthly',
            'status' => 'rejected',
            'requires_review' => true,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-12-25',
        ]);

        PlanReviewHistory::create([
            'content_plan_id' => $plan->id,
            'reviewer_id' => $this->manager->id,
            'action' => 'rejected',
            'notes' => 'تفاصيل طويلة لمراجعة الخطة لا ينبغي تحميلها في قائمة الكروت',
        ]);

        ClientFollowUp::create([
            'content_plan_id' => $plan->id,
            'user_id' => $this->manager->id,
            'content' => 'تحديث متابعة مفصل مع العميل',
        ]);

        $indexRes = $this->getJson('/api/content-plans?per_page=15');
        $indexRes->assertOk();

        $card = collect($indexRes->json('data'))->firstWhere('id', $plan->id);
        $this->assertNotNull($card);
        $this->assertSame(1, $card['review_histories_count']);
        $this->assertSame(1, $card['client_follow_ups_count']);
        $this->assertSame('https://drive.google.com/drive/folders/review123', $card['folders']['review_link'] ?? null);
        $this->assertSame('https://drive.google.com/drive/folders/final123', $card['folders']['final_delivery_link'] ?? null);

        $this->assertArrayNotHasKey('review_histories', $card);
        $this->assertArrayNotHasKey('client_follow_ups', $card);
        $this->assertArrayNotHasKey('archived_at', $card);
        $this->assertArrayNotHasKey('archive_folder_id', $card);
        $this->assertArrayNotHasKey('drive_links', $card['client'] ?? []);

        $showRes = $this->getJson("/api/content-plans/{$plan->id}");
        $showRes->assertOk();
        $detail = $showRes->json('data');

        $this->assertCount(1, $detail['review_histories'] ?? []);
        $this->assertCount(1, $detail['client_follow_ups'] ?? []);
        $this->assertArrayNotHasKey('drive_links', $detail['client'] ?? []);
        $this->assertSame('https://drive.google.com/drive/folders/review123', $detail['folders']['review_link'] ?? null);
    }

    public function test_plan_posts_index_uses_explicit_board_projection_and_excludes_unused_archive_columns(): void
    {
        $client = Client::create([
            'name' => 'Board Projection Client',
        ]);

        $plan = ContentPlan::create([
            'name' => 'خطة البورد',
            'client_id' => $client->id,
            'plan_type' => 'monthly',
            'status' => 'reviewed',
            'requires_review' => true,
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_delivery_date' => '2026-12-25',
        ]);

        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => '2026-12-10',
            'post_type' => 'تصميم',
            'designer_id' => $this->employee->id,
            'detailed_idea' => 'فكرة التصميم الأساسية للبورد',
            'estimated_hours' => 3.5,
            'notes' => 'ملاحظة مهمة على الصف',
        ]);

        Sanctum::actingAs($this->employee);

        $res = $this->getJson("/api/content-plans/{$plan->id}/posts");
        $res->assertOk();

        $row = collect($res->json('data'))->firstWhere('id', $post->id);
        $this->assertNotNull($row);
        $this->assertSame('فكرة التصميم الأساسية للبورد', $row['detailed_idea']);
        $this->assertSame('ملاحظة مهمة على الصف', $row['notes']);
        $this->assertArrayHasKey('is_partially_shifted', $row);
        $this->assertArrayHasKey('shifted_hours_to_future', $row);

        $this->assertArrayNotHasKey('content_links', $row);
        $this->assertArrayNotHasKey('updated_at', $row);
        $this->assertArrayNotHasKey('archived_at', $row);
        $this->assertArrayNotHasKey('archived_by', $row);
        $this->assertArrayNotHasKey('archive_reason', $row);
        $this->assertArrayNotHasKey('is_auto_archived', $row);
        $this->assertArrayNotHasKey('archive_folder_id', $row);
    }

    public function test_system_logs_index_omits_snapshot_properties_and_show_endpoint_hydrates_details(): void
    {
        $activity = Activity::create([
            'log_name' => 'PlanPost',
            'description' => 'تحديث محتوى المنشور',
            'event' => 'updated',
            'causer_type' => User::class,
            'causer_id' => $this->manager->id,
            'properties' => [
                'old' => ['caption' => 'نص قديم طويل جداً'],
                'attributes' => ['caption' => 'نص جديد طويل جداً'],
            ],
        ]);

        Sanctum::actingAs($this->employee);
        $this->getJson('/api/system-logs')->assertForbidden();
        $this->getJson("/api/system-logs/{$activity->id}")->assertForbidden();

        Sanctum::actingAs($this->manager);

        $indexRes = $this->getJson('/api/system-logs?per_page=10');
        $indexRes->assertOk();

        $row = collect($indexRes->json('data.data'))->firstWhere('id', $activity->id);
        $this->assertNotNull($row);
        $this->assertTrue($row['has_details']);
        $this->assertArrayNotHasKey('properties', $row);
        $this->assertSame($this->manager->name, $row['causer']);

        $showRes = $this->getJson("/api/system-logs/{$activity->id}");
        $showRes->assertOk()
            ->assertJsonPath('data.id', $activity->id)
            ->assertJsonPath('data.properties.old.caption', 'نص قديم طويل جداً')
            ->assertJsonPath('data.properties.attributes.caption', 'نص جديد طويل جداً');
    }

    public function test_attendance_team_live_omits_heavy_subcollections_and_preserves_ui_metrics(): void
    {
        $today = Carbon::today()->toDateString();

        $device = AttendanceDevice::create([
            'user_id' => $this->employee->id,
            'device_fingerprint' => 'step2-fp-' . uniqid(),
            'device_label' => 'Chrome Windows',
            'platform' => 'Windows',
            'status' => DeviceStatus::APPROVED,
        ]);

        $record = AttendanceRecord::create([
            'user_id' => $this->employee->id,
            'work_date' => $today,
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => Carbon::now()->subHours(2),
            'device_id' => $device->id,
            'check_in_ip' => '197.50.10.20',
            'late_minutes' => 10,
            'active_minutes' => 110,
            'break_minutes' => 15,
            'idle_minutes' => 5,
            'worked_minutes' => 110,
            'verification_score' => 92,
            'status' => AttendanceStatus::LATE,
        ]);

        // Historical ended break + active break
        AttendanceBreak::create([
            'attendance_record_id' => $record->id,
            'user_id' => $this->employee->id,
            'started_at' => Carbon::now()->subHour(),
            'ended_at' => Carbon::now()->subMinutes(45),
            'duration_minutes' => 15,
        ]);

        $activeBreak = AttendanceBreak::create([
            'attendance_record_id' => $record->id,
            'user_id' => $this->employee->id,
            'started_at' => Carbon::now()->subMinutes(5),
            'notes' => 'صلاة',
        ]);

        // Presence check + fraud flag that should NOT be serialized as arrays in live roster rows
        AttendancePresenceCheck::create([
            'attendance_record_id' => $record->id,
            'user_id' => $this->employee->id,
            'challenge_token' => 'tok-' . uniqid(),
            'challenge_code' => '1234',
            'status' => PresenceCheckStatus::CONFIRMED,
            'dispatched_at' => Carbon::now()->subMinutes(30),
            'expires_at' => Carbon::now()->subMinutes(25),
        ]);

        AttendanceFraudFlag::create([
            'attendance_record_id' => $record->id,
            'user_id' => $this->employee->id,
            'flag_type' => 'shared_ip_collision',
            'severity' => 'medium',
            'points_deducted' => 8,
            'description' => 'تبديل عنوان الشبكة',
            'is_resolved' => false,
        ]);

        Sanctum::actingAs($this->manager);

        $res = $this->getJson('/api/attendance/team/live?date=' . $today);
        $res->assertOk();

        $summary = $res->json('data.summary');
        $this->assertGreaterThanOrEqual(1, $summary['on_break']);
        $this->assertGreaterThanOrEqual(1, $summary['flagged']);

        $row = collect($res->json('data.roster'))->firstWhere('user.id', $this->employee->id);
        $this->assertNotNull($row);
        $this->assertSame('on_break', $row['live_state']);
        $this->assertSame(1, $row['unresolved_flags_count']);
        $this->assertSame($activeBreak->id, $row['active_break']['id'] ?? null);
        $this->assertSame('Chrome Windows', $row['record']['device']['device_label'] ?? null);
        $this->assertSame(92, $row['record']['verification_score']);

        $this->assertArrayNotHasKey('presence_checks', $row['record']);
        $this->assertArrayNotHasKey('fraud_flags', $row['record']);
        $this->assertArrayNotHasKey('breaks', $row['record']);
        $this->assertArrayNotHasKey('resolution_notes', $row['record']);
    }
}
