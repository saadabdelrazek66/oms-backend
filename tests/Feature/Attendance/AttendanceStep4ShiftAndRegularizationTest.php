<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\RegularizationStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendanceFraudFlag;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceClockService;
use App\Modules\Leaves\Database\Seeders\LeaveTypeSeeder;
use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Models\LeaveType;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep4ShiftAndRegularizationTest extends TestCase
{
    use DatabaseTransactions;

    private AttendanceClockService $clockService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AttendancePermissionSeeder::class);
        $this->seed(LeaveTypeSeeder::class);
        $this->clockService = app(AttendanceClockService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function grantPermissions(User $user, array $codes): void
    {
        $ids = Permission::whereIn('code', $codes)->pluck('id')->all();
        $user->forceFill(['has_custom_permissions' => true])->save();
        $user->permissions()->sync($ids);
    }

    public function test_afternoon_half_day_leave_early_leave_overtime_and_break_allowance_rules(): void
    {
        AttendancePolicy::current()->forceFill([
            'require_device_binding' => false,
            'require_webauthn_for_remote' => false,
            'grace_minutes' => 10,
            'early_leave_grace_minutes' => 10,
            'max_break_minutes_per_day' => 30,
            'overtime_threshold_minutes' => 15,
        ])->save();

        $annualType = LeaveType::where('code', 'ANNUAL')->firstOrFail();

        // 1. Afternoon half-day leave (09:00-17:00 8h -> ends at 13:00): checkout at 11:45 = 75m early leave
        $empAfternoon = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
            'daily_work_hours' => 8,
            'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'sunday'],
        ]);

        LeaveRequest::create([
            'request_number' => 'LVR-STEP4-AFT',
            'user_id' => $empAfternoon->id,
            'leave_type_id' => $annualType->id,
            'start_date' => '2026-12-06',
            'end_date' => '2026-12-06',
            'is_half_day' => true,
            'half_day_period' => HalfDayPeriod::AFTERNOON,
            'working_days_count' => 0.5,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'نصف يوم مسائي',
        ]);

        $this->clockService->checkIn($empAfternoon, [
            'device_fingerprint' => 'step4-aft-fp-1',
            'ip' => '156.200.1.5',
        ], Carbon::parse('2026-12-06 09:00:00'));

        $earlyHalfOut = $this->clockService->checkOut(
            $empAfternoon,
            ['ip' => '156.200.1.5'],
            Carbon::parse('2026-12-06 11:45:00')
        );
        $this->assertSame(75, (int) $earlyHalfOut->early_leave_minutes);
        $this->assertSame(0, (int) $earlyHalfOut->overtime_minutes);

        // 2. Break allowance violation + Overtime calculation + Admin Overtime approval
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $empFull = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
            'daily_work_hours' => 8,
            'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'sunday'],
        ]);

        $this->clockService->checkIn($empFull, [
            'device_fingerprint' => 'step4-full-fp-1',
            'ip' => '156.200.1.6',
        ], Carbon::parse('2026-12-07 09:00:00'));

        $this->clockService->startBreak($empFull, 'استراحة طويلة', Carbon::parse('2026-12-07 12:00:00'));
        $this->clockService->endBreak($empFull, Carbon::parse('2026-12-07 12:45:00'));

        $otOut = $this->clockService->checkOut(
            $empFull,
            ['ip' => '156.200.1.6'],
            Carbon::parse('2026-12-07 18:30:00')
        );

        $this->assertSame(0, (int) $otOut->early_leave_minutes);
        $this->assertSame(90, (int) $otOut->overtime_minutes);
        $this->assertFalse((bool) $otOut->overtime_approved);
        $this->assertTrue($otOut->fraudFlags->contains('flag_type', FraudFlagType::EXCESSIVE_BREAK_TIME));
        $this->assertSame(90, (int) $otOut->verification_score);

        // Manager approves overtime via resolveRecord and monthly report reflects it
        Sanctum::actingAs($manager);
        $this->postJson("/api/attendance/records/{$otOut->id}/resolve", [
            'resolution_type' => 'system_correction',
            'overtime_approved' => true,
            'resolution_notes' => 'اعتماد 90 دقيقة عمل إضافي.',
        ])->assertOk()->assertJsonPath('data.record.overtime_approved', true);

        $reportRes = $this->getJson('/api/attendance/reports/monthly?month=2026-12&user_id=' . $empFull->id)->assertOk();
        $empRow = $reportRes->json('data.employees.0');
        $this->assertSame(90, (int) ($empRow['total_approved_overtime_minutes'] ?? 0));
    }

    public function test_regularization_blocks_auto_approve_when_flagged_or_disappeared_early(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00'));

        AttendancePolicy::current()->forceFill([
            'require_device_binding' => true,
            'monthly_forgot_checkout_allowance' => 5,
        ])->save();

        User::factory()->create(['role' => Role::MANAGER]);
        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
        ]);
        $this->grantPermissions($emp, ['attendance.clock', 'attendance.view_own']);

        AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'reg-hard-fp-01',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);

        // Case A: Record has an unresolved fraud flag -> CANNOT auto-approve even within allowance
        $flaggedRec = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-14',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-14 09:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);
        AttendanceFraudFlag::create([
            'attendance_record_id' => $flaggedRec->id,
            'user_id' => $emp->id,
            'flag_type' => FraudFlagType::OUTSIDE_OFFICE_POLICY,
            'severity' => 'high',
            'description' => 'مخالفة موقع سابقة',
            'is_resolved' => false,
        ]);

        Sanctum::actingAs($emp);
        $resA = $this->withHeader('X-Device-Fingerprint', 'reg-hard-fp-01')
            ->postJson("/api/attendance/records/{$flaggedRec->id}/regularize", [
                'requested_check_out_at' => '2026-12-14 17:00:00',
                'regularization_reason' => 'نسيت تسجيل الانصراف.',
            ])->assertOk();
        $resA->assertJsonPath('data.auto_approved', false)
            ->assertJsonPath('data.record.regularization_status', RegularizationStatus::PENDING->value);

        // Case B: User stopped heartbeat & verified work at 13:00 (4h before end) -> requesting 17:00 routes to PENDING
        $earlyDropRec = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-15',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-15 09:00:00'),
            'last_verified_work_at' => Carbon::parse('2026-12-15 13:00:00'),
            'last_heartbeat_at' => Carbon::parse('2026-12-15 13:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);

        $resB = $this->withHeader('X-Device-Fingerprint', 'reg-hard-fp-01')
            ->postJson("/api/attendance/records/{$earlyDropRec->id}/regularize", [
                'requested_check_out_at' => '2026-12-15 17:00:00',
                'regularization_reason' => 'انتهيت من العمل الساعة الخامسة مساءً.',
            ])->assertOk();
        $resB->assertJsonPath('data.auto_approved', false)
            ->assertJsonPath('data.record.regularization_status', RegularizationStatus::PENDING->value);
    }
}
