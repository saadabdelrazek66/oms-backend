<?php

namespace App\Modules\Attendance\Services;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AttendancePresenceService
{
    public function __construct(
        protected AttendanceAntiFraudService $antiFraudService
    ) {}

    /**
     * Record an active/idle work heartbeat, expire overdue presence checks,
     * and randomly trigger a remote presence ping when eligible.
     *
     * @param  array{is_active?: bool, idle_seconds?: int, ip?: ?string}  $payload
     * @return array{
     *   record: AttendanceRecord,
     *   on_break: bool,
     *   expired_checks: int,
     *   active_pending_check: ?AttendancePresenceCheck
     * }
     */
    public function recordHeartbeat(User $user, array $payload = [], ?Carbon $at = null): array
    {
        $now = $at ? $at->copy() : now();
        $workDate = $now->toDateString();

        $record = AttendanceRecord::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->first();

        if (!$record) {
            throw ValidationException::withMessages([
                'attendance' => ['لا توجد جلسة عمل مفتوحة لتحديث النشاط عليها.'],
            ]);
        }

        $policy = AttendancePolicy::current();
        $onBreak = $record->breaks()->whereNull('ended_at')->exists();

        $deltaMinutes = $record->last_heartbeat_at
            ? min(120, max(0, (int) $record->last_heartbeat_at->diffInMinutes($now)))
            : 0;

        if ($onBreak) {
            $record->forceFill(['last_heartbeat_at' => $now])->save();
        } else {
            $isActive = array_key_exists('is_active', $payload) ? (bool) $payload['is_active'] : true;
            $idleSeconds = max(0, (int) ($payload['idle_seconds'] ?? 0));
            $idleThresholdSeconds = max(60, (int) $policy->idle_threshold_minutes * 60);

            $consideredIdle = !$isActive || $idleSeconds >= $idleThresholdSeconds;

            if ($consideredIdle) {
                $increment = $deltaMinutes > 0
                    ? $deltaMinutes
                    : (int) floor($idleSeconds / 60);
                $newIdleMinutes = (int) $record->idle_minutes + $increment;

                $record->forceFill([
                    'idle_minutes' => $newIdleMinutes,
                    'last_heartbeat_at' => $now,
                ])->save();

                $flagThreshold = max(15, (int) $policy->idle_threshold_minutes * 2);
                if ($newIdleMinutes >= $flagThreshold) {
                    $this->antiFraudService->recordFlag(
                        $record,
                        FraudFlagType::IDLE_TIMEOUT,
                        'medium',
                        "تراكمت فترة خمول قدرها {$newIdleMinutes} دقيقة أثناء الدوام دون نشاط فعلي.",
                        ['idle_minutes' => $newIdleMinutes, 'threshold_minutes' => $flagThreshold]
                    );
                }
            } else {
                $record->forceFill([
                    'active_minutes' => (int) $record->active_minutes + $deltaMinutes,
                    'last_activity_at' => $now,
                    'last_heartbeat_at' => $now,
                ])->save();
            }
        }

        $expiredCount = $this->expireOverdueChecksForRecord($record, $now);

        $activePendingCheck = $record->presenceChecks()
            ->where('status', PresenceCheckStatus::PENDING->value)
            ->where('expires_at', '>=', $now)
            ->latest('dispatched_at')
            ->first();

        if (!$activePendingCheck && $this->shouldDispatchRandomCheck($record, $policy, $now, $onBreak)) {
            $activePendingCheck = $this->dispatchPresenceCheck($record, $policy, $now);
        }

        return [
            'record' => $record->fresh(['fraudFlags']),
            'on_break' => $onBreak,
            'expired_checks' => $expiredCount,
            'active_pending_check' => $activePendingCheck,
        ];
    }

    /**
     * Issue a timed presence-verification challenge for an active shift record.
     */
    public function dispatchPresenceCheck(
        AttendanceRecord $record,
        AttendancePolicy $policy,
        ?Carbon $at = null
    ): AttendancePresenceCheck {
        $now = $at ? $at->copy() : now();
        $timeoutMinutes = max(2, (int) $policy->presence_check_timeout_minutes);

        return AttendancePresenceCheck::create([
            'attendance_record_id' => $record->id,
            'user_id' => $record->user_id,
            'challenge_code' => strtoupper(Str::random(6)),
            'dispatched_at' => $now,
            'expires_at' => $now->copy()->addMinutes($timeoutMinutes),
            'status' => PresenceCheckStatus::PENDING,
        ]);
    }

