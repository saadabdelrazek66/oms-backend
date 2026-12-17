<?php

namespace App\Modules\Attendance\Services;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Notifications\Notifications\SystemNotification;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AttendancePresenceService
{
    public function __construct(
        protected AttendanceAntiFraudService $antiFraudService,
        protected AttendanceDeviceService $deviceService,
        protected WebAuthnVerificationService $webAuthnService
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

        // Fallback to an active midnight-crossing shift started within the last 24h
        if (!$record) {
            $record = AttendanceRecord::query()
                ->where('user_id', $user->id)
                ->whereNotNull('check_in_at')
                ->whereNull('check_out_at')
                ->where('status', '!=', \App\Modules\Attendance\Enums\AttendanceStatus::INCOMPLETE->value)
                ->where('check_in_at', '>=', $now->copy()->subHours(24))
                ->orderByDesc('check_in_at')
                ->first();
        }

        if (!$record) {
            throw ValidationException::withMessages([
                'attendance' => ['لا توجد جلسة عمل مفتوحة لتحديث النشاط عليها.'],
            ]);
        }

        $policy = AttendancePolicy::current();

        $result = DB::transaction(function () use ($record, $user, $policy, $payload, $now) {
            /** @var AttendanceRecord $locked */
            $locked = AttendanceRecord::query()
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            $onBreak = $locked->breaks()->whereNull('ended_at')->exists();
            $eventType = (string) ($payload['event_type'] ?? 'interval');

            if ($eventType === 'pagehide') {
                if (!empty($payload['device_fingerprint'])) {
                    try {
                        $this->deviceService->verifyActiveSessionDevice(
                            $user,
                            $locked,
                            $policy,
                            $payload['device_fingerprint'],
                            $this->antiFraudService,
                            'إغلاق نافذة المتصفح',
                            $payload['ip'] ?? null,
                            false
                        );
                    } catch (ValidationException) {
                        // Unload beacon must stay non-blocking while recording audit flags
                    }
                }

                $locked->forceFill(['last_heartbeat_at' => $now])->save();

                return [
                    'record' => $locked->fresh(['fraudFlags']),
                    'on_break' => $onBreak,
                    'expired_checks' => 0,
                    'active_pending_check' => null,
                ];
            }

            if (($payload['enforce_device'] ?? false) || !empty($payload['device_fingerprint'])) {
                $this->deviceService->verifyActiveSessionDevice(
                    $user,
                    $locked,
                    $policy,
                    $payload['device_fingerprint'] ?? null,
                    $this->antiFraudService,
                    'نبضة النشاط',
                    $payload['ip'] ?? null,
                    false
                );
            }

            if ($locked->work_type_snapshot === WorkType::ONSITE->value) {
                $lat = isset($payload['lat']) && $payload['lat'] !== '' ? (float) $payload['lat'] : null;
                $lng = isset($payload['lng']) && $payload['lng'] !== '' ? (float) $payload['lng'] : null;
                $accuracy = isset($payload['gps_accuracy_meters']) && $payload['gps_accuracy_meters'] !== ''
                    ? (int) $payload['gps_accuracy_meters']
                    : null;
                $hbIp = $payload['ip'] ?? null;
                $hasGps = $lat !== null && $lng !== null;

                if ($hasGps || $hbIp !== null) {
                    $onsiteCheck = $this->antiFraudService->evaluateMidShiftGeoCheck(
                        $locked,
                        $policy,
                        $hbIp,
                        $lat,
                        $lng,
                        $accuracy,
                        $now,
                        'نبضة النشاط',
                        false
                    );

                    $shouldFlagOutside = false;
                    if ($hasGps && ($onsiteCheck['gps_configured'] || $onsiteCheck['ip_configured']) && !$onsiteCheck['passed']) {
                        $shouldFlagOutside = true;
                    } elseif (!$hasGps && $hbIp !== null && $onsiteCheck['ip_configured'] && !$onsiteCheck['ip_matched']) {
                        $shouldFlagOutside = true;
                    }

                    if ($shouldFlagOutside) {
                        $this->antiFraudService->recordFlag(
                            $locked,
                            FraudFlagType::MID_SHIFT_OUTSIDE_OFFICE,
                            'high',
                            'تم رصد خروج الموظف عن شبكة المقر أو نطاقه الجغرافي أثناء نبضة النشاط.',
                            [
                                'action' => 'نبضة النشاط',
                                'client_ip' => $hbIp,
                                'lat' => $lat,
                                'lng' => $lng,
                                'distance_meters' => $onsiteCheck['distance_meters'],
                            ]
                        );
                    }
                }
            }

            // Guard against sub-15-second replay bursts and clamp max single-gap credit to 30m
            $secondsSinceLast = $locked->last_heartbeat_at
                ? max(0, (int) $locked->last_heartbeat_at->diffInSeconds($now))
                : 9999;

            $deltaMinutes = 0;
            if ($locked->last_heartbeat_at && $secondsSinceLast >= 15) {
                $deltaMinutes = min(30, max(0, (int) $locked->last_heartbeat_at->diffInMinutes($now)));
            }

            $isActive = (bool) ($payload['is_active'] ?? true);

            if ($onBreak) {
                $locked->forceFill(['last_heartbeat_at' => $now])->save();
            } else {
                // Connected session time is credited without penalizing off-browser apps (Photoshop/Premiere),
                // while last_verified_work_at and last_activity_at only advance on active human signals.
                $updates = [
                    'active_minutes' => (int) $locked->active_minutes + $deltaMinutes,
                    'last_heartbeat_at' => $now,
                ];
                if ($isActive) {
                    $updates['last_activity_at'] = $now;
                    $updates['last_verified_work_at'] = $now;
                }
                $locked->forceFill($updates)->save();
            }

            $expiredCount = $this->expireOverdueChecksForRecord($locked, $now);

            $activePendingCheck = $locked->presenceChecks()
                ->where('status', PresenceCheckStatus::PENDING->value)
                ->where('expires_at', '>=', $now)
                ->latest('dispatched_at')
                ->first();

            return [
                'record' => $locked,
                'on_break' => $onBreak,
                'expired_checks' => $expiredCount,
                'active_pending_check' => $activePendingCheck,
                'is_interval' => true,
            ];
        });

        if (empty($result['is_interval'])) {
            return $result;
        }

        $activePendingCheck = $result['active_pending_check'];
        /** @var AttendanceRecord $lockedRecord */
        $lockedRecord = $result['record'];

        if (!$activePendingCheck && $this->shouldDispatchRandomCheck($lockedRecord, $policy, $now, $result['on_break'])) {
            $activePendingCheck = $this->dispatchPresenceCheck($lockedRecord, $policy, $now);
        }

        return [
            'record' => $lockedRecord->fresh(['fraudFlags']),
            'on_break' => $result['on_break'],
            'expired_checks' => $result['expired_checks'],
            'active_pending_check' => $activePendingCheck,
        ];
    }

