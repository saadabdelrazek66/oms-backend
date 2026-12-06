<?php

namespace App\Modules\Attendance\Services;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceBreak;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Services\LeaveCalculatorService;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceClockService
{
    public function __construct(
        protected AttendanceGeoIpService $geoIpService,
        protected AttendanceDeviceService $deviceService,
        protected AttendanceAntiFraudService $antiFraudService,
        protected AttendancePresenceService $presenceService,
        protected LeaveCalculatorService $leaveCalculatorService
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

        if ($record && $record->check_in_at && !$record->check_out_at) {
            $this->presenceService->expireOverdueChecksForRecord($record);
            $record->refresh();
        }

        $activeBreak = $record?->breaks?->firstWhere('ended_at', null);
        $pendingCheck = $record?->presenceChecks?->first(
            fn ($check) => $check->status === PresenceCheckStatus::PENDING && $check->expires_at && $check->expires_at->gte(now())
        );

        [$expectedStart, $expectedEnd] = $this->resolveShiftTimes($user);

        $workType = $user->work_type instanceof WorkType
            ? $user->work_type->value
            : (string) ($user->work_type ?: WorkType::ONSITE->value);

        $canCheckIn = true;
        $blockReason = null;

        if ($approvedLeave && !$approvedLeave->is_half_day) {
            $canCheckIn = false;
            $blockReason = 'أنت في إجازة رسمية معتمدة اليوم، ولا يلزم تسجيل حضور.';
        } elseif ($record && $record->check_in_at) {
            $canCheckIn = false;
            $blockReason = $record->check_out_at
                ? 'تم تسجيل حضور وانصراف اليوم بالكامل.'
                : 'أنت مسجل حضور حالياً ولم تسجل الانصراف بعد.';
        }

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
            ],
            'can_check_in' => $canCheckIn,
            'check_in_block_reason' => $blockReason,
            'record' => $record,
            'active_break' => $activeBreak,
            'pending_presence_check' => $pendingCheck,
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

        $webauthnVerified = (bool) ($payload['webauthn_verified'] ?? false);
        $submittedCredId = isset($payload['webauthn_credential_id'])
            ? trim((string) $payload['webauthn_credential_id'])
            : null;
        $storedCredId = $deviceResolution['device']->webauthn_credential_id;

        if ($workType === WorkType::REMOTE->value && $policy->require_webauthn_for_remote) {
            if (!$webauthnVerified || !$submittedCredId) {
                throw ValidationException::withMessages([
                    'webauthn_verified' => ['سياسة العمل عن بُعد تتطلب التحقق بالبصمة أو مفتاح الأمان (WebAuthn) لتسجيل الحضور.'],
                ]);
            }

            if ($storedCredId && $storedCredId !== $submittedCredId) {
                throw ValidationException::withMessages([
                    'webauthn_credential_id' => ['مفتاح الأمان المستخدم لا يطابق المفتاح المربوط بهذا الجهاز.'],
                ]);
            }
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
            $onsiteResult,
            $existingRecord
        ) {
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
                'verification_method' => $verificationMethod,
                'webauthn_verified' => $webauthnVerified,
                'last_heartbeat_at' => $now,
                'last_activity_at' => $now,
                'late_minutes' => $lateMinutes,
                'verification_score' => 100,
                'status' => $status,
                'leave_request_id' => $approvedLeave?->id,
            ];

            if ($existingRecord) {
                $existingRecord->forceFill($attributes)->save();
                $record = $existingRecord;
            } else {
                $record = AttendanceRecord::create($attributes);
            }

            $flags = $this->antiFraudService->evaluateCheckInAnomalies($record, $policy, [
                'colliding_users' => $deviceResolution['colliding_users'],
                'onsite_result' => $onsiteResult,
                'device' => $deviceResolution['device'],
            ]);

            return [
                'record' => $record->fresh(['device', 'breaks', 'presenceChecks', 'fraudFlags']),
                'flags' => $flags,
                'device' => $deviceResolution['device'],
            ];
        });
    }

    /**
     * Start an explicit break period during an active shift.
     */
    public function startBreak(User $user, ?string $notes = null, ?Carbon $at = null): AttendanceBreak
    {
        $now = $at ? $at->copy() : now();
        $record = $this->requireActiveOpenRecord($user->id, $now->toDateString());

        $openBreak = $record->breaks()->whereNull('ended_at')->first();
        if ($openBreak) {
            throw ValidationException::withMessages([
                'break' => ['لديك استراحة مفتوحة بالفعل لم يتم إنهاؤها بعد.'],
            ]);
        }

        return AttendanceBreak::create([
            'attendance_record_id' => $record->id,
            'user_id' => $user->id,
            'started_at' => $now,
            'duration_minutes' => 0,
            'notes' => $notes,
        ]);
    }

    /**
     * End the active break and update cumulative break_minutes on the shift record.
     */
    public function endBreak(User $user, ?Carbon $at = null): AttendanceBreak
    {
        $now = $at ? $at->copy() : now();
        $record = $this->requireActiveOpenRecord($user->id, $now->toDateString());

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
            $record->forceFill(['break_minutes' => $totalBreakMinutes])->save();

            return $openBreak->fresh();
        });
    }

    /**
     * Clock out from today's active shift, auto-closing open breaks and finalizing net worked minutes.
     */
    public function checkOut(User $user, array $payload = [], ?Carbon $at = null): AttendanceRecord
    {
        $now = $at ? $at->copy() : now();
        $record = $this->requireActiveOpenRecord($user->id, $now->toDateString());

        return DB::transaction(function () use ($record, $payload, $now) {
            $openBreaks = $record->breaks()->whereNull('ended_at')->get();
            foreach ($openBreaks as $openBreak) {
                $minutes = max(0, (int) $openBreak->started_at->diffInMinutes($now));
                $openBreak->forceFill([
                    'ended_at' => $now,
                    'duration_minutes' => $minutes,
                ])->save();
            }

            $this->presenceService->expireOverdueChecksForRecord($record, $now);

            $totalBreakMinutes = (int) $record->breaks()->sum('duration_minutes');
            $grossMinutes = max(0, (int) $record->check_in_at->diffInMinutes($now));
            $workedMinutes = max(0, $grossMinutes - $totalBreakMinutes);

            $record->forceFill([
                'check_out_at' => $now,
                'check_out_ip' => $payload['ip'] ?? $record->check_out_ip,
                'break_minutes' => $totalBreakMinutes,
                'worked_minutes' => $workedMinutes,
                'last_heartbeat_at' => $now,
            ])->save();

            $this->antiFraudService->recalculateVerificationScore($record);

            return $record->fresh(['device', 'breaks', 'presenceChecks', 'fraudFlags']);
        });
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

    private function requireActiveOpenRecord(int $userId, string $workDate): AttendanceRecord
    {
        $record = AttendanceRecord::query()
            ->where('user_id', $userId)
            ->whereDate('work_date', $workDate)
            ->whereNotNull('check_in_at')
            ->first();

        if (!$record) {
            throw ValidationException::withMessages([
                'attendance' => ['لم يتم تسجيل حضور لهذا اليوم بعد.'],
            ]);
        }

        if ($record->check_out_at) {
            throw ValidationException::withMessages([
                'attendance' => ['تم تسجيل الانصراف لهذا اليوم مسبقاً ولا يمكن تعديل الجلسة.'],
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
}
