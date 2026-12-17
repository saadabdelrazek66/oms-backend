<?php

namespace Tests\Feature\Attendance;

use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendancePresenceService;
use App\Modules\Notifications\Notifications\SystemNotification;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep3PresenceIntegrityTest extends TestCase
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

    private function grantPermissions(User $user, array $codes): void
    {
        $ids = Permission::whereIn('code', $codes)->pluck('id')->all();
        $user->forceFill(['has_custom_permissions' => true])->save();
        $user->permissions()->sync($ids);
    }

    public function test_presence_check_hides_challenge_code_renders_svg_pushes_notification_and_enforces_max_attempts(): void
    {
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00'));

        AttendancePolicy::current()->forceFill([
            'require_device_binding' => true,
            'require_webauthn_for_remote' => false,
            'presence_check_timeout_minutes' => 10,
        ])->save();

        $emp = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
        ]);
        $this->grantPermissions($emp, ['attendance.clock', 'attendance.view_own']);

        $device = AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'pres-sec-fp-01',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);

        $record = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-17',
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => Carbon::parse('2026-12-17 09:00:00'),
            'device_id' => $device->id,
            'last_heartbeat_at' => Carbon::parse('2026-12-17 09:50:00'),
            'status' => AttendanceStatus::PRESENT,
        ]);

        $presenceService = app(AttendancePresenceService::class);
        $check = $presenceService->dispatchPresenceCheck($record, AttendancePolicy::current());

        // Real-time push notification dispatched WITHOUT plaintext challenge code
        Notification::assertSentTo($emp, SystemNotification::class, function (SystemNotification $n) use ($check) {
            return ($n->data['type'] ?? '') === 'attendance_presence_check'
                && (int) ($n->data['presence_check_id'] ?? 0) === (int) $check->id
                && !array_key_exists('challenge_code', $n->data)
                && !str_contains((string) ($n->data['body'] ?? ''), $check->challenge_code);
        });

        // Employee endpoints return SVG image URI and NEVER expose plaintext challenge_code
        Sanctum::actingAs($emp);
        $statusRes = $this->getJson('/api/attendance/my-status')->assertOk();
        $pendingJson = $statusRes->json('data.pending_presence_check');

        $this->assertNotNull($pendingJson);
        $this->assertArrayNotHasKey('challenge_code', $pendingJson);
        $this->assertSame(AttendancePresenceCheck::MAX_FAILED_ATTEMPTS, $pendingJson['max_attempts']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', (string) $pendingJson['challenge_svg_data_uri']);

        $svgDecoded = base64_decode(substr($pendingJson['challenge_svg_data_uri'], strlen('data:image/svg+xml;base64,')));
        $this->assertStringContainsString('<svg', (string) $svgDecoded);

        $hbRes = $this->withHeader('X-Device-Fingerprint', 'pres-sec-fp-01')
            ->postJson('/api/attendance/heartbeat', ['is_active' => true, 'idle_seconds' => 0])
            ->assertOk();
        $hbCheck = $hbRes->json('data.active_pending_check');
        $this->assertNotNull($hbCheck);
        $this->assertArrayNotHasKey('challenge_code', $hbCheck);

        // 4 wrong attempts decrement attempts remaining; 5th marks check MISSED & raises flag
        for ($i = 1; $i <= 4; $i++) {
            $this->withHeader('X-Device-Fingerprint', 'pres-sec-fp-01')
                ->postJson("/api/attendance/presence-checks/{$check->id}/respond", [
                    'challenge_code' => 'BAD00' . $i,
                ])->assertStatus(422)->assertJsonValidationErrors(['challenge_code']);
            $this->assertSame($i, (int) $check->fresh()->failed_attempts);
            $this->assertSame(PresenceCheckStatus::PENDING, $check->fresh()->status);
        }

        // 5th failed attempt locks out check cleanly
        $this->withHeader('X-Device-Fingerprint', 'pres-sec-fp-01')
            ->postJson("/api/attendance/presence-checks/{$check->id}/respond", [
                'challenge_code' => 'BAD005',
            ])->assertStatus(422)->assertJsonValidationErrors(['challenge_code']);

        $locked = $check->fresh();
        $this->assertSame(5, (int) $locked->failed_attempts);
        $this->assertSame(PresenceCheckStatus::MISSED, $locked->status);
        $this->assertTrue(
            $record->fresh(['fraudFlags'])->fraudFlags->contains('flag_type', FraudFlagType::MISSED_PRESENCE_CHECKS)
        );

        // Subsequent attempt even with real code is blocked
        $this->withHeader('X-Device-Fingerprint', 'pres-sec-fp-01')
            ->postJson("/api/attendance/presence-checks/{$check->id}/respond", [
                'challenge_code' => $check->challenge_code,
            ])->assertStatus(422)->assertJsonValidationErrors(['presence_check']);
    }

    public function test_scheduled_server_command_expires_overdue_checks_without_client_heartbeat(): void
    {
        Notification::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-17 12:00:00'));

        $emp = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
        ]);

        $record = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-17',
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => Carbon::parse('2026-12-17 09:00:00'),
            'status' => AttendanceStatus::PRESENT,
        ]);

        $overdueCheck = AttendancePresenceCheck::create([
            'attendance_record_id' => $record->id,
            'user_id' => $emp->id,
            'challenge_code' => 'EXP991',
            'dispatched_at' => Carbon::parse('2026-12-17 11:30:00'),
            'expires_at' => Carbon::parse('2026-12-17 11:40:00'),
            'status' => PresenceCheckStatus::PENDING,
        ]);

        $exitCode = Artisan::call('attendance:dispatch-presence', ['--scheduled' => true]);
        $this->assertSame(0, $exitCode);

        $this->assertSame(PresenceCheckStatus::MISSED, $overdueCheck->fresh()->status);
        $this->assertTrue(
            $record->fresh(['fraudFlags'])->fraudFlags->contains('flag_type', FraudFlagType::MISSED_PRESENCE_CHECKS)
        );
    }

    public function test_heartbeat_integrity_debounce_30m_cap_and_honest_verified_work_timestamp(): void
    {
        AttendancePolicy::current()->forceFill([
            'require_device_binding' => false,
            'remote_presence_checks_enabled' => false,
        ])->save();

        $emp = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
        ]);

        $startAt = Carbon::parse('2026-12-17 09:00:00');
        $record = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => '2026-12-17',
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => $startAt,
            'last_heartbeat_at' => $startAt,
            'last_activity_at' => $startAt,
            'last_verified_work_at' => $startAt,
            'active_minutes' => 0,
            'status' => AttendanceStatus::PRESENT,
        ]);

        $presenceService = app(AttendancePresenceService::class);

        // Inactive heartbeat 120 minutes later: gap capped at 30 minutes max AND does NOT forge last_verified_work_at
        $inactiveTime = Carbon::parse('2026-12-17 11:00:00');
        $res1 = $presenceService->recordHeartbeat($emp, [
            'is_active' => false,
            'idle_seconds' => 3600,
        ], $inactiveTime);

        $this->assertSame(30, (int) $res1['record']->active_minutes);
        $this->assertSame($startAt->toDateTimeString(), $res1['record']->last_verified_work_at->toDateTimeString());
        $this->assertSame($inactiveTime->toDateTimeString(), $res1['record']->last_heartbeat_at->toDateTimeString());

        // Active heartbeat 20 minutes later: adds +20m (total 50) AND updates last_verified_work_at
        $activeTime = Carbon::parse('2026-12-17 11:20:00');
        $res2 = $presenceService->recordHeartbeat($emp, [
            'is_active' => true,
            'idle_seconds' => 2,
        ], $activeTime);

        $this->assertSame(50, (int) $res2['record']->active_minutes);
        $this->assertSame($activeTime->toDateTimeString(), $res2['record']->last_verified_work_at->toDateTimeString());

        // Immediate replay burst (+5 seconds) debounced cleanly
        $resBurst = $presenceService->recordHeartbeat($emp, [
            'is_active' => true,
            'idle_seconds' => 0,
        ], $activeTime->copy()->addSeconds(5));
        $this->assertSame(50, (int) $resBurst['record']->active_minutes);
    }
}
