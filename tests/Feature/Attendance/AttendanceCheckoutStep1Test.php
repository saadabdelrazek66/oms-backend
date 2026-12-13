<?php

namespace Tests\Feature\Attendance;

use App\Enums\Role;
use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\RegularizationStatus;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Services\CatalogCache;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceCheckoutStep1Test extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        CatalogCache::bump(CatalogCache::DOMAIN_ATTENDANCE_POLICY);
        parent::tearDown();
    }

    public function test_new_checkout_regularization_columns_and_casts_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('attendance_policies', [
            'monthly_forgot_checkout_allowance',
            'checkout_reminder_enabled',
            'checkout_reminder_delay_minutes',
        ]));

        $this->assertTrue(Schema::hasColumns('attendance_records', [
            'last_verified_work_at',
            'auto_closed_at',
            'regularization_status',
            'requested_check_out_at',
            'regularization_reason',
            'regularization_submitted_at',
        ]));

        $user = User::factory()->create(['role' => Role::EMPLOYEE]);
        $record = AttendanceRecord::create([
            'user_id' => $user->id,
            'work_date' => '2026-12-13',
            'status' => AttendanceStatus::INCOMPLETE,
            'last_verified_work_at' => Carbon::parse('2026-12-13 16:40:00'),
            'auto_closed_at' => Carbon::parse('2026-12-14 01:15:00'),
            'regularization_status' => RegularizationStatus::PENDING,
            'requested_check_out_at' => Carbon::parse('2026-12-13 17:10:00'),
            'regularization_reason' => 'كنت أعمل على تصميم فوتوشوب وغادرت بعد الإغلاق',
            'regularization_submitted_at' => Carbon::parse('2026-12-14 09:05:00'),
        ]);

        $fresh = $record->fresh();
        $this->assertSame(RegularizationStatus::PENDING, $fresh->regularization_status);
        $this->assertInstanceOf(Carbon::class, $fresh->last_verified_work_at);
        $this->assertInstanceOf(Carbon::class, $fresh->auto_closed_at);
        $this->assertInstanceOf(Carbon::class, $fresh->requested_check_out_at);
        $this->assertInstanceOf(Carbon::class, $fresh->regularization_submitted_at);
    }

    public function test_manager_can_update_checkout_regularization_policy_with_validation(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $policy = AttendancePolicy::current();
        if (empty($policy->allowed_office_ips) && $policy->office_latitude === null) {
            $policy->update(['allowed_office_ips' => ['127.0.0.1']]);
        }

        // Reject out-of-range values
        $this->putJson('/api/attendance/policy', [
            'monthly_forgot_checkout_allowance' => 25,
            'checkout_reminder_delay_minutes' => 2,
        ])->assertStatus(422)
            ->assertJsonValidationErrors([
                'monthly_forgot_checkout_allowance',
                'checkout_reminder_delay_minutes',
            ]);

        // Valid update
        $res = $this->putJson('/api/attendance/policy', [
            'monthly_forgot_checkout_allowance' => 3,
            'checkout_reminder_enabled' => false,
            'checkout_reminder_delay_minutes' => 30,
        ])->assertOk();

        $res->assertJsonPath('data.policy.monthly_forgot_checkout_allowance', 3)
            ->assertJsonPath('data.policy.checkout_reminder_enabled', false)
            ->assertJsonPath('data.policy.checkout_reminder_delay_minutes', 30);

        $current = AttendancePolicy::current();
        $this->assertSame(3, (int) $current->monthly_forgot_checkout_allowance);
        $this->assertFalse((bool) $current->checkout_reminder_enabled);
        $this->assertSame(30, (int) $current->checkout_reminder_delay_minutes);
    }
}
