<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Enums\RegularizationStatus;
use App\Modules\Attendance\Models\AttendanceBreak;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceCheckoutEvidenceService;
use App\Modules\Attendance\Services\AttendanceClockService;
use App\Modules\Attendance\Services\AttendanceMaintenanceService;
use App\Modules\Attendance\Services\AttendancePresenceService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceCheckoutStep2Test extends TestCase
{
    use DatabaseTransactions;

    private AttendanceClockService $clockService;
    private AttendancePresenceService $presenceService;
    private AttendanceMaintenanceService $maintenanceService;
    private AttendanceCheckoutEvidenceService $evidenceService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AttendancePermissionSeeder::class);
        $this->clockService = app(AttendanceClockService::class);
        $this->presenceService = app(AttendancePresenceService::class);
        $this->maintenanceService = app(AttendanceMaintenanceService::class);
        $this->evidenceService = app(AttendanceCheckoutEvidenceService::class);
    }

    public function test_overnight_shift_past_midnight_can_heartbeat_and_checkout_cleanly(): void
    {
        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '17:00:00',
            'work_end_time' => '01:00:00',
            'daily_work_hours' => 8,
        ]);

        $record = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-12',
            'work_type_snapshot' => WorkType::REMOTE->value,
            'expected_start_time' => '17:00:00',
            'expected_end_time' => '01:00:00',
            'check_in_at' => Carbon::parse('2026-12-12 17:00:00'),
            'status' => AttendanceStatus::PRESENT,
        ]);

        $afterMidnight = Carbon::parse('2026-12-13 01:30:00');

        // Day context recognizes the active previous-day overnight shift and prevents duplicate check-in
        $context = $this->clockService->getDayContext($emp, $afterMidnight);
        $this->assertFalse($context['can_check_in']);
        $this->assertTrue($context['is_overnight_open_shift']);
        $this->assertSame($record->id, $context['record']->id);

        // Heartbeat works past midnight
        $hb = $this->presenceService->recordHeartbeat($emp, ['is_active' => true, 'idle_seconds' => 0], $afterMidnight->copy()->subMinutes(15));
        $this->assertSame($record->id, $hb['record']->id);

        // Checkout works past midnight and calculates exact worked minutes (8.5h = 510m)
        $closed = $this->clockService->checkOut($emp, ['ip' => '10.0.0.5'], $afterMidnight);
        $this->assertSame(510, (int) $closed->worked_minutes);
        $this->assertSame($afterMidnight->toDateTimeString(), $closed->check_out_at->toDateTimeString());
    }

    public function test_evidence_service_does_not_penalize_off_browser_designers_or_unattended_devices(): void
    {
        $designer = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
        ]);

        // Case A: Designer opened OMS at 09:00, worked in Photoshop all day (tab mouse froze at 09:05),
        // answered presence check at 16:40, and laptop stayed open until 03:00 unattended.
        $rec = AttendanceRecord::create([
            'user_id' => $designer->id,
            'work_date' => '2026-12-10',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-10 09:00:00'),
            'last_activity_at' => Carbon::parse('2026-12-10 09:05:00'),
            'last_heartbeat_at' => Carbon::parse('2026-12-11 03:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);

        AttendancePresenceCheck::create([
            'attendance_record_id' => $rec->id,
            'user_id' => $designer->id,
            'challenge_code' => 'ABC123',
            'dispatched_at' => Carbon::parse('2026-12-10 16:38:00'),
            'expires_at' => Carbon::parse('2026-12-10 16:48:00'),
            'responded_at' => Carbon::parse('2026-12-10 16:40:00'),
            'status' => PresenceCheckStatus::CONFIRMED,
        ]);

        $evidence = $this->evidenceService->buildEvidenceSummary($rec);
        $this->assertSame('expected_shift_end', $evidence['suggested_source']);
        $this->assertSame('2026-12-10T17:00', $evidence['suggested_check_out_at']);
        $this->assertSame('2026-12-10T16:40', $evidence['last_verified_work_at']);
        $this->assertSame('2026-12-11T03:00', $evidence['last_heartbeat_at']);

        // Case B: Verified work continued past 17:00 (answered presence check at 18:30)
        AttendancePresenceCheck::create([
            'attendance_record_id' => $rec->id,
            'user_id' => $designer->id,
            'challenge_code' => 'OT1830',
            'dispatched_at' => Carbon::parse('2026-12-10 18:25:00'),
            'expires_at' => Carbon::parse('2026-12-10 18:35:00'),
            'responded_at' => Carbon::parse('2026-12-10 18:30:00'),
            'status' => PresenceCheckStatus::CONFIRMED,
        ]);

        $evidenceOt = $this->evidenceService->buildEvidenceSummary($rec->fresh());
        $this->assertSame('last_verified_work', $evidenceOt['suggested_source']);
        $this->assertSame('2026-12-10T18:30', $evidenceOt['suggested_check_out_at']);
    }

    public function test_smart_sweep_closes_afternoon_forgotten_shift_and_open_breaks(): void
    {
        $policy = AttendancePolicy::current();
        $policy->forceFill(['auto_close_incomplete_after_hours' => 16])->save();

        $emp = User::factory()->create(['role' => Role::EMPLOYEE]);

        // Started at 12:00 PM, shift end 17:00 -> at 01:15 AM next day only 13.25h passed (<16h),
        // yet expected_end (17:00) + 6h = 23:00 has passed, so smart sweep closes it cleanly!
        $rec = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-11',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-11 12:00:00'),
            'status' => AttendanceStatus::LATE,
            'late_minutes' => 180,
        ]);

        $openBreak = AttendanceBreak::create([
            'attendance_record_id' => $rec->id,
            'user_id' => $emp->id,
            'started_at' => Carbon::parse('2026-12-11 14:00:00'),
            'duration_minutes' => 0,
        ]);

        $sweepAt = Carbon::parse('2026-12-12 01:15:00');
        $res = $this->maintenanceService->closeIncompleteShifts($sweepAt);

        $this->assertContains($rec->id, $res['record_ids']);
        $fresh = $rec->fresh();
        $this->assertSame(AttendanceStatus::INCOMPLETE, $fresh->status);
        $this->assertNotNull($fresh->auto_closed_at);
        $this->assertNotNull($openBreak->fresh()->ended_at);
        $this->assertSame(180, (int) $openBreak->fresh()->duration_minutes);
    }

    public function test_admin_resolve_preserves_target_status_and_handles_excused_half_day_and_evidence(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'daily_work_hours' => 8,
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
        ]);

        $recManual = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-08',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-08 09:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
            'regularization_status' => RegularizationStatus::PENDING,
            'requested_check_out_at' => Carbon::parse('2026-12-08 17:15:00'),
            'regularization_reason' => 'عمل على فوتوشوب',
        ]);

        $recHalf = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-09',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-09 09:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);

        Sanctum::actingAs($manager);

        // Incomplete queue attaches checkout_evidence
        $listRes = $this->getJson('/api/attendance/team/records?only_incomplete=1')->assertOk();
        $found = collect($listRes->json('data.data'))->firstWhere('id', $recManual->id);
        $this->assertNotNull($found);
        $this->assertSame('employee_request', $found['checkout_evidence']['suggested_source']);
        $this->assertSame('2026-12-08T17:15', $found['checkout_evidence']['suggested_check_out_at']);

        // Manual checkout preserves PRESENT status (not wiped by fresh()) and approves pending regularization
        $this->postJson("/api/attendance/records/{$recManual->id}/resolve", [
            'resolution_type' => 'manual_checkout',
            'check_out_at' => '2026-12-08 17:15:00',
            'resolution_notes' => 'تمت المراجعة والاعتماد',
        ])->assertOk()
            ->assertJsonPath('data.record.status', AttendanceStatus::PRESENT->value)
            ->assertJsonPath('data.record.worked_minutes', 495)
            ->assertJsonPath('data.record.regularization_status', RegularizationStatus::APPROVED->value);

        // Excused half-day automatically resolves status to HALF_DAY_LEAVE and sets 240 worked_minutes
        $this->postJson("/api/attendance/records/{$recHalf->id}/resolve", [
            'resolution_type' => 'excused_half_day',
            'resolution_notes' => 'انصراف بعذر منتصف اليوم',
        ])->assertOk()
            ->assertJsonPath('data.record.status', AttendanceStatus::HALF_DAY_LEAVE->value)
            ->assertJsonPath('data.record.worked_minutes', 240);
    }
}
