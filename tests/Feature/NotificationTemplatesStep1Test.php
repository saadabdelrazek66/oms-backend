<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\NotificationTemplate;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Services\NotificationDeadlineFormatter;
use App\Services\NotificationTemplateService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificationTemplatesStep1Test extends TestCase
{
    use DatabaseTransactions;

    private NotificationDeadlineFormatter $formatter;
    private NotificationTemplateService $tplService;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        $this->formatter = app(NotificationDeadlineFormatter::class);
        $this->tplService = app(NotificationTemplateService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_formatter_produces_accurate_remaining_urgent_overdue_and_null_outputs(): void
    {
        $now = Carbon::parse('2026-12-13 10:00:00');

        // 1. Null deadline
        $empty = $this->formatter->forDeadline(null, ['now' => $now]);
        $this->assertSame('غير محدد', $empty['deadline']);
        $this->assertSame('بدون موعد ⚪', $empty['deadline_status']);
        $this->assertSame('', $empty['shift_note']);

        // 2. Comfortable margin (1 day + 2 hours)
        $safe = $this->formatter->forDeadline('2026-12-14 12:00:00', ['now' => $now]);
        $this->assertSame('الاثنين 2026-12-14 - 12:00 م', $safe['deadline']);
        $this->assertSame('متبقي 1 يوم و 2 ساعة ⏳', $safe['time_remaining']);
        $this->assertSame('ضمن الموعد 🟢', $safe['deadline_status']);

        // 3. Urgent (< 2 hours left)
        $urgent = $this->formatter->forDeadline('2026-12-13 11:30:00', ['now' => $now]);
        $this->assertSame('متبقي 1 ساعة و 30 دقيقة ⏳', $urgent['time_remaining']);
        $this->assertSame('عاجل - أقل من ساعتين 🔥', $urgent['deadline_status']);

        // 4. Overdue (45 minutes past)
        $overdue = $this->formatter->forDeadline('2026-12-13 09:15:00', ['now' => $now]);
        $this->assertSame('متأخر منذ 45 دقيقة 🔴', $overdue['time_remaining']);
        $this->assertSame('متأخر 🔴', $overdue['deadline_status']);

        // 5. Date-only deadline without time uses end-of-day
        $dateOnly = $this->formatter->forDeadline('2026-12-13', ['now' => $now]);
        $this->assertSame('الأحد 2026-12-13 (نهاية اليوم)', $dateOnly['deadline']);
        $this->assertSame('ضمن الموعد 🟢', $dateOnly['deadline_status']);

        // 6. Completed on-time vs completed late
        $doneEarly = $this->formatter->forDeadline('2026-12-13 18:00:00', [
            'now' => $now,
            'completed_at' => '2026-12-13 16:00:00',
        ]);
        $this->assertSame('تم التسليم في الموعد ✅', $doneEarly['time_remaining']);

        $doneLate = $this->formatter->forDeadline('2026-12-13 12:00:00', [
            'now' => $now,
            'completed_at' => '2026-12-13 14:15:00',
        ]);
        $this->assertSame('تم التسليم متأخراً بـ 2 ساعة و 15 دقيقة ⚠️', $doneLate['time_remaining']);
    }

    public function test_formatter_honors_workload_shifting_via_effective_deadline_resolver(): void
    {
        $employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        // Raw deadline was Dec 12 16:00, shifted to Dec 14 18:00
        TaskWorkloadAllocation::create([
            'user_id' => $employee->id,
            'allocatable_type' => 'task',
            'allocatable_id' => 9912,
            'work_date' => '2026-12-14',
            'allocated_hours' => 3.0,
            'is_shifted' => true,
            'shift_source' => 'auto',
            'shifted_from_date' => '2026-12-12',
            'shift_reason' => 'تم ترحيل الساعات لمهمة طارئة',
        ]);

        $now = Carbon::parse('2026-12-13 10:00:00');
        $res = $this->formatter->forDeadline('2026-12-12 16:00:00', [
            'source_type' => 'task',
            'source_id' => 9912,
            'user' => $employee,
            'is_displaced' => true,
            'now' => $now,
        ]);

        $this->assertSame('الاثنين 2026-12-14 - 06:00 م', $res['deadline']);
        $this->assertSame('ضمن الموعد (مُرحّل بالتشفيت) 🔄', $res['deadline_status']);
        $this->assertStringContainsString('ترحيل الساعات لمهمة طارئة', $res['shift_note']);
        $this->assertSame('متبقي 1 يوم و 8 ساعات ⏳', $res['time_remaining']);
    }

    public function test_template_service_injects_sent_at_and_collapses_empty_shift_note_spacing(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-13 14:30:00'));

        NotificationTemplate::updateOrCreate(
            ['key' => 'step1_time_test_tpl'],
            [
                'group' => 'projects',
                'name_ar' => 'قالب اختبار الوقت',
                'description_ar' => 'اختبار الحقن التلقائي',
                'channel' => 'system',
                'default_title' => 'تذكير {task_title}',
                'title_template' => 'تذكير {task_title}',
                'default_body' => "المهمة: {task_title}\nالوقت: {deadline}\n\n{shift_note}\n\nتم الإرسال: {sent_at}",
                'template_body' => "المهمة: {task_title}\nالوقت: {deadline}\n\n{shift_note}\n\nتم الإرسال: {sent_at}",
                'available_placeholders' => [],
                'required_placeholders' => ['{task_title}'],
                'is_enabled' => true,
                'sort_order' => 99,
            ]
        );

        $rendered = $this->tplService->render('step1_time_test_tpl', [
            'task_title' => 'تصميم بوست',
            'deadline' => 'الأحد 2026-12-13 - 06:00 م',
            'shift_note' => '',
        ], false);

        $this->assertSame("المهمة: تصميم بوست\nالوقت: الأحد 2026-12-13 - 06:00 م\n\nتم الإرسال: 2026-12-13 02:30 م", $rendered);
    }
}
