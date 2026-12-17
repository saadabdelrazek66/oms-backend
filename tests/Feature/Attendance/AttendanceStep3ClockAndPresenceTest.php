<?php

namespace Tests\Feature\Attendance;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendanceFraudFlag;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Services\AttendanceAntiFraudService;
use App\Modules\Attendance\Services\AttendanceClockService;
use App\Modules\Attendance\Services\AttendancePresenceService;
use App\Modules\Attendance\Services\WebAuthnVerificationService;
use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Modules\Leaves\Enums\LeaveDeductionSource;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Models\LeaveType;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep3ClockAndPresenceTest extends TestCase
{
    use DatabaseTransactions;

    private AttendanceClockService $clockService;
    private AttendancePresenceService $presenceService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clockService = app(AttendanceClockService::class);
        $this->presenceService = app(AttendancePresenceService::class);
    }

    private function createLeaveType(): LeaveType
    {
        return LeaveType::create([
            'name' => 'إجازة اعتيادية اختبارية',
            'code' => 'ATT_TEST_' . uniqid(),
            'default_annual_days' => 21,
            'is_paid' => true,
            'deduction_source' => LeaveDeductionSource::INDEPENDENT,
            'allow_half_day' => true,
            'is_active' => true,
        ]);
    }

    public function test_full_day_approved_leave_blocks_check_in_and_half_day_shifts_start(): void
    {
        $leaveType = $this->createLeaveType();
        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'allowed_office_ips' => ['10.10.10.5'],
            'onsite_verification_mode' => OnsiteVerificationMode::IP_ONLY,
            'grace_minutes' => 15,
        ])->save();

        // User 1: Full day approved leave on Monday 2026-12-07
        $userOnLeave = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::ONSITE,
            'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'sunday'],
        ]);

        LeaveRequest::create([
            'request_number' => 'LVR-ATT-1-' . uniqid(),
            'user_id' => $userOnLeave->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-07',
            'is_half_day' => false,
            'working_days_count' => 1,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'طلب إجازة اختباري',
        ]);

        $day = Carbon::parse('2026-12-07 09:05:00');
        $context = $this->clockService->getDayContext($userOnLeave, $day);
        $this->assertFalse($context['can_check_in']);
        $this->assertNotNull($context['approved_leave']);

        try {
            $this->clockService->checkIn($userOnLeave, [
                'device_fingerprint' => 'fp-leave-user',
                'ip' => '10.10.10.5',
            ], $day);
            $this->fail('Expected ValidationException on full-day approved leave.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('leave', $e->errors());
        }

        // User 2: Morning half-day approved leave -> 09:00 shift shifts +4 hours to 13:00
        $halfDayUser = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::ONSITE,
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
            'daily_work_hours' => 8,
            'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'sunday'],
        ]);

        $halfLeave = LeaveRequest::create([
            'request_number' => 'LVR-ATT-2-' . uniqid(),
            'user_id' => $halfDayUser->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-07',
            'is_half_day' => true,
            'half_day_period' => HalfDayPeriod::MORNING,
            'working_days_count' => 0.5,
            'calendar_days_count' => 1,
            'status' => LeaveRequestStatus::APPROVED,
            'reason' => 'طلب إجازة اختباري',
        ]);

        $result = $this->clockService->checkIn($halfDayUser, [
            'device_fingerprint' => 'fp-halfday-user',
            'ip' => '10.10.10.5',
        ], Carbon::parse('2026-12-07 13:05:00'));

        $this->assertSame(AttendanceStatus::HALF_DAY_LEAVE, $result['record']->status);
        $this->assertSame(0, $result['record']->late_minutes);
        $this->assertSame($halfLeave->id, $result['record']->leave_request_id);
    }

    public function test_onsite_check_in_breaks_and_check_out_calculate_worked_minutes_and_holidays(): void
    {
        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'allowed_office_ips' => ['172.16.0.10'],
            'onsite_verification_mode' => OnsiteVerificationMode::IP_ONLY,
            'grace_minutes' => 15,
        ])->save();

        $user = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::ONSITE,
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
            'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'sunday'],
        ]);

        // Outside IP rejected
        try {
            $this->clockService->checkIn($user, [
                'device_fingerprint' => 'fp-onsite-1',
                'ip' => '8.8.8.8',
            ], Carbon::parse('2026-12-08 09:30:00'));
            $this->fail('Expected ValidationException for external IP.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('location', $e->errors());
        }

        // Check in 30 mins after 09:00 (>15m grace) -> LATE 30m
        $res = $this->clockService->checkIn($user, [
            'device_fingerprint' => 'fp-onsite-1',
            'ip' => '172.16.0.10',
        ], Carbon::parse('2026-12-08 09:30:00'));

        $this->assertSame(AttendanceStatus::LATE, $res['record']->status);
        $this->assertSame(30, $res['record']->late_minutes);

        // Break 1: 20 minutes closed explicitly
        $this->clockService->startBreak($user, 'غداء', Carbon::parse('2026-12-08 13:00:00'));
        $this->clockService->endBreak($user, Carbon::parse('2026-12-08 13:20:00'));

        // Break 2: 10 minutes left open and auto-closed at check-out (15:30 -> 360 gross - 30 break = 330 worked)
        $this->clockService->startBreak($user, 'صلاة', Carbon::parse('2026-12-08 15:20:00'));
        $checkedOut = $this->clockService->checkOut($user, ['ip' => '172.16.0.10'], Carbon::parse('2026-12-08 15:30:00'));

        $this->assertSame(30, $checkedOut->break_minutes);
        $this->assertSame(330, $checkedOut->worked_minutes);

        // Holiday check: public holiday suppresses late minutes even at 11:00
        LeaveHoliday::create([
            'name' => 'عطلة تجريبية',
            'holiday_date' => '2026-12-09',
            'year' => 2026,
            'is_recurring' => false,
        ]);

        $holidayCheckIn = $this->clockService->checkIn($user, [
            'device_fingerprint' => 'fp-onsite-1',
            'ip' => '172.16.0.10',
        ], Carbon::parse('2026-12-09 11:00:00'));

        $this->assertSame(0, $holidayCheckIn['record']->late_minutes);
        $this->assertSame(AttendanceStatus::PRESENT, $holidayCheckIn['record']->status);
    }

    public function test_remote_webauthn_heartbeats_without_idle_penalties_and_presence_checks(): void
    {
        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'require_webauthn_for_remote' => true,
            'idle_threshold_minutes' => 10,
            'remote_presence_checks_enabled' => false,
            'presence_check_timeout_minutes' => 5,
        ])->save();

        $remoteUser = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
            'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'sunday'],
        ]);

        // Bind real ECDSA P-256 keypair onto approved remote device
        $ec = $this->createEcKeyPair();
        AttendanceDevice::create([
            'user_id' => $remoteUser->id,
            'device_fingerprint' => 'fp-remote-1',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
            'webauthn_credential_id' => 'cred-xyz-001',
            'webauthn_public_key' => $ec['pem'],
            'webauthn_public_key_alg' => -7,
            'webauthn_sign_count' => 0,
        ]);

        // Blocked if WebAuthn required and missing
        try {
            $this->clockService->checkIn($remoteUser, [
                'device_fingerprint' => 'fp-remote-1',
                'ip' => '156.200.10.2',
                'webauthn_verified' => false,
            ], Carbon::parse('2026-12-06 09:05:00'));
            $this->fail('Expected ValidationException when WebAuthn required.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('webauthn_verified', $e->errors());
        }

        // Check in with cryptographic WebAuthn assertion
        $checkInAssertion = $this->buildSignedAssertion($remoteUser, 'fp-remote-1', 'cred-xyz-001', $ec['key'], 1);
        $res = $this->clockService->checkIn($remoteUser, array_merge([
            'device_fingerprint' => 'fp-remote-1',
            'ip' => '156.200.10.2',
        ], $checkInAssertion), Carbon::parse('2026-12-06 09:05:00'));

        $record = $res['record'];
        $this->assertTrue($record->webauthn_verified);

        // Active heartbeat +25 minutes
        $hb1 = $this->presenceService->recordHeartbeat($remoteUser, [
            'is_active' => true,
            'idle_seconds' => 10,
        ], Carbon::parse('2026-12-06 09:30:00'));
        $this->assertSame(25, $hb1['record']->active_minutes);

        // Background heartbeat (+25 min working in external apps, e.g. Photoshop/Premiere) -> counts connected session, zero idle/penalty
        $hb2 = $this->presenceService->recordHeartbeat($remoteUser, [
            'is_active' => false,
            'idle_seconds' => 1500,
        ], Carbon::parse('2026-12-06 09:55:00'));
        $this->assertSame(50, $hb2['record']->active_minutes);
        $this->assertSame(0, $hb2['record']->idle_minutes);
        $this->assertSame(100, (int) $hb2['record']->verification_score);
        $this->assertFalse(
            $hb2['record']->fraudFlags->contains('flag_type', FraudFlagType::IDLE_TIMEOUT)
        );

        // Dispatch presence check & confirm before 5-min expiry
        $check1 = $this->presenceService->dispatchPresenceCheck(
            $record,
            $policy,
            Carbon::parse('2026-12-06 10:00:00')
        );
        $presenceAssertion = $this->buildSignedAssertion($remoteUser, 'fp-remote-1', 'cred-xyz-001', $ec['key'], 2);
        $confirmed = $this->presenceService->respondToPresenceCheck($remoteUser, $check1, array_merge([
            'challenge_code' => $check1->challenge_code,
            'ip' => '156.200.10.2',
        ], $presenceAssertion), Carbon::parse('2026-12-06 10:03:00'));
        $this->assertSame(PresenceCheckStatus::CONFIRMED, $confirmed->status);

        // Dispatch 2nd presence check & let it expire -> MISSED + MISSED_PRESENCE_CHECKS flag
        $check2 = $this->presenceService->dispatchPresenceCheck(
            $record,
            $policy,
            Carbon::parse('2026-12-06 11:00:00')
        );
        $hb3 = $this->presenceService->recordHeartbeat($remoteUser, [
            'is_active' => true,
            'idle_seconds' => 0,
        ], Carbon::parse('2026-12-06 11:10:00'));

        $this->assertSame(1, $hb3['expired_checks']);
        $this->assertSame(PresenceCheckStatus::MISSED, $check2->fresh()->status);
        $this->assertTrue(
            $hb3['record']->fraudFlags->contains('flag_type', FraudFlagType::MISSED_PRESENCE_CHECKS)
        );
        $this->assertLessThan(100, $hb3['record']->verification_score);
    }

    public function test_legacy_idle_timeout_flags_carry_zero_penalty_and_are_excluded_from_reviews(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $employee = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
            'work_start_time' => '09:00',
            'work_end_time' => '17:00',
            'working_days' => ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'],
        ]);

        $ec = $this->createEcKeyPair();
        AttendanceDevice::create([
            'user_id' => $employee->id,
            'device_fingerprint' => 'fp-legacy-idle-1',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
            'webauthn_credential_id' => 'cred-legacy-idle-1',
            'webauthn_public_key' => $ec['pem'],
            'webauthn_public_key_alg' => -7,
            'webauthn_sign_count' => 0,
        ]);

        $res = $this->clockService->checkIn($employee, array_merge([
            'device_fingerprint' => 'fp-legacy-idle-1',
            'ip' => '156.200.10.9',
        ], $this->buildSignedAssertion($employee, 'fp-legacy-idle-1', 'cred-legacy-idle-1', $ec['key'], 1)), Carbon::today()->setTime(9, 0));

        $record = $res['record'];
        $record->forceFill(['idle_minutes' => 40, 'verification_score' => 85])->save();

        AttendanceFraudFlag::create([
            'attendance_record_id' => $record->id,
            'user_id' => $employee->id,
            'flag_type' => FraudFlagType::IDLE_TIMEOUT,
            'severity' => 'medium',
            'description' => 'Legacy historical idle flag',
            'meta' => ['idle_minutes' => 40],
            'is_resolved' => false,
        ]);

        $recalculated = app(AttendanceAntiFraudService::class)->recalculateVerificationScore($record->fresh());
        $this->assertSame(100, $recalculated);
        $this->assertSame(100, (int) $record->fresh()->verification_score);

        Sanctum::actingAs($manager);

        $summaryRes = $this->getJson('/api/attendance/reviews/summary')
            ->assertOk()
            ->json('data');
        $this->assertSame(0, (int) ($summaryRes['unresolved_flags_count'] ?? -1));

        $flagsRes = $this->getJson('/api/attendance/fraud-flags?is_resolved=false')
            ->assertOk()
            ->json('data.data');
        $this->assertCount(0, $flagsRes);

        $liveRes = $this->getJson('/api/attendance/team/live')
            ->assertOk()
            ->json('data.roster');
        $empEntry = collect($liveRes)->firstWhere('user.id', $employee->id);
        $this->assertNotNull($empEntry);
        $this->assertSame(0, (int) $empEntry['record']['idle_minutes']);
        $this->assertSame(0, (int) $empEntry['unresolved_flags_count']);
    }

    private function createEcKeyPair(): array
    {
        $cnf = getenv('OPENSSL_CONF') ?: 'C:/xampp/php/extras/ssl/openssl.cnf';
        $config = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        if (file_exists($cnf)) {
            $config['config'] = $cnf;
        }
        $key = openssl_pkey_new($config);
        $pem = openssl_pkey_get_details($key)['key'];
        return ['key' => $key, 'pem' => $pem];
    }

    private function buildSignedAssertion(User $user, string $fingerprint, string $credId, mixed $privateKey, int $signCount): array
    {
        $challengeData = app(WebAuthnVerificationService::class)->issueChallenge($user, 'assertion', 'localhost', $fingerprint);
        $clientDataRaw = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challengeData['challenge'],
            'origin' => 'http://localhost',
        ]);
        $authDataRaw = hash('sha256', 'localhost', true) . "\x01" . pack('N', $signCount);
        $signedBytes = $authDataRaw . hash('sha256', $clientDataRaw, true);
        openssl_sign($signedBytes, $signatureRaw, $privateKey, OPENSSL_ALGO_SHA256);

        return [
            'webauthn_verified' => true,
            'webauthn_challenge_id' => $challengeData['challenge_id'],
            'webauthn_credential_id' => $credId,
            'webauthn_client_data_json' => WebAuthnVerificationService::base64UrlEncode($clientDataRaw),
            'webauthn_authenticator_data' => WebAuthnVerificationService::base64UrlEncode($authDataRaw),
            'webauthn_signature' => WebAuthnVerificationService::base64UrlEncode($signatureRaw),
        ];
    }
}