    /**
     * Server-driven cron sweep: expire overdue checks on open shifts and randomly
     * dispatch live presence pings + WebSocket push notifications for open remote shifts.
     *
     * @return array{expired_checks: int, dispatched_checks: int}
     */
    public function dispatchDueRemotePresenceChecks(?Carbon $at = null): array
    {
        $now = $at ? $at->copy() : now();
        $policy = AttendancePolicy::current();

        $openRecords = AttendanceRecord::query()
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->where('status', '!=', AttendanceStatus::INCOMPLETE->value)
            ->with(['user', 'breaks'])
            ->get();

        $expiredTotal = 0;
        $dispatchedTotal = 0;

        foreach ($openRecords as $record) {
            $expiredTotal += $this->expireOverdueChecksForRecord($record, $now);

            $onBreak = $record->breaks->contains(fn ($b) => $b->ended_at === null);
            $hasPending = $record->presenceChecks()
                ->where('status', PresenceCheckStatus::PENDING->value)
                ->where('expires_at', '>=', $now)
                ->exists();

            if (!$hasPending && $this->shouldDispatchRandomCheck($record, $policy, $now, $onBreak)) {
                $this->dispatchPresenceCheck($record, $policy, $now);
                $dispatchedTotal++;
            }
        }

        return [
            'expired_checks' => $expiredTotal,
            'dispatched_checks' => $dispatchedTotal,
        ];
    }