    /**
     * Confirm an employee's response to a live presence check before its timeout expires.
     *
     * @param  array{challenge_code?: ?string, webauthn_verified?: ?bool, ip?: ?string}  $payload
     */
    public function respondToPresenceCheck(
        User $user,
        AttendancePresenceCheck $check,
        array $payload = [],
        ?Carbon $at = null
    ): AttendancePresenceCheck {
        $now = $at ? $at->copy() : now();

        if ((int) $check->user_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'presence_check' => ['غير مصرح لك بالرد على هذا التحقق.'],
            ]);
        }

        if ($check->status !== PresenceCheckStatus::PENDING) {
            throw ValidationException::withMessages([
                'presence_check' => ['تم التعامل مع طلب التحقق هذا مسبقاً.'],
            ]);
        }

        if ($check->expires_at && $now->gt($check->expires_at)) {
            $check->forceFill(['status' => PresenceCheckStatus::MISSED])->save();
            if ($check->attendanceRecord) {
                $this->recordMissedChecksFlag($check->attendanceRecord);
            }

            throw ValidationException::withMessages([
                'presence_check' => ['انتهت المهلة المحددة لتأكيد التواجد وتم تسجيل التنبيه كفائت.'],
            ]);
        }

        if (!empty($payload['challenge_code'])) {
            $submittedCode = strtoupper(trim((string) $payload['challenge_code']));
            if ($submittedCode !== strtoupper((string) $check->challenge_code)) {
                throw ValidationException::withMessages([
                    'challenge_code' => ['رمز التحقق المدخل غير مطابق.'],
                ]);
            }
        }

        $policy = AttendancePolicy::current();
        $webauthnVerified = (bool) ($payload['webauthn_verified'] ?? false);
        $record = $check->attendanceRecord;

        if ($record && $record->work_type_snapshot === WorkType::REMOTE->value && $policy->require_webauthn_for_remote && !$webauthnVerified) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['يتطلب تأكيد التواجد التحقق البيومتري / مفتاح الأمان (WebAuthn).'],
            ]);
        }

        $check->forceFill([
            'status' => PresenceCheckStatus::CONFIRMED,
            'responded_at' => $now,
            'webauthn_verified' => $webauthnVerified,
            'response_ip' => $payload['ip'] ?? null,
        ])->save();

        return $check->fresh();
    }

    /**
     * Mark expired pending presence checks as MISSED and raise/refresh the anti-fraud flag.
     */
    public function expireOverdueChecksForRecord(AttendanceRecord $record, ?Carbon $at = null): int
    {
        $now = $at ? $at->copy() : now();

        $expiredCount = AttendancePresenceCheck::query()
            ->where('attendance_record_id', $record->id)
            ->where('status', PresenceCheckStatus::PENDING->value)
            ->where('expires_at', '<', $now)
            ->update(['status' => PresenceCheckStatus::MISSED->value]);

        if ($expiredCount > 0) {
            $this->recordMissedChecksFlag($record);
        }

        return $expiredCount;
    }

    private function recordMissedChecksFlag(AttendanceRecord $record): void
    {
        $totalMissed = $record->presenceChecks()
            ->where('status', PresenceCheckStatus::MISSED->value)
            ->count();

        $severity = $totalMissed >= 2 ? 'high' : 'medium';

        $this->antiFraudService->recordFlag(
            $record,
            FraudFlagType::MISSED_PRESENCE_CHECKS,
            $severity,
            "لم يتم الرد على {$totalMissed} من تنبيهات التحقق العشوائية أثناء العمل عن بُعد.",
            ['missed_count' => $totalMissed]
        );
    }

    private function shouldDispatchRandomCheck(
        AttendanceRecord $record,
        AttendancePolicy $policy,
        Carbon $now,
        bool $onBreak
    ): bool {
        if ($onBreak || $record->work_type_snapshot !== WorkType::REMOTE->value) {
            return false;
        }

        if (!$policy->remote_presence_checks_enabled || (int) $policy->remote_presence_checks_count <= 0) {
            return false;
        }

        if (!$record->check_in_at || $record->check_in_at->diffInMinutes($now) < 20) {
            return false;
        }

        $existingCount = $record->presenceChecks()->count();
        if ($existingCount >= (int) $policy->remote_presence_checks_count) {
            return false;
        }

        $lastDispatched = $record->presenceChecks()->latest('dispatched_at')->first();
        if ($lastDispatched && $lastDispatched->dispatched_at->diffInMinutes($now) < 35) {
            return false;
        }

        return random_int(1, 100) <= 20;
    }
}
