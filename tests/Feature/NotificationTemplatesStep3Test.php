<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\NotificationTemplate;
use App\Models\Permission;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\Notifications\Notifications\SystemNotification;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Modules\QuickTasks\Services\QuickTaskService;
use Carbon\Carbon;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class NotificationTemplatesStep3Test extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $designer;
    private User $reviewer;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        if (NotificationTemplate::count() === 0) {
            $this->seed(NotificationTemplateSeeder::class);
        }

        // Test rendered output against default time-aware templates cleanly inside rolled-back transaction
        NotificationTemplate::query()->update([
            'title_template' => DB::raw('default_title'),
            'template_body' => DB::raw('default_body'),
            'is_enabled' => true,
        ]);
        Cache::flush();

        Carbon::setTestNow(Carbon::parse('2026-12-13 10:00:00'));

        $this->manager = User::factory()->create([
            'name' => 'أحمد المدير',
            'role' => Role::MANAGER,
            'phone' => '201000000001',
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        $this->designer = User::factory()->create([
            'name' => 'سارة المصممة',
            'role' => Role::EMPLOYEE,
            'phone' => '201000000002',
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        $this->reviewer = User::factory()->create([
            'name' => 'عمر المراجع',
            'role' => Role::EMPLOYEE,
            'phone' => '201000000003',
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_quick_task_notifications_inject_time_variables_and_shift_fairness(): void
    {
        Notification::fake();
        $this->actingAs($this->manager);

        /** @var QuickTaskService $quickService */
        $quickService = app(QuickTaskService::class);

        $task = $quickService->createTask([
            'title' => 'تصميم بنر عاجل',
            'assigned_to' => $this->designer->id,
            'deadline' => '2026-12-13 15:00:00',
            'estimated_hours' => 2,
        ], null, null, $this->manager->id);

        $createdBodies = Notification::sent($this->designer, SystemNotification::class)
            ->map(fn (SystemNotification $n) => $n->data['body'] ?? '');
        $this->assertNotEmpty($createdBodies, 'quick_task_created notification not sent');
        $createdBody = $createdBodies->last();
        $this->assertStringContainsString('الأحد 2026-12-13 - 03:00 م', $createdBody);
        $this->assertStringContainsString('متبقي 5 ساعات', $createdBody);
        $this->assertStringContainsString('اقترب الموعد', $createdBody);
        $this->assertStringNotContainsString('{deadline}', $createdBody);
        $this->assertStringNotContainsString('{time_remaining}', $createdBody);

        // Simulate workload shift to Dec 15 18:00 then submit & reject to verify shifted effective deadline
        $task->update([
            'is_displaced' => true,
            'original_deadline' => '2026-12-13 15:00:00',
            'displaced_reason' => 'أولوية مهمة طارئة',
        ]);
        TaskWorkloadAllocation::create([
            'user_id' => $this->designer->id,
            'allocatable_type' => 'quick_task',
            'allocatable_id' => $task->id,
            'work_date' => '2026-12-15',
            'allocated_hours' => 2.0,
            'is_shifted' => true,
            'shift_source' => 'auto',
            'shifted_from_date' => '2026-12-13',
            'shift_reason' => 'أولوية مهمة طارئة',
        ]);

        $this->actingAs($this->designer);
        $quickService->submitTask($task->fresh(), [], null, null, $this->designer->id);

        $submittedBodies = Notification::sent($this->manager, SystemNotification::class)
            ->map(fn (SystemNotification $n) => $n->data['body'] ?? '');
        $this->assertNotEmpty($submittedBodies, 'quick_task_submitted notification not sent');
        $submittedBody = $submittedBodies->last();
        $this->assertStringContainsString('الثلاثاء 2026-12-15 - 06:00 م', $submittedBody);
        $this->assertStringContainsString('تم التسليم في الموعد', $submittedBody);
        $this->assertStringContainsString('أولوية مهمة طارئة', $submittedBody);

        $this->actingAs($this->manager);
        $quickService->reviewTask($task->fresh(), [
            'status_changed_to' => 'rejected',
            'feedback_text' => 'يرجى تعديل التباين اللوني',
        ], null, null, $this->manager->id);

        $rejectedBodies = Notification::sent($this->designer, SystemNotification::class)
            ->map(fn (SystemNotification $n) => $n->data['body'] ?? '');
        $this->assertGreaterThanOrEqual(2, $rejectedBodies->count());
        $rejectedBody = $rejectedBodies->last();
        $this->assertStringContainsString('رفض المهمة السريعة', $rejectedBody);
        $this->assertStringContainsString('الثلاثاء 2026-12-15 - 06:00 م', $rejectedBody);
        $this->assertStringContainsString('مُرحّل بالتشفيت', $rejectedBody);
    }

    public function test_project_task_notifications_render_time_variables_and_effective_shifted_deadline(): void
    {
        Notification::fake();

        $editPerm = Permission::firstOrCreate(
            ['code' => 'tasks.edit'],
            ['name' => 'تعديل المهام', 'module' => 'tasks']
        );
        $this->designer->permissions()->syncWithoutDetaching([$editPerm->id]);
        $this->designer->forceFill(['has_custom_permissions' => true])->save();
        $this->designer->unsetRelation('permissions');

        $project = Project::create([
            'name' => 'بوابة التجارة الإلكترونية',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-30',
        ]);
        $project->users()->attach([$this->manager->id, $this->designer->id]);

        $this->actingAs($this->manager);

        $response = $this->postJson("/api/projects/{$project->id}/tasks", [
            'title' => 'برمجة صفحة الدفع',
            'assigned_to' => $this->designer->id,
            'due_date' => '2026-12-13 11:30:00',
            'estimated_hours' => 1.5,
        ]);

        $response->assertCreated();
        $whatsappLink = $response->json('whatsapp_link');
        $this->assertNotEmpty($whatsappLink);

        $decodedWa = urldecode($whatsappLink);
        $this->assertStringContainsString('الأحد 2026-12-13 - 11:30 ص', $decodedWa);
        $this->assertStringContainsString('متبقي 1 ساعة و 30 دقيقة', $decodedWa);
        $this->assertStringContainsString('عاجل', $decodedWa);
        $this->assertStringNotContainsString('{deadline}', $decodedWa);

        Notification::assertSentTo($this->designer, SystemNotification::class, function (SystemNotification $notif) {
            $body = $notif->data['body'] ?? '';

            return str_contains($body, 'برمجة صفحة الدفع')
                && str_contains($body, 'الأحد 2026-12-13 - 11:30 ص')
                && str_contains($body, 'عاجل');
        });

        // Employee update triggers project_task_updated WhatsApp link with shifted deadline
        $taskId = $response->json('data.id');
        TaskWorkloadAllocation::where('allocatable_type', 'task')
            ->where('allocatable_id', $taskId)
            ->delete();
        TaskWorkloadAllocation::create([
            'user_id' => $this->designer->id,
            'allocatable_type' => 'task',
            'allocatable_id' => $taskId,
            'work_date' => '2026-12-15',
            'allocated_hours' => 1.5,
            'is_shifted' => true,
            'shift_source' => 'auto',
            'shifted_from_date' => '2026-12-13',
            'shift_reason' => 'تشفيت لإجازات نهاية الأسبوع',
        ]);
        Task::whereKey($taskId)->update([
            'is_displaced' => true,
            'original_due_date' => '2026-12-13 11:30:00',
            'displaced_reason' => 'تشفيت لإجازات نهاية الأسبوع',
        ]);

        $this->actingAs($this->designer);
        $updateResp = $this->putJson("/api/tasks/{$taskId}", [
            'status' => 'in_review',
        ]);
        $updateResp->assertOk();

        $decodedUpdateWa = urldecode((string)$updateResp->json('whatsapp_link'));
        $this->assertStringContainsString('الثلاثاء 2026-12-15 - 06:00 م', $decodedUpdateWa);
        $this->assertStringContainsString('مُرحّل بالتشفيت', $decodedUpdateWa);
    }

    public function test_content_plan_lifecycle_notifications_include_stage_deadlines_and_remaining_time(): void
    {
        Notification::fake();

        $client = Client::create(['name' => 'شركة النخبة']);
        $this->actingAs($this->manager);

        // 1. Store plan -> plan_assigned
        $storeResp = $this->postJson('/api/content-plans', [
            'name' => 'خطة ديسمبر',
            'client_id' => $client->id,
            'plan_type' => 'monthly',
            'requires_review' => true,
            'planned_initial_delivery_date' => '2026-12-14',
            'planned_review_date' => '2026-12-15',
            'planned_delivery_date' => '2026-12-16',
            'start_date' => '2026-12-13',
            'end_date' => '2026-12-30',
            'responsible_ids' => [$this->designer->id],
            'reviewer_ids' => [$this->reviewer->id],
        ]);
        $storeResp->assertCreated();
        $planId = $storeResp->json('data.id');
        $planName = (string) $storeResp->json('data.name');

        $desBodies1 = Notification::sent($this->designer, SystemNotification::class)
            ->map(fn (SystemNotification $n) => $n->data['body'] ?? '');
        $this->assertNotEmpty($desBodies1, 'plan_assigned not sent');
        $this->assertStringContainsString($planName, $desBodies1->last());
        $this->assertStringContainsString('الاثنين 2026-12-14', $desBodies1->last());

        // 2. Submit for review -> plan_review_needed (manager)
        $this->actingAs($this->designer);
        $reviewResp = $this->postJson("/api/content-plans/{$planId}/submit-review", [
            'link' => 'https://drive.google.com/file/d/testPlanFile123/view',
            'notes' => 'تم تجهيز جميع المسودات',
        ]);
        $reviewResp->assertOk();

        $mgrBodies1 = Notification::sent($this->manager, SystemNotification::class)
            ->map(fn (SystemNotification $n) => $n->data['body'] ?? '');
        $this->assertNotEmpty($mgrBodies1, 'plan_review_needed not sent');
        $this->assertStringContainsString('الثلاثاء 2026-12-15', $mgrBodies1->last());
        $this->assertStringContainsString('تم التسليم في الموعد', $mgrBodies1->last());

        // 3. Approve plan -> plan_approved_internal (designer)
        $this->actingAs($this->manager);
        $approveResp = $this->postJson("/api/content-plans/{$planId}/approve");
        $approveResp->assertOk();

        $desBodies2 = Notification::sent($this->designer, SystemNotification::class)
            ->map(fn (SystemNotification $n) => $n->data['body'] ?? '');
        $this->assertGreaterThanOrEqual(2, $desBodies2->count());
        $this->assertStringContainsString('الأربعاء 2026-12-16', $desBodies2->last());

        // 4. Client approval -> client_plan_approved
        $clientApproveResp = $this->postJson("/api/content-plans/{$planId}/client-approval");
        $clientApproveResp->assertOk();

        $desBodies3 = Notification::sent($this->designer, SystemNotification::class)
            ->map(fn (SystemNotification $n) => $n->data['body'] ?? '');
        $this->assertGreaterThanOrEqual(3, $desBodies3->count());
        $this->assertStringContainsString('العميل', $desBodies3->last());
        $this->assertStringContainsString('الأربعاء 2026-12-16', $desBodies3->last());

        // 5. Final delivery -> manager_delivery (manager)
        $this->actingAs($this->designer);
        $finalResp = $this->postJson("/api/content-plans/{$planId}/final-delivery", [
            'link' => 'https://drive.google.com/file/d/testFinalPlan123/view',
            'notes' => 'النسخة النهائية جاهزة',
        ]);
        $finalResp->assertOk();

        $mgrBodies2 = Notification::sent($this->manager, SystemNotification::class)
            ->map(fn (SystemNotification $n) => $n->data['body'] ?? '');
        $this->assertGreaterThanOrEqual(2, $mgrBodies2->count());
        $this->assertStringContainsString('النهائي', $mgrBodies2->last());
        $this->assertStringContainsString('الأربعاء 2026-12-16', $mgrBodies2->last());
        $this->assertStringContainsString('تم التسليم في الموعد', $mgrBodies2->last());
    }

    public function test_plan_post_notifications_and_whatsapp_payload_include_deadline_and_shift_info(): void
    {
        Notification::fake();

        $client = Client::create(['name' => 'عميل المنشورات']);
        $plan = ContentPlan::create([
            'name' => 'خطة سوشيال',
            'client_id' => $client->id,
            'plan_type' => 'monthly',
            'status' => 'approved',
            'planned_delivery_date' => '2026-12-20',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-30',
            'required_brief_fields' => ['designer_id', 'deadline'],
        ]);

        $post = $plan->posts()->create([
            'designer_id' => $this->designer->id,
            'reviewer_ids' => [$this->reviewer->id],
            'post_type' => 'تصميم بوست',
            'target_date' => '2026-12-14',
            'deadline' => '2026-12-13 11:00:00',
            'estimated_hours' => 2,
            'is_displaced' => true,
            'original_deadline' => '2026-12-13 11:00:00',
            'displaced_reason' => 'مهمة طارئة في الخطة',
        ]);

        TaskWorkloadAllocation::create([
            'user_id' => $this->designer->id,
            'allocatable_type' => 'plan_post',
            'allocatable_id' => $post->id,
            'work_date' => '2026-12-14',
            'allocated_hours' => 2.0,
            'is_shifted' => true,
            'shift_source' => 'auto',
            'shifted_from_date' => '2026-12-13',
            'shift_reason' => 'مهمة طارئة في الخطة',
        ]);

        // 1. Start execution -> post_execution_started
        $this->actingAs($this->manager);
        $startResp = $this->postJson("/api/plan-posts/{$post->id}/start-execution");
        $startResp->assertOk();

        $startWa = (string)$startResp->json('whatsapp_payload.message');
        $this->assertStringContainsString('الاثنين 2026-12-14 - 06:00 م', $startWa);
        $this->assertStringContainsString('مُرحّل بالتشفيت', $startWa);
        $this->assertStringNotContainsString('{deadline}', $startWa);

        Notification::assertSentTo($this->designer, SystemNotification::class, function (SystemNotification $notif) {
            $body = $notif->data['body'] ?? '';

            return str_contains($body, 'الاثنين 2026-12-14 - 06:00 م')
                && str_contains($body, 'مُرحّل بالتشفيت');
        });

        // 2. Designer delivers post -> post_delivered (system notif + whatsapp payload)
        $this->actingAs($this->designer);
        $deliverResp = $this->putJson("/api/plan-posts/{$post->id}", [
            'delivery_links' => 'https://drive.google.com/file/d/postDelivery99/view',
            'delivered_at' => '2026-12-13 10:00:00',
        ]);
        $deliverResp->assertOk();

        $deliverWa = (string)$deliverResp->json('whatsapp_payload.message');
        $this->assertStringContainsString('الاثنين 2026-12-14 - 06:00 م', $deliverWa);
        $this->assertStringContainsString('تم التسليم في الموعد', $deliverWa);

        // 3. Reviewer rejects -> post_rejected
        $this->actingAs($this->reviewer);
        $rejectResp = $this->postJson("/api/plan-posts/{$post->id}/review", [
            'review_type' => 'reviewer',
            'status' => 'مرفوض',
            'reason' => 'الخط صغير جداً',
        ]);
        $rejectResp->assertOk();

        $rejectWa = (string)$rejectResp->json('whatsapp_payload.message');
        $this->assertStringContainsString('الخط صغير جداً', $rejectWa);
        $this->assertStringContainsString('الأحد 2026-12-13 - 11:00 ص', $rejectWa);
        $this->assertStringContainsString('عاجل - أقل من ساعتين', $rejectWa);
    }

    public function test_auto_duplicate_plans_command_injects_time_variables(): void
    {
        Notification::fake();

        $client = Client::create(['name' => 'عميل التجديد التلقائي']);
        // Reference date Nov 20 => nextMonthWorkDate Dec 20 => triggerDate Dec 13 <= now (Dec 13)
        $plan = ContentPlan::create([
            'name' => 'خطة متجددة',
            'client_id' => $client->id,
            'plan_type' => 'monthly',
            'status' => 'completed',
            'is_recurring' => true,
            'planned_initial_delivery_date' => '2026-11-20',
            'planned_delivery_date' => '2026-11-25',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);
        $plan->users()->attach($this->designer->id, ['task_role' => 'responsible']);

        Artisan::call('plans:auto-duplicate');

        Notification::assertSentTo($this->designer, SystemNotification::class, function (SystemNotification $notif) {
            $body = $notif->data['body'] ?? '';

            return str_contains($body, 'عميل التجديد التلقائي')
                && str_contains($body, 'الجمعة 2026-12-25')
                && str_contains($body, 'متبقي')
                && !str_contains($body, '{deadline}');
        });
    }

    public function test_preview_endpoint_supports_time_scenarios_and_shift_note(): void
    {
        $this->actingAs($this->manager);

        $tpl = NotificationTemplate::where('key', 'quick_task_created')->firstOrFail();

        // 1. Overdue scenario without shift note
        $overdueResp = $this->postJson('/api/settings/notification-templates/preview', [
            'key' => 'quick_task_created',
            'template_body' => $tpl->default_body,
            'title_template' => $tpl->default_title,
            'custom_data' => [
                'deadline' => 'الأحد 2026-12-13 - 07:00 ص',
                'time_remaining' => 'متأخر منذ 3 ساعات 🔴',
                'deadline_status' => 'متأخر 🔴',
                'shift_note' => '',
            ],
        ]);
        $overdueResp->assertOk();
        $this->assertStringContainsString('متأخر 🔴', (string)$overdueResp->json('preview_title'));
        $this->assertStringContainsString('متأخر منذ 3 ساعات 🔴', (string)$overdueResp->json('preview_body'));
        $this->assertStringNotContainsString('{shift_note}', (string)$overdueResp->json('preview_body'));

        // 2. Urgent + shifted scenario
        $shiftedResp = $this->postJson('/api/settings/notification-templates/preview', [
            'key' => 'quick_task_created',
            'template_body' => $tpl->default_body,
            'title_template' => $tpl->default_title,
            'custom_data' => [
                'deadline' => 'الاثنين 2026-12-14 - 06:00 م',
                'time_remaining' => 'متبقي 45 دقيقة ⏳',
                'deadline_status' => 'عاجل - أقل من ساعتين (مشفت) 🔥',
                'shift_note' => '🔄 *مراعاة التشفيت:* تم ترحيل الساعات لمهمة طارئة',
            ],
        ]);
        $shiftedResp->assertOk();
        $this->assertStringContainsString('عاجل - أقل من ساعتين (مشفت) 🔥', (string)$shiftedResp->json('preview_title'));
        $this->assertStringContainsString('مراعاة التشفيت', (string)$shiftedResp->json('preview_body'));
    }
}
