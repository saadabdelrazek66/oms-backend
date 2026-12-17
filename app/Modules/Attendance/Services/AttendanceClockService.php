<?php

namespace App\Modules\Attendance\Services;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Enums\RegularizationStatus;
use App\Modules\Attendance\Models\AttendanceBreak;
use App\Modules\Attendance\Models\AttendanceMonthLock;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Services\LeaveCalculatorService;
use App\Modules\Notifications\Notifications\SystemNotification;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class AttendanceClockService
{
    public function __construct(
        protected AttendanceGeoIpService $geoIpService,
        protected AttendanceDeviceService $deviceService,
        protected AttendanceAntiFraudService $antiFraudService,
        protected AttendancePresenceService $presenceService,
        protected AttendanceCheckoutEvidenceService $evidenceService,
        protected LeaveCalculatorService $leaveCalculatorService,
        protected WebAuthnVerificationService $webAuthnService
    ) {}

    /**
     * Build the employee's attendance context for a specific date (schedule, holiday, approved leave, active record).
     *
     * @return array<string, mixed>
     */
    public function getDayContext(User $user, ?Carbon $date = null): array
    {
        $now = $date ? $date->copy() : now();
        $workDate = $now->toDateString();

        $policy = AttendancePolicy::current();
        $schedule = $user->getEffectiveSchedule();
        $isWorkingDay = $user->isWorkingDay($now);

        $holidays = $this->leaveCalculatorService->resolveHolidaysInRange($now->copy()->startOfDay(), $now->copy()->startOfDay());
        $holidayName = $holidays[$workDate] ?? null;

        $approvedLeave = $this->findApprovedLeaveForDate($user->id, $workDate);

        $record = AttendanceRecord::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->with([
                'device:id,device_label,status,platform',
                'breaks' => fn ($q) => $q->orderBy('started_at'),
                'presenceChecks' => fn ($q) => $q->orderByDesc('dispatched_at'),
                'fraudFlags' => fn ($q) => $q->orderByDesc('created_at'),
                'leaveRequest.leaveType:id,name',
            ])
            ->first();

        $activeShiftRecord = $record;
        if ((!$activeShiftRecord || !$activeShiftRecord->check_in_at || $activeShiftRecord->check_out_at)) {
            $overnightOpen = AttendanceRecord::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', '<', $workDate)
                ->whereNotNull('check_in_at')
                ->whereNull('check_out_at')
                ->where('status', '!=', AttendanceStatus::INCOMPLETE->value)
                ->where('check_in_at', '>=', $now->copy()->subHours(24))
                ->with([
                    'device:id,device_label,status,platform',
                    'breaks' => fn ($q) => $q->orderBy('started_at'),
                    'presenceChecks' => fn ($q) => $q->orderByDesc('dispatched_at'),
                    'fraudFlags' => fn ($q) => $q->orderByDesc('created_at'),
                    'leaveRequest.leaveType:id,name',
                ])
                ->orderByDesc('check_in_at')
                ->first();

            if ($overnightOpen) {
                $activeShiftRecord = $overnightOpen;
            }
        }

        if ($activeShiftRecord && $activeShiftRecord->check_in_at && !$activeShiftRecord->check_out_at) {
            $this->presenceService->expireOverdueChecksForRecord($activeShiftRecord);
            $activeShiftRecord->refresh();
        }

        $activeBreak = $activeShiftRecord?->breaks?->firstWhere('ended_at', null);
        $pendingCheck = $activeShiftRecord?->presenceChecks?->first(
            fn ($check) => $check->status === PresenceCheckStatus::PENDING && $check->expires_at && $check->expires_at->gte(now())
        );

        $pendingIncompleteRecords = AttendanceRecord::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', '<', $workDate)
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->whereNull('resolved_at')
            ->where(function ($q) {
                $q->where('status', AttendanceStatus::INCOMPLETE->value)
                    ->orWhere(function ($sub) {
                        $sub->whereNull('check_out_at');
                    });
            })
            ->whereDate('work_date', '>=', $now->copy()->subDays(14)->toDateString())
            ->orderByDesc('work_date')
            ->get([
                'id',
                'work_date',
                'expected_start_time',
                'expected_end_time',
                'check_in_at',
                'last_heartbeat_at',
                'last_verified_work_at',
                'status',
                'regularization_status',
                'requested_check_out_at',
                'regularization_reason',
                'regularization_submitted_at',
            ]);

        [$expectedStart, $expectedEnd] = $this->resolveShiftTimes($user);

        $workType = $user->work_type instanceof WorkType
            ? $user->work_type->value
            : (string) ($user->work_type ?: WorkType::ONSITE->value);

        $canCheckIn = true;
        $blockReason = null;

        if ($approvedLeave && !$approvedLeave->is_half_day) {
            $canCheckIn = false;
            $blockReason = 'أنت في إجازة رسمية معتمدة اليوم، ولا يلزم تسجيل حضور.';
        } elseif ($activeShiftRecord && $activeShiftRecord->check_in_at && !$activeShiftRecord->check_out_at && $record?->id !== $activeShiftRecord->id) {
            $canCheckIn = false;
            $blockReason = 'لديك جلسة عمل مفتوحة من الشيفت السابق، يرجى تسجيل الانصراف أولاً.';
        } elseif ($record && $record->check_in_at) {
            $canCheckIn = false;
            $blockReason = $record->check_out_at
                ? 'تم تسجيل حضور وانصراف اليوم بالكامل.'
                : 'أنت مسجل حضور حالياً ولم تسجل الانصراف بعد.';
        }

        $monthlyAllowance = max(0, (int) ($policy->monthly_forgot_checkout_allowance ?? 2));
        $usedAllowance = $this->getMonthlyAllowanceUsage($user->id, $now);

        return [
            'work_date' => $workDate,
            'work_type' => $workType,
            'expected_start_time' => $expectedStart,
            'expected_end_time' => $expectedEnd,
            'is_working_day' => $isWorkingDay,
            'schedule_source' => $schedule['source'],
            'holiday_name' => $holidayName,
            'approved_leave' => $approvedLeave ? [
                'id' => $approvedLeave->id,
                'request_number' => $approvedLeave->request_number,
                'leave_type_name' => $approvedLeave->leaveType?->name,
                'is_half_day' => (bool) $approvedLeave->is_half_day,
                'half_day_period' => $approvedLeave->half_day_period?->value,
                'half_day_label' => $approvedLeave->half_day_period?->labelAr(),
            ] : null,
            'policy' => [
                'office_name' => $policy->office_name,
                'onsite_verification_mode' => $policy->onsite_verification_mode instanceof \BackedEnum
                    ? $policy->onsite_verification_mode->value
                    : $policy->onsite_verification_mode,
                'require_device_binding' => (bool) $policy->require_device_binding,
                'require_webauthn_for_remote' => (bool) $policy->require_webauthn_for_remote,
                'heartbeat_interval_seconds' => (int) $policy->heartbeat_interval_seconds,
                'idle_threshold_minutes' => (int) $policy->idle_threshold_minutes,
                'remote_presence_checks_enabled' => (bool) $policy->remote_presence_checks_enabled,
                'grace_minutes' => (int) $policy->grace_minutes,
                'early_leave_grace_minutes' => (int) ($policy->early_leave_grace_minutes ?? 10),
                'max_break_minutes_per_day' => (int) ($policy->max_break_minutes_per_day ?? 60),
                'overtime_threshold_minutes' => (int) ($policy->overtime_threshold_minutes ?? 15),
                'monthly_forgot_checkout_allowance' => $monthlyAllowance,
                'checkout_reminder_enabled' => (bool) ($policy->checkout_reminder_enabled ?? true),
                'checkout_reminder_delay_minutes' => (int) ($policy->checkout_reminder_delay_minutes ?? 20),
            ],
            'forgot_checkout_allowance_used' => $usedAllowance,
            'forgot_checkout_allowance_remaining' => max(0, $monthlyAllowance - $usedAllowance),
            'can_check_in' => $canCheckIn,
            'check_in_block_reason' => $blockReason,
            'record' => $activeShiftRecord,
            'is_overnight_open_shift' => (bool) ($activeShiftRecord && $record?->id !== $activeShiftRecord->id),
            'active_break' => $activeBreak,
            'pending_presence_check' => $pendingCheck,
            'pending_incomplete_records' => $pendingIncompleteRecords,
        ];
    }

    /**
     * Perform an anti-fraud verified clock-in for the employee.
     *
     * @param  array{
     *   device_fingerprint: string,
     *   device_label?: ?string,
     *   user_agent?: ?string,
     *   platform?: ?string,
     *   ip?: ?string,
     *   lat?: ?float,
     *   lng?: ?float,
     *   gps_accuracy_meters?: ?int,
     *   webauthn_verified?: ?bool,
     *   webauthn_credential_id?: ?string
     * }  $payload
     * @return array{record: AttendanceRecord, flags: array, device: \App\Modules\Attendance\Models\AttendanceDevice}
     */
    public function checkIn(User $user, array $payload, ?Carbon $at = null): array
    {
        $now = $at ? $at->copy() : now();
        $workDate = $now->toDateString();
        AttendanceMonthLock::assertUnlockedForDate($workDate, $user->id);

        $policy = AttendancePolicy::current();

        $approvedLeave = $this->findApprovedLeaveForDate($user->id, $workDate);
        if ($approvedLeave && !$approvedLeave->is_half_day) {
            throw ValidationException::withMessages([
                'leave' => ['أنت في إجازة رسمية معتمدة اليوم، ولا يمكن تسجيل الحضور أثناء الإجازة الكاملة.'],
            ]);
        }

        $existingRecord = AttendanceRecord::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate)
            ->first();

        if ($existingRecord && $existingRecord->check_in_at) {
            throw ValidationException::withMessages([
                'check_in' => ['تم تسجيل حضورك لهذا اليوم مسبقاً.'],
            ]);
        }

        // Resolve device OUTSIDE the check-in transaction so a pending new device persists for manager approval
        $deviceResolution = $this->deviceService->resolveDeviceForUser(
            $user,
            $policy,
            (string) ($payload['device_fingerprint'] ?? ''),
            [
                'device_label' => $payload['device_label'] ?? null,
                'user_agent' => $payload['user_agent'] ?? null,
                'platform' => $payload['platform'] ?? null,
                'ip' => $payload['ip'] ?? null,
                'webauthn_credential_id' => $payload['webauthn_credential_id'] ?? null,
            ]
        );

        if (!$deviceResolution['allowed']) {
            throw ValidationException::withMessages([
                'device_fingerprint' => [$deviceResolution['rejection_reason'] ?? 'الجهاز غير معتمد لتسجيل الحضور.'],
            ]);
        }

        $workType = $user->work_type instanceof WorkType
            ? $user->work_type->value
            : (string) ($user->work_type ?: WorkType::ONSITE->value);

        $requestedWebAuthn = (bool) ($payload['webauthn_verified'] ?? false);
        $hasAssertion = !empty($payload['webauthn_signature'])
            || !empty($payload['webauthn_challenge_id'])
            || !empty($payload['webauthn_client_data_json'])
            || !empty($payload['webauthn_authenticator_data']);

        if ($workType === WorkType::REMOTE->value && $policy->require_webauthn_for_remote && !$requestedWebAuthn && !$hasAssertion) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['سياسة العمل عن بُعد تتطلب التحقق بالبصمة أو مفتاح الأمان (WebAuthn) لتسجيل الحضور.'],
            ]);
        }

        $webauthnVerified = false;
        if (($workType === WorkType::REMOTE->value && $policy->require_webauthn_for_remote) || $requestedWebAuthn || $hasAssertion) {
            $this->webAuthnService->verifyAssertion($deviceResolution['device'], $user, [
                'challenge_id' => $payload['webauthn_challenge_id'] ?? null,
                'credential_id' => $payload['webauthn_credential_id'] ?? null,
                'client_data_json' => $payload['webauthn_client_data_json'] ?? null,
                'authenticator_data' => $payload['webauthn_authenticator_data'] ?? null,
                'signature' => $payload['webauthn_signature'] ?? null,
            ]);
            $webauthnVerified = true;
        }

        $lat = isset($payload['lat']) && $payload['lat'] !== '' ? (float) $payload['lat'] : null;
        $lng = isset($payload['lng']) && $payload['lng'] !== '' ? (float) $payload['lng'] : null;
        $accuracy = isset($payload['gps_accuracy_meters']) && $payload['gps_accuracy_meters'] !== ''
            ? (int) $payload['gps_accuracy_meters']
            : null;
        $ip = $payload['ip'] ?? null;

        $onsiteResult = null;
        $verificationMethod = $webauthnVerified ? 'remote_webauthn+device' : 'remote_device';
        $distanceMeters = null;

        if ($workType === WorkType::ONSITE->value) {
            $onsiteResult = $this->geoIpService->verifyOnsite($policy, $ip, $lat, $lng, $accuracy);
            if (!$onsiteResult['passed']) {
                throw ValidationException::withMessages([
                    'location' => [$onsiteResult['failure_reason'] ?? 'تعذر التحقق من تواجدك داخل مقر الشركة أو شبكتها.'],
                ]);
            }
            $verificationMethod = $onsiteResult['verification_method'];
            $distanceMeters = $onsiteResult['distance_meters'];
        }

        [$expectedStart, $expectedEnd] = $this->resolveShiftTimes($user);
        $lateMinutes = $this->computeLateMinutes(
            $user,
            $workDate,
            $expectedStart,
            $now,
            (int) $policy->grace_minutes,
            $approvedLeave
        );

        $status = match (true) {
            $approvedLeave && $approvedLeave->is_half_day => AttendanceStatus::HALF_DAY_LEAVE,
            $lateMinutes > 0 => AttendanceStatus::LATE,
            default => AttendanceStatus::PRESENT,
        };

        return DB::transaction(function () use (
            $user,
            $workDate,
            $workType,
            $expectedStart,
            $expectedEnd,
            $now,
            $deviceResolution,
            $ip,
            $lat,
            $lng,
            $accuracy,
            $distanceMeters,
            $verificationMethod,
            $webauthnVerified,
            $lateMinutes,
            $status,
            $approvedLeave,
            $policy,
            $onsiteResult
        ) {
            $lockedExisting = AttendanceRecord::query()
                ->where('user_id', $user->id)
                ->whereDate('work_date', $workDate)
                ->lockForUpdate()
                ->first();

            if ($lockedExisting && $lockedExisting->check_in_at) {
                throw ValidationException::withMessages([
                    'check_in' => ['تم تسجيل حضورك لهذا اليوم مسبقاً.'],
                ]);
            }

            $attributes = [
                'user_id' => $user->id,
                'work_date' => $workDate,
                'work_type_snapshot' => $workType,
                'expected_start_time' => $expectedStart,
                'expected_end_time' => $expectedEnd,
                'check_in_at' => $now,
                'device_id' => $deviceResolution['device']->id,
                'check_in_ip' => $ip,
                'check_in_lat' => $lat,
                'check_in_lng' => $lng,
                'gps_accuracy_meters' => $accuracy,
                'distance_from_office_meters' => $distanceMeters,
                'check_in_location_id' => $onsiteResult['location_id'] ?? null,
                'verification_method' => $verificationMethod,
                'webauthn_verified' => $webauthnVerified,
                'last_heartbeat_at' => $now,
                'last_activity_at' => $now,
                'late_minutes' => $lateMinutes,
                'early_leave_minutes' => 0,
                'overtime_minutes' => 0,
                'overtime_approved' => false,
                'verification_score' => 100,
                'status' => $status,
                'leave_request_id' => $approvedLeave?->id,
            ];

            if ($lockedExisting) {
                $lockedExisting->forceFill($attributes)->save();
                $record = $lockedExisting;
            } else {
                $record = AttendanceRecord::create($attributes);
            }

            $flags = $this->antiFraudService->evaluateCheckInAnomalies($record, $policy, [
                'colliding_users' => $deviceResolution['colliding_users'],
                'onsite_result' => $onsiteResult,
                'device' => $deviceResolution['device'],
            ]);

            return [
                'record' => $record->fresh(['device', 'checkInLocation:id,name', 'checkOutLocation:id,name', 'breaks', 'presenceChecks', 'fraudFlags']),
                'flags' => $flags,
                'device' => $deviceResolution['device'],
            ];
        });
    }

    /**
     * Start an explicit break period during an active shift.
     */
    public function startBreak(User $user, ?string $notes = null, ?Carbon $at = null, array $deviceContext = []): AttendanceBreak
    {
        $now = $at ? $at->copy() : now();
        $record = $this->requireActiveOpenRecord($user->id, $now);

        if (($deviceContext['enforce_device'] ?? false) || !empty($deviceContext['device_fingerprint'])) {
            $this->deviceService->verifyActiveSessionDevice(
                $user,
                $record,
                AttendancePolicy::current(),
                $deviceContext['device_fingerprint'] ?? null,
                $this->antiFraudService,
                'بدء الاستراحة',
                $deviceContext['ip'] ?? null,
                true
            );
        }

        $openBreak = $record->breaks()->whereNull('ended_at')->first();
        if ($openBreak) {
            throw ValidationException::withMessages([
                'break' => ['لديك استراحة مفتوحة بالفعل لم يتم إنهاؤها بعد.'],
            ]);
        }

        $break = AttendanceBreak::create([
            'attendance_record_id' => $record->id,
            'user_id' => $user->id,
            'started_at' => $now,
            'duration_minutes' => 0,
            'notes' => $notes,
        ]);

        $record->forceFill(['last_verified_work_at' => $now])->save();

        return $break;
    }

    /**
     * End the active break and update cumulative break_minutes on the shift record.
     */
    public function endBreak(User $user, ?Carbon $at = null, array $deviceContext = []): AttendanceBreak
    {
        $now = $at ? $at->copy() : now();
        $record = $this->requireActiveOpenRecord($user->id, $now);

        if (($deviceContext['enforce_device'] ?? false) || !empty($deviceContext['device_fingerprint'])) {
            $this->deviceService->verifyActiveSessionDevice(
                $user,
                $record,
                AttendancePolicy::current(),
                $deviceContext['device_fingerprint'] ?? null,
                $this->antiFraudService,
                'إنهاء الاستراحة',
                $deviceContext['ip'] ?? null,
                true
            );
        }

        $openBreak = $record->breaks()->whereNull('ended_at')->latest('started_at')->first();
        if (!$openBreak) {
            throw ValidationException::withMessages([
                'break' => ['لا توجد استراحة نشطة لإنهائها حالياً.'],
            ]);
        }

        return DB::transaction(function () use ($record, $openBreak, $now) {
            $minutes = max(0, (int) $openBreak->started_at->diffInMinutes($now));
            $openBreak->forceFill([
                'ended_at' => $now,
                'duration_minutes' => $minutes,
            ])->save();

            $totalBreakMinutes = (int) $record->breaks()->sum('duration_minutes');
            $record->forceFill([
                'break_minutes' => $totalBreakMinutes,
                'last_verified_work_at' => $now,
            ])->save();

            $this->enforceBreakAllowance($record, $totalBreakMinutes, AttendancePolicy::current());

            return $openBreak->fresh();
        });
    }

    /**
     * Clock out from today's active shift (including overnight sessions crossing midnight),
     * auto-closing open breaks and finalizing net worked minutes.
     */
    public function checkOut(User $user, array $payload = [], ?Carbon $at = null): AttendanceRecord
    {
        $now = $at ? $at->copy() : now();
        $record = $this->requireActiveOpenRecord($user->id, $now);
        $policy = AttendancePolicy::current();

        $checkOutDevice = null;
        if (($payload['enforce_device'] ?? false) || !empty($payload['device_fingerprint'])) {
            $checkOutDevice = $this->deviceService->verifyActiveSessionDevice(
                $user,
                $record,
                $policy,
                $payload['device_fingerprint'] ?? null,
                $this->antiFraudService,
                'تسجيل الانصراف',
                $payload['ip'] ?? $record->check_out_ip,
                true
            );
        }

        $lat = isset($payload['lat']) && $payload['lat'] !== '' ? (float) $payload['lat'] : null;
        $lng = isset($payload['lng']) && $payload['lng'] !== '' ? (float) $payload['lng'] : null;
        $accuracy = isset($payload['gps_accuracy_meters']) && $payload['gps_accuracy_meters'] !== ''
            ? (int) $payload['gps_accuracy_meters']
            : null;
        $ip = $payload['ip'] ?? $record->check_out_ip;

        $checkoutGeoAttributes = [
            'check_out_lat' => $lat,
            'check_out_lng' => $lng,
            'check_out_gps_accuracy_meters' => $accuracy,
        ];

        if ($record->work_type_snapshot === WorkType::ONSITE->value) {
            $onsiteCheckout = $this->antiFraudService->evaluateMidShiftGeoCheck(
                $record,
                $policy,
                $ip,
                $lat,
                $lng,
                $accuracy,
                $now,
                'تسجيل الانصراف',
                true
            );

            $checkoutGeoAttributes['check_out_distance_meters'] = $onsiteCheckout['distance_meters'] ?? null;
            $checkoutGeoAttributes['check_out_location_id'] = $onsiteCheckout['location_id'] ?? null;

            if ($policy->enforce_onsite_location_on_checkout
                && ($onsiteCheckout['ip_configured'] || $onsiteCheckout['gps_configured'])
                && !$onsiteCheckout['passed']
            ) {
                throw ValidationException::withMessages([
                    'location' => [$onsiteCheckout['failure_reason'] ?? 'يجب التواجد داخل مقر الشركة أو شبكتها لإتمام تسجيل الانصراف.'],
                ]);
            }
        }

        return DB::transaction(function () use ($record, $ip, $now, $checkOutDevice, $checkoutGeoAttributes) {
            return $this->finalizeCheckout(
                $record,
                $now,
                $ip,
                true,
                $checkOutDevice?->id,
                $checkoutGeoAttributes
            );
        });
    }

    /**
     * Shared transactional checkout finalizer used by manual check-out, auto-allowance close, and admin resolution.
     */
    public function finalizeCheckout(
        AttendanceRecord $record,
        Carbon $checkOutAt,
        ?string $ip = null,
        bool $updateHeartbeat = true,
        ?int $checkOutDeviceId = null,
        array $extraAttributes = []
    ): AttendanceRecord {
        $openBreaks = $record->breaks()->whereNull('ended_at')->get();
        foreach ($openBreaks as $openBreak) {
            $effectiveBreakEnd = $checkOutAt->lt($openBreak->started_at)
                ? $openBreak->started_at->copy()
                : $checkOutAt;
            $minutes = max(0, (int) $openBreak->started_at->diffInMinutes($effectiveBreakEnd));
            $openBreak->forceFill([
                'ended_at' => $effectiveBreakEnd,
                'duration_minutes' => $minutes,
            ])->save();
        }

        $this->presenceService->expireOverdueChecksForRecord($record, $checkOutAt);

        $totalBreakMinutes = (int) $record->breaks()->sum('duration_minutes');
        $grossMinutes = $record->check_in_at
            ? max(0, (int) $record->check_in_at->diffInMinutes($checkOutAt))
            : 0;
        $workedMinutes = max(0, $grossMinutes - $totalBreakMinutes);

        $policy = AttendancePolicy::current();
        $this->enforceBreakAllowance($record, $totalBreakMinutes, $policy);

        [$earlyLeaveMinutes, $overtimeMinutes] = $this->computeDepartureMetrics($record, $checkOutAt, $policy);

        $attributes = array_merge($extraAttributes, [
            'check_out_at' => $checkOutAt,
            'check_out_ip' => $ip ?? $record->check_out_ip,
            'check_out_device_id' => $checkOutDeviceId ?? $record->check_out_device_id,
            'break_minutes' => $totalBreakMinutes,
            'worked_minutes' => $workedMinutes,
            'early_leave_minutes' => $earlyLeaveMinutes,
            'overtime_minutes' => $overtimeMinutes,
        ]);
        if ($updateHeartbeat) {
            $attributes['last_heartbeat_at'] = $checkOutAt;
            $attributes['last_verified_work_at'] = $checkOutAt;
        }

        $record->forceFill($attributes)->save();
        $this->antiFraudService->recalculateVerificationScore($record);

        return $record->fresh(['device', 'checkOutDevice', 'checkInLocation:id,name', 'checkOutLocation:id,name', 'breaks', 'presenceChecks', 'fraudFlags']);
    }

    /**
     * Allow an employee to regularize an unclosed/incomplete previous shift.
     * Automatically approves within monthly_forgot_checkout_allowance when time does not exceed verified/shift bounds,
     * otherwise routes to manager review (PENDING).
     *
     * @return array{record: AttendanceRecord, auto_approved: bool}
     */
    public function submitRegularization(
        User $user,
        AttendanceRecord $record,
        Carbon $requestedCheckOutAt,
        string $reason,
        ?Carbon $at = null,
        array $deviceContext = []
    ): array {
        if ((int) $record->user_id !== (int) $user->id) {
            throw ValidationException::withMessages([
                'record' => ['غير مصرح لك بتقديم طلب تسوية لسجل موظف آخر.'],
            ]);
        }

        $now = $at ? $at->copy() : now();
        AttendanceMonthLock::assertUnlockedForDate($record->work_date ?: $now, $user->id);
        $policy = AttendancePolicy::current();

        if (($deviceContext['enforce_device'] ?? false) || !empty($deviceContext['device_fingerprint'])) {
            $this->deviceService->verifyActiveSessionDevice(
                $user,
                $record,
                $policy,
                $deviceContext['device_fingerprint'] ?? null,
                $this->antiFraudService,
                'تقديم طلب تسوية الانصراف',
                $deviceContext['ip'] ?? null,
                true
            );
        }
        $allowance = max(0, (int) ($policy->monthly_forgot_checkout_allowance ?? 2));
        $workMonthRef = $record->work_date ? Carbon::parse($record->work_date) : $now;

        ['record' => $savedRecord, 'auto_approved' => $canAutoApprove] = DB::transaction(function () use (
            $user,
            $record,
            $requestedCheckOutAt,
            $reason,
            $now,
            $workMonthRef,
            $allowance
        ) {
            /** @var AttendanceRecord $locked */
            $locked = AttendanceRecord::query()
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->check_out_at || in_array($locked->regularization_status, [RegularizationStatus::APPROVED, RegularizationStatus::AUTO_EXCUSED], true)) {
                throw ValidationException::withMessages([
                    'record' => ['تمت تسوية أو إغلاق هذا السجل مسبقاً.'],
                ]);
            }

            // Serialize same-month regularization requests for this employee to prevent allowance race conditions
            AttendanceRecord::query()
                ->where('user_id', $user->id)
                ->whereBetween('work_date', [
                    $workMonthRef->copy()->startOfMonth()->toDateString(),
                    $workMonthRef->copy()->endOfMonth()->toDateString(),
                ])
                ->lockForUpdate()
                ->get(['id']);

            $usedAllowance = $this->getMonthlyAllowanceUsage($user->id, $workMonthRef, $locked->id);

            $expectedEnd = $this->evidenceService->computeExpectedShiftEndAt($locked);
            $lastVerified = $this->evidenceService->resolveLastVerifiedWorkAt($locked, $now);

            $hasUnresolvedFlags = $locked->fraudFlags()
                ->where('is_resolved', false)
                ->where('flag_type', '!=', FraudFlagType::IDLE_TIMEOUT->value)
                ->exists();

            $maxAutoAllowedOut = $expectedEnd ? $expectedEnd->copy()->addMinutes(15) : null;
            if ($lastVerified && (!$maxAutoAllowedOut || $lastVerified->gt($expectedEnd ?? $lastVerified))) {
                $maxAutoAllowedOut = $lastVerified->copy()->addMinutes(15);
            }

            $withinReasonableTime = $maxAutoAllowedOut === null || $requestedCheckOutAt->lte($maxAutoAllowedOut);

            // Prevent claiming end-of-shift checkout when verified work/session dropped off early
            $withinVerifiedEvidence = true;
            if ($lastVerified) {
                $heartbeatCutoff = $locked->last_heartbeat_at;
                if ($requestedCheckOutAt->gt($lastVerified->copy()->addMinutes(15))) {
                    if (!$heartbeatCutoff || $heartbeatCutoff->lt($requestedCheckOutAt->copy()->subMinutes(30))) {
                        $withinVerifiedEvidence = false;
                    }
                }
            }

            $canAutoApprove = !$hasUnresolvedFlags
                && $allowance > 0
                && $usedAllowance < $allowance
                && $withinReasonableTime
                && $withinVerifiedEvidence;

            if ($canAutoApprove) {
                $targetStatus = (int) $locked->late_minutes > 0
                    ? AttendanceStatus::LATE
                    : AttendanceStatus::PRESENT;

                $finalized = $this->finalizeCheckout($locked, $requestedCheckOutAt, null, false);
                $finalized->forceFill([
                    'status' => $targetStatus,
                    'requested_check_out_at' => $requestedCheckOutAt,
                    'regularization_reason' => $reason,
                    'regularization_submitted_at' => $now,
                    'regularization_status' => RegularizationStatus::AUTO_EXCUSED,
                    'resolution_type' => 'auto_allowance_checkout',
                    'resolution_notes' => 'اعتماد تلقائي ضمن الرصيد الشهري للسماح بنسيان الانصراف (' . ($usedAllowance + 1) . "/{$allowance}).",
                    'resolved_at' => $now,
                ])->save();

                return [
                    'record' => $finalized->fresh(['device', 'breaks', 'presenceChecks', 'fraudFlags']),
                    'auto_approved' => true,
                ];
            }

            $locked->forceFill([
                'requested_check_out_at' => $requestedCheckOutAt,
                'regularization_reason' => $reason,
                'regularization_submitted_at' => $now,
                'regularization_status' => RegularizationStatus::PENDING,
            ])->save();

            return [
                'record' => $locked->fresh(['device', 'breaks', 'presenceChecks', 'fraudFlags']),
                'auto_approved' => false,
            ];
        });

        if ($canAutoApprove) {
            $this->notifyEmployeeRegularizationAutoApproved($user, $savedRecord);
        } else {
            $this->notifyReviewersOfRegularization($user, $savedRecord);
        }

        return [
            'record' => $savedRecord,
            'auto_approved' => $canAutoApprove,
        ];
    }

    public function getMonthlyAllowanceUsage(int $userId, Carbon $referenceDate, ?int $excludeRecordId = null): int
    {
        $start = $referenceDate->copy()->startOfMonth()->toDateString();
        $end = $referenceDate->copy()->endOfMonth()->toDateString();

        return AttendanceRecord::query()
            ->where('user_id', $userId)
            ->whereBetween('work_date', [$start, $end])
            ->where('regularization_status', RegularizationStatus::AUTO_EXCUSED->value)
            ->when($excludeRecordId !== null, fn ($q) => $q->where('id', '!=', $excludeRecordId))
            ->count();
    }

    private function notifyEmployeeRegularizationAutoApproved(User $user, AttendanceRecord $record): void
    {
        try {
            $dateStr = $record->work_date ? $record->work_date->toDateString() : '';
            $user->notify(new SystemNotification([
                'title' => 'تم اعتماد تسوية انصرافك تلقائياً',
                'body' => "تمت تسوية سجل الحضور ليوم {$dateStr} ضمن الرصيد الشهري للسماح بنسيان الانصراف.",
                'url' => '/attendance?tab=my',
                'icon' => 'clock',
                'type' => 'attendance_regularization_auto_approved',
                'attendance_record_id' => $record->id,
            ]));
        } catch (\Throwable $e) {
            Log::warning('Failed to notify employee of auto regularization: ' . $e->getMessage());
        }
    }

    private function notifyReviewersOfRegularization(User $employee, AttendanceRecord $record): void
    {
        try {
            $reviewers = User::query()
                ->unarchived()
                ->where('id', '!=', $employee->id)
                ->where(function ($q) {
                    $q->where('role', Role::MANAGER->value)
                        ->orWhereHas('permissions', fn ($pq) => $pq->where('code', 'attendance.manage_reviews'));
                })
                ->get();

            if ($reviewers->isEmpty()) {
                return;
            }

            $dateStr = $record->work_date ? $record->work_date->toDateString() : '';
            $timeStr = $record->requested_check_out_at?->format('H:i') ?? '';

            Notification::send($reviewers, new SystemNotification([
                'title' => 'طلب تسوية انصراف منسي بانتظار المراجعة',
                'body' => "أرسل {$employee->name} طلب تسوية ليوم {$dateStr} (الانصراف المقترح: {$timeStr}).",
                'url' => '/attendance?tab=team',
                'icon' => 'clock',
                'type' => 'attendance_regularization_submitted',
                'attendance_record_id' => $record->id,
            ]));
        } catch (\Throwable $e) {
            Log::warning('Failed to notify reviewers of checkout regularization: ' . $e->getMessage());
        }
    }

    private function findApprovedLeaveForDate(int $userId, string $workDate): ?LeaveRequest
    {
        return LeaveRequest::query()
            ->where('user_id', $userId)
            ->where('status', LeaveRequestStatus::APPROVED->value)
            ->whereDate('start_date', '<=', $workDate)
            ->whereDate('end_date', '>=', $workDate)
            ->with('leaveType:id,name')
            ->first();
    }

    private function requireActiveOpenRecord(int $userId, Carbon $at): AttendanceRecord
    {
        $workDate = $at->toDateString();

        $record = AttendanceRecord::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $workDate)
            ->whereNotNull('check_in_at')
            ->first();

        if ($record && $record->check_out_at) {
            throw ValidationException::withMessages([
                'attendance' => ['تم تسجيل الانصراف لهذا اليوم مسبقاً ولا يمكن تعديل الجلسة.'],
            ]);
        }

        if ($record && $record->status === AttendanceStatus::INCOMPLETE) {
            throw ValidationException::withMessages([
                'attendance' => ['تم إغلاق جلسة هذا اليوم تلقائياً كـ «لم يسجل انصراف»، يرجى إرسال طلب تسوية.'],
            ]);
        }

        if (!$record) {
            // Support shifts crossing midnight cleanly within a 24h window
            $record = AttendanceRecord::query()
                ->where('user_id', $userId)
                ->whereNotNull('check_in_at')
                ->whereNull('check_out_at')
                ->where('status', '!=', AttendanceStatus::INCOMPLETE->value)
                ->where('check_in_at', '>=', $at->copy()->subHours(24))
                ->orderByDesc('check_in_at')
                ->first();
        }

        if (!$record) {
            throw ValidationException::withMessages([
                'attendance' => ['لم يتم تسجيل حضور لهذا اليوم بعد.'],
            ]);
        }

        return $record;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveShiftTimes(User $user): array
    {
        $defaultStart = '09:00:00';
        $defaultEnd = '17:00:00';

        try {
            $settings = app(SettingService::class);
            $defaultStart = (string) $settings->get('default_work_start_time', $defaultStart);
            $defaultEnd = (string) $settings->get('default_work_end_time', $defaultEnd);
        } catch (\Throwable) {
            // Fallback safely when settings table has no custom shift time entries
        }

        $start = $this->normalizeTimeString($user->work_start_time ?: $defaultStart, '09:00:00');
        $end = $this->normalizeTimeString($user->work_end_time ?: $defaultEnd, '17:00:00');

        return [$start, $end];
    }

    private function normalizeTimeString(string $time, string $fallback): string
    {
        $trimmed = trim($time);
        if (preg_match('/^\d{2}:\d{2}$/', $trimmed) === 1) {
            return "{$trimmed}:00";
        }
        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $trimmed) === 1) {
            return $trimmed;
        }

        return $fallback;
    }

    private function computeLateMinutes(
        User $user,
        string $workDate,
        string $expectedStart,
        Carbon $checkInAt,
        int $graceMinutes,
        ?LeaveRequest $approvedLeave
    ): int {
        // No lateness penalty on official holidays or weekend/rest days
        $holidays = $this->leaveCalculatorService->resolveHolidaysInRange(
            $checkInAt->copy()->startOfDay(),
            $checkInAt->copy()->startOfDay()
        );
        if (isset($holidays[$workDate]) || !$user->isWorkingDay($checkInAt)) {
            return 0;
        }

        $shiftStart = Carbon::parse("{$workDate} {$expectedStart}");

        // For an approved morning half-day leave, shift start moves forward by half daily capacity
        if ($approvedLeave && $approvedLeave->is_half_day && $approvedLeave->half_day_period === HalfDayPeriod::MORNING) {
            $halfMinutes = (int) round(($user->getDailyCapacity() / 2.0) * 60);
            $shiftStart->addMinutes($halfMinutes);
        }

        $deadline = $shiftStart->copy()->addMinutes(max(0, $graceMinutes));
        if ($checkInAt->lte($deadline)) {
            return 0;
        }

        return (int) $shiftStart->diffInMinutes($checkInAt);
    }

    private function enforceBreakAllowance(AttendanceRecord $record, int $totalBreakMinutes, AttendancePolicy $policy): void
    {
        $maxBreak = (int) ($policy->max_break_minutes_per_day ?? 60);
        if ($maxBreak > 0 && $totalBreakMinutes > $maxBreak) {
            $this->antiFraudService->recordFlag(
                $record,
                FraudFlagType::EXCESSIVE_BREAK_TIME,
                'medium',
                "تجاوز إجمالي وقت الاستراحات ({$totalBreakMinutes} دقيقة) الحد اليومي المسموح ({$maxBreak} دقيقة).",
                [
                    'total_break_minutes' => $totalBreakMinutes,
                    'max_break_minutes_per_day' => $maxBreak,
                ]
            );
        }
    }

    /**
     * @return array{0: int, 1: int} [early_leave_minutes, overtime_minutes]
     */
    private function computeDepartureMetrics(AttendanceRecord $record, Carbon $checkOutAt, AttendancePolicy $policy): array
    {
        $user = $record->relationLoaded('user') ? $record->user : $record->user()->first();
        $workDate = $record->work_date instanceof Carbon
            ? $record->work_date->toDateString()
            : ($record->work_date ? Carbon::parse((string) $record->work_date)->toDateString() : $checkOutAt->toDateString());

        $isOffDay = false;
        if ($user) {
            $holidays = $this->leaveCalculatorService->resolveHolidaysInRange(
                Carbon::parse($workDate)->startOfDay(),
                Carbon::parse($workDate)->startOfDay()
            );
            $checkAnchor = $record->check_in_at ? $record->check_in_at->copy() : Carbon::parse($workDate);
            $isOffDay = isset($holidays[$workDate]) || !$user->isWorkingDay($checkAnchor);
        }

        $expectedEnd = $this->evidenceService->computeExpectedShiftEndAt($record);

        $earlyLeaveMinutes = 0;
        if (!$isOffDay && $expectedEnd && $record->check_in_at && $checkOutAt->gte($record->check_in_at)) {
            $earlyGrace = max(0, (int) ($policy->early_leave_grace_minutes ?? 10));
            $earlyDeadline = $expectedEnd->copy()->subMinutes($earlyGrace);
            if ($checkOutAt->lt($earlyDeadline)) {
                $earlyLeaveMinutes = (int) $checkOutAt->diffInMinutes($expectedEnd);
            }
        }

        $overtimeMinutes = 0;
        if ($expectedEnd && $checkOutAt->gt($expectedEnd)) {
            $extraMinutes = (int) $expectedEnd->diffInMinutes($checkOutAt);
            $otThreshold = max(0, (int) ($policy->overtime_threshold_minutes ?? 15));
            if ($extraMinutes >= $otThreshold) {
                $overtimeMinutes = $extraMinutes;
            }
        }

        return [$earlyLeaveMinutes, $overtimeMinutes];
    }
}
