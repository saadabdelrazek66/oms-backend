<?php

namespace Tests\Feature\Performance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Models\LeaveType;
use App\Modules\Performance\Database\Seeders\PerformanceRuleSeeder;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Enums\PointSourceType;
use App\Modules\Performance\Models\PerformancePointEntry;
use App\Modules\Performance\Services\EffectiveDeadlineResolver;
use App\Modules\Performance\Services\PointEvaluationEngine;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PerformanceStep2EngineTest extends TestCase
{
    use DatabaseTransactions;

    private EffectiveDeadlineResolver $resolver;
    private PointEvaluationEngine $engine;
    private User $employee;
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        $this->seed(PerformanceRuleSeeder::class);

        $this->resolver = app(EffectiveDeadlineResolver::class);
        $this->engine = app(PointEvaluationEngine::class);

        $this->employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Graphic Designer',
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '10:00:00',
            'work_end_time' => '18:00:00',
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'job_title' => 'Operations Manager',
            'work_type' => WorkType::ONSITE,
        ]);
    }

    public function test_timeliness_tiers_grace_period_and_urgent_bonus(): void
    {
        $deadline = Carbon::parse('2026-12-08 16:00:00');
        $resolved = $this->resolver->resolve($deadline, null, 'task', 1001, $this->employee);

        // 1. Early (2 hours before) => +15
        $early = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::TASK,
            1001,
            'completion',
            $resolved,
            Carbon::parse('2026-12-08 14:00:00'),
            'مهمة مبكرة'
        );
        $this->assertSame('delivery_early', $early->rule_code);
        $this->assertSame(15, $early->points);

        // 2. Within 30-min grace + urgent => +10 + +5 = +15
        $grace = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::TASK,
            1002,
            'completion',
            $resolved,
            Carbon::parse('2026-12-08 16:25:00'),
            'مهمة عاجلة',
            ['is_urgent' => true]
        );
        $this->assertSame('delivery_on_time', $grace->rule_code);
        $this->assertSame(10, $grace->points);
        $this->assertSame(15, (int) PerformancePointEntry::where('source_id', 1002)->applied()->sum('points'));

        // 3. Minor late (90 min) => -5
        $minor = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::PLAN_POST,
            1003,
            'delivery',
            $resolved,
            Carbon::parse('2026-12-08 17:30:00'),
            'بوست تأخير بسيط'
        );
        $this->assertSame('delivery_late_minor', $minor->rule_code);
        $this->assertSame(-5, $minor->points);

        // 4. Moderate late (6 working hours: 16:00 Day 1 -> 14:00 Day 2) => -12
        $moderate = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::QUICK_TASK,
            1004,
            'completion',
            $resolved,
            Carbon::parse('2026-12-09 14:00:00'),
            'مهمة سريعة متأخرة'
        );
        $this->assertSame('delivery_late_moderate', $moderate->rule_code);
        $this->assertSame(-12, $moderate->points);

        // 5. Severe late (> 24 working hours: Tue 12/08 16:00 -> Mon 12/14 10:00 across Fri weekend = 34 working hrs) => -20
        $severe = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::TASK,
            1005,
            'completion',
            $resolved,
            Carbon::parse('2026-12-14 10:00:00'),
            'مهمة متأخرة جداً'
        );
        $this->assertSame('delivery_late_severe', $severe->rule_code);
        $this->assertSame(-20, $severe->points);
    }

    public function test_workload_shifting_protects_employee_from_unfair_penalty_and_reverses_prior_penalty(): void
    {
        $rawDeadline = Carbon::parse('2026-12-08 16:00:00');
        $postId = 2001;

        // First evaluated before shifting as moderate late (16:00 Day 1 -> 17:15 Day 2 = 9.25 working hrs -> -12)
        $beforeShiftResolved = $this->resolver->resolve($rawDeadline, null, 'plan_post', $postId, $this->employee);
        $firstEntry = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::PLAN_POST,
            $postId,
            'delivery',
            $beforeShiftResolved,
            Carbon::parse('2026-12-09 17:15:00'),
            'تصميم حملة ديسمبر'
        );
        $this->assertSame('delivery_late_moderate', $firstEntry->rule_code);
        $this->assertSame(-12, $firstEntry->points);

        // WorkloadCascadingService shifts hours to 2026-12-09
        TaskWorkloadAllocation::create([
            'user_id' => $this->employee->id,
            'allocatable_type' => 'plan_post',
            'allocatable_id' => $postId,
            'work_date' => '2026-12-09',
            'allocated_hours' => 3.0,
            'is_shifted' => true,
            'shift_source' => 'auto',
            'shifted_from_date' => '2026-12-08',
            'shift_reason' => 'تم ترحيل 3 ساعة تلقائياً لإفساح المجال للمهمة الطارئة',
        ]);

        // Re-evaluate: employee finished at 17:15 before 18:00 shift end on shifted day => ON TIME (+10), old -20 REVERSED!
        $afterShiftResolved = $this->resolver->resolve(
            $rawDeadline,
            null,
            'plan_post',
            $postId,
            $this->employee,
            true
        );

        $this->assertTrue($afterShiftResolved['is_displaced']);
        $this->assertSame('2026-12-09 18:00:00', $afterShiftResolved['effective_deadline']->format('Y-m-d H:i:s'));

        $secondEntry = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::PLAN_POST,
            $postId,
            'delivery',
            $afterShiftResolved,
            Carbon::parse('2026-12-09 17:15:00'),
            'تصميم حملة ديسمبر'
        );

        $this->assertSame('delivery_on_time', $secondEntry->rule_code);
        $this->assertSame(10, $secondEntry->points);
        $this->assertTrue($secondEntry->is_displaced_snapshot);
        $this->assertStringContainsString('ترحيل 3 ساعة', $secondEntry->reason_ar);

        $firstEntry->refresh();
        $this->assertSame(PointEntryStatus::REVERSED, $firstEntry->status);
        $this->assertSame(10, (int) $this->employee->performancePointEntries()->applied()->sum('points'));
    }

    public function test_approved_full_day_leave_extends_effective_deadline_fairly(): void
    {
        $leaveType = LeaveType::first() ?: LeaveType::create([
            'name' => 'إجازة عارضة',
            'code' => 'casual_perf_' . uniqid(),
            'annual_days' => 7,
            'is_paid' => true,
            'requires_attachment' => false,
            'is_active' => true,
        ]);

        LeaveRequest::create([
            'request_number' => 'LR-PERF-' . uniqid(),
            'user_id' => $this->employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-10',
            'is_half_day' => false,
            'working_days_count' => 1,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'ظرف عائلي',
        ]);

        // Thursday 2026-12-10 is approved leave; Friday is employee weekend -> next working day is Saturday 2026-12-12 18:00!
        $resolved = $this->resolver->resolve(
            Carbon::parse('2026-12-10 17:00:00'),
            null,
            'task',
            3001,
            $this->employee
        );

        $this->assertSame('2026-12-12 18:00:00', $resolved['effective_deadline']->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('إجازة معتمدة', $resolved['shift_notes']);
    }

    public function test_idempotency_manager_waive_and_manual_adjustment_work_cleanly(): void
    {
        $deadline = Carbon::parse('2026-12-08 12:00:00');
        $resolved = $this->resolver->resolve($deadline, null, 'task', 4001, $this->employee);

        $entry = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::TASK,
            4001,
            'completion',
            $resolved,
            Carbon::parse('2026-12-08 15:00:00'),
            'مهمة قابلة للإعفاء'
        );

        // Repeat call is idempotent
        $repeat = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::TASK,
            4001,
            'completion',
            $resolved,
            Carbon::parse('2026-12-08 15:00:00'),
            'مهمة قابلة للإعفاء'
        );
        $this->assertSame($entry->id, $repeat->id);

        // Manager waives the deduction
        $waived = $this->engine->waiveEntry($entry, $this->manager, 'توجيه عميل طارئ خارج السيطرة');
        $this->assertSame(PointEntryStatus::WAIVED, $waived->status);

        // Subsequent automated re-evaluation must NOT overwrite manager's waive decision
        $afterWaive = $this->engine->evaluateTimeliness(
            $this->employee,
            PointSourceType::TASK,
            4001,
            'completion',
            $resolved,
            Carbon::parse('2026-12-08 15:00:00'),
            'مهمة قابلة للإعفاء'
        );
        $this->assertSame($waived->id, $afterWaive->id);
        $this->assertSame(PointEntryStatus::WAIVED, $afterWaive->status);

        // Manual bonus
        $bonus = $this->engine->recordManualAdjustment($this->employee, $this->manager, 25, 'مبادرة مميزة في تسليم الحملة');
        $this->assertSame(25, (int) $this->employee->performancePointEntries()->applied()->sum('points'));
        $this->assertSame($bonus->user_id, $this->employee->id);
    }
}
