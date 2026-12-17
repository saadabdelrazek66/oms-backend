<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\RegularizationStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceMaintenanceService;
use App\Modules\Notifications\Notifications\SystemNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceCheckoutStep3Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AttendancePermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_employee_regularization_auto_approves_within_monthly_allowance_then_routes_to_manager(): void
    {
        Notification::fake();

        Carbon::setTestNow(Carbon::parse('2026-12-13 09:30:00'));

        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'monthly_forgot_checkout_allowance' => 2,
        ])->save();

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_type' => WorkType::ONSITE,
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
            'daily_work_hours' => 8,
        ]);

        // Pre-seed 1 used allowance in same month
        AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-02',
            'check_in_at' => Carbon::parse('2026-12-02 09:00:00'),
            'check_out_at' => Carbon::parse('2026-12-02 17:00:00'),
            'worked_minutes' => 480,
            'status' => AttendanceStatus::PRESENT,
            'regularization_status' => RegularizationStatus::AUTO_EXCUSED,
        ]);

        // Second incomplete shift -> still within allowance (1 used < 2), reasonable time (17:10) -> auto-approved!
        $rec2 = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-10',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-10 09:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);

        Sanctum::actingAs($emp);
        AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'fp-reg-checkout-01',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);

        $res2 = $this->withHeader('X-Device-Fingerprint', 'fp-reg-checkout-01')
            ->postJson("/api/attendance/records/{$rec2->id}/regularize", [
                'requested_check_out_at' => '2026-12-10 17:10:00',
                'regularization_reason' => 'كنت أعمل على تصميم فوتوشوب وغادرت بعد الإغلاق',
            ])->assertOk();

        $res2->assertJsonPath('data.auto_approved', true)
            ->assertJsonPath('data.record.status', AttendanceStatus::PRESENT->value)
            ->assertJsonPath('data.record.worked_minutes', 490)
            ->assertJsonPath('data.record.regularization_status', RegularizationStatus::AUTO_EXCUSED->value);

        Notification::assertSentTo($emp, SystemNotification::class);

        // Third incomplete shift -> allowance exhausted (2/2) -> routes to PENDING Manager review!
        $rec3 = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-12',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-12 09:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);

        $res3 = $this->withHeader('X-Device-Fingerprint', 'fp-reg-checkout-01')
            ->postJson("/api/attendance/records/{$rec3->id}/regularize", [
                'requested_check_out_at' => '2026-12-12 17:05:00',
                'regularization_reason' => 'نسيان تسجيل الانصراف بعد انتهاء الاجتماع',
            ])->assertOk();

        $res3->assertJsonPath('data.auto_approved', false)
            ->assertJsonPath('data.record.status', AttendanceStatus::INCOMPLETE->value)
            ->assertJsonPath('data.record.regularization_status', RegularizationStatus::PENDING->value);

        Notification::assertSentTo($manager, SystemNotification::class);
    }

    public function test_unverified_overtime_request_requires_manager_review_even_with_allowance(): void
    {
        Notification::fake();

        Carbon::setTestNow(Carbon::parse('2026-12-13 09:30:00'));

        $policy = AttendancePolicy::current();
        $policy->forceFill(['monthly_forgot_checkout_allowance' => 5])->save();

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $emp = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'work_start_time' => '09:00:00',
            'work_end_time' => '17:00:00',
        ]);

        $rec = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-12',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-12 09:00:00'),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);

        Sanctum::actingAs($emp);
        AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'fp-reg-checkout-02',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);

        // Requesting 22:00 (5h overtime) with no verified work past 17:00 -> routes to PENDING manager review
        $res = $this->withHeader('X-Device-Fingerprint', 'fp-reg-checkout-02')
            ->postJson("/api/attendance/records/{$rec->id}/regularize", [
                'requested_check_out_at' => '2026-12-12 22:00:00',
                'regularization_reason' => 'عملت وقتاً إضافياً حتى العاشرة مساءً',
            ])->assertOk();

        $res->assertJsonPath('data.auto_approved', false)
            ->assertJsonPath('data.record.regularization_status', RegularizationStatus::PENDING->value);

        Notification::assertSentTo($manager, SystemNotification::class);
    }

    public function test_regularization_validation_pagehide_heartbeat_and_sweep_notifications(): void
    {
        Notification::fake();

        Carbon::setTestNow(Carbon::parse('2026-12-13 18:00:00'));

        $emp = User::factory()->create(['role' => Role::EMPLOYEE]);
        $otherEmp = User::factory()->create(['role' => Role::EMPLOYEE]);

        $openToday = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-13',
            'check_in_at' => Carbon::parse('2026-12-13 09:00:00'),
            'status' => AttendanceStatus::PRESENT,
        ]);

        // Pagehide heartbeat updates last_heartbeat_at without inflating idle_minutes
        Sanctum::actingAs($emp);
        AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'fp-reg-checkout-03',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);
        $this->withHeader('X-Device-Fingerprint', 'fp-reg-checkout-03')
            ->postJson('/api/attendance/heartbeat', [
                'event_type' => 'pagehide',
                'is_active' => true,
                'idle_seconds' => 0,
            ])->assertOk();
        $this->assertNotNull($openToday->fresh()->last_heartbeat_at);
        $this->assertSame(0, (int) $openToday->fresh()->idle_minutes);

        // Cannot regularize another user's record
        Sanctum::actingAs($otherEmp);
        $this->postJson("/api/attendance/records/{$openToday->id}/regularize", [
            'requested_check_out_at' => '2026-12-13 17:00:00',
            'regularization_reason' => 'محاولة غير مصرح بها',
        ])->assertStatus(422);

        // Auto-close sends notification to employee
        $stale = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-11',
            'expected_start_time' => '09:00:00',
            'expected_end_time' => '17:00:00',
            'check_in_at' => Carbon::parse('2026-12-11 09:00:00'),
            'status' => AttendanceStatus::PRESENT,
        ]);

        app(AttendanceMaintenanceService::class)->closeIncompleteShifts(Carbon::parse('2026-12-12 01:15:00'));
        Notification::assertSentTo($emp, SystemNotification::class);
        $this->assertSame(AttendanceStatus::INCOMPLETE, $stale->fresh()->status);
    }
}