    /**
     * Issue a timed presence-verification challenge for an active shift record and push real-time alert.
     */
    public function dispatchPresenceCheck(
        AttendanceRecord $record,
        AttendancePolicy $policy,
        ?Carbon $at = null
    ): AttendancePresenceCheck {
        $now = $at ? $at->copy() : now();
        $timeoutMinutes = max(2, (int) $policy->presence_check_timeout_minutes);

        $check = Cache::lock("att_presence_dispatch:{$record->id}", 10)->block(3, function () use ($record, $now, $timeoutMinutes) {
            return AttendancePresenceCheck::create([
                'attendance_record_id' => $record->id,
                'user_id' => $record->user_id,
                'challenge_code' => $this->generateChallengeCode(6),
                'dispatched_at' => $now,
                'expires_at' => $now->copy()->addMinutes($timeoutMinutes),
                'status' => PresenceCheckStatus::PENDING,
                'failed_attempts' => 0,
            ]);
        });

        try {
            $recipient = $record->relationLoaded('user') ? $record->user : $record->user()->first();
            if ($recipient) {
                $recipient->notify(new SystemNotification([
                    'type' => 'attendance_presence_check',
                    'title' => '🔔 تحقق تواجد عشوائي مباشر',
                    'body' => "يرجى فتح نافذة التحقق وتأكيد تواجدك خلال {$timeoutMinutes} دقائق.",
                    'url' => '/attendance',
                    'icon' => 'shield-check',
                    'store_in_bell' => true,
                    'browser_push' => true,
                    'urgency' => 'critical',
                    'presence_check_id' => $check->id,
                    'expires_at' => $check->expires_at->toIso8601String(),
                ]));
            }
        } catch (\Throwable $e) {
            Log::warning('Presence check notification broadcast failed', [
                'check_id' => $check->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $check;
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

        $submittedCode = isset($payload['challenge_code']) ? strtoupper(trim((string) $payload['challenge_code'])) : '';
        if ($submittedCode === '' || $submittedCode !== strtoupper((string) $check->challenge_code)) {
            $attempts = (int) $check->failed_attempts + 1;
            $maxAttempts = AttendancePresenceCheck::MAX_FAILED_ATTEMPTS;

            if ($attempts >= $maxAttempts) {
                $check->forceFill([
                    'failed_attempts' => $attempts,
                    'status' => PresenceCheckStatus::MISSED,
                ])->save();

                if ($check->attendanceRecord) {
                    $this->recordMissedChecksFlag($check->attendanceRecord);
                }

                throw ValidationException::withMessages([
                    'challenge_code' => ['تم استنفاد جميع المحاولات المسموحة للتحقق وتم تسجيل التنبيه كفائت.'],
                ]);
            }

            $check->forceFill(['failed_attempts' => $attempts])->save();
            $remaining = $maxAttempts - $attempts;

            throw ValidationException::withMessages([
                'challenge_code' => ["رمز التحقق المدخل غير مطابق. المحاولات المتبقية: {$remaining}."],
            ]);
        }

        $policy = AttendancePolicy::current();
        $record = $check->attendanceRecord;

        $sessionDevice = null;
        if ($record && (($payload['enforce_device'] ?? false) || !empty($payload['device_fingerprint']))) {
            $sessionDevice = $this->deviceService->verifyActiveSessionDevice(
                $user,
                $record,
                $policy,
                $payload['device_fingerprint'] ?? null,
                $this->antiFraudService,
                'تأكيد التواجد',
                $payload['ip'] ?? null,
                true
            );
        }

        $requestedWebAuthn = (bool) ($payload['webauthn_verified'] ?? false);
        $hasAssertion = !empty($payload['webauthn_signature'])
            || !empty($payload['webauthn_challenge_id'])
            || !empty($payload['webauthn_client_data_json'])
            || !empty($payload['webauthn_authenticator_data']);

        $requiresWebAuthn = $record && $record->work_type_snapshot === WorkType::REMOTE->value && $policy->require_webauthn_for_remote;
        if ($requiresWebAuthn && !$requestedWebAuthn && !$hasAssertion) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['يتطلب تأكيد التواجد التحقق البيومتري / مفتاح الأمان (WebAuthn).'],
            ]);
        }

        $webauthnVerified = false;
        if ($requiresWebAuthn || $requestedWebAuthn || $hasAssertion) {
            $deviceForWebAuthn = $sessionDevice ?? $record?->device;
            if (!$deviceForWebAuthn) {
                throw ValidationException::withMessages([
                    'webauthn_credential_id' => ['تعذر تحديد الجهاز المربوط للتحقق من مفتاح الأمان.'],
                ]);
            }

            $this->webAuthnService->verifyAssertion($deviceForWebAuthn, $user, [
                'challenge_id' => $payload['webauthn_challenge_id'] ?? null,
                'credential_id' => $payload['webauthn_credential_id'] ?? null,
                'client_data_json' => $payload['webauthn_client_data_json'] ?? null,
                'authenticator_data' => $payload['webauthn_authenticator_data'] ?? null,
                'signature' => $payload['webauthn_signature'] ?? null,
            ]);
            $webauthnVerified = true;
        }

        return DB::transaction(function () use ($check, $record, $now, $webauthnVerified, $payload) {
            /** @var AttendancePresenceCheck $lockedCheck */
            $lockedCheck = AttendancePresenceCheck::query()
                ->whereKey($check->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedCheck->status !== PresenceCheckStatus::PENDING) {
                throw ValidationException::withMessages([
                    'presence_check' => ['تم التعامل مع طلب التحقق هذا مسبقاً.'],
                ]);
            }

            $lockedCheck->forceFill([
                'status' => PresenceCheckStatus::CONFIRMED,
                'responded_at' => $now,
                'webauthn_verified' => $webauthnVerified,
                'response_ip' => $payload['ip'] ?? null,
            ])->save();

            if ($record) {
                $record->forceFill([
                    'last_verified_work_at' => $now,
                ])->save();
            }

            return $lockedCheck->fresh();
        });
    }

    private function generateChallengeCode(int $length = 6): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $maxIndex = strlen($alphabet) - 1;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, $maxIndex)];
        }

        return $code;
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
