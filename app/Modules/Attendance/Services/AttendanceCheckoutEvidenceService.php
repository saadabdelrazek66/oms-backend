<?php

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Services\SettingService;
use Carbon\Carbon;
use Spatie\Activitylog\Models\Activity;

class AttendanceCheckoutEvidenceService
{
    /**
     * Compute the employee's scheduled shift end datetime for a given attendance record.
     */
    public function computeExpectedShiftEndAt(AttendanceRecord $record): ?Carbon
    {
        if (!$record->work_date) {
            return null;
        }

        $workDate = $record->work_date instanceof Carbon
            ? $record->work_date->toDateString()
            : Carbon::parse((string) $record->work_date)->toDateString();

        $defaultStart = '09:00:00';
        $defaultEnd = '17:00:00';
        try {
            $settings = app(SettingService::class);
            $defaultStart = (string) $settings->get('default_work_start_time', $defaultStart);
            $defaultEnd = (string) $settings->get('default_work_end_time', $defaultEnd);
        } catch (\Throwable) {
            // Safe fallback
        }

        $user = $record->relationLoaded('user') ? $record->user : $record->user()->first();
        $startTime = $this->normalizeTime($record->expected_start_time ?: $user?->work_start_time ?: $defaultStart, '09:00:00');
        $endTime = $this->normalizeTime($record->expected_end_time ?: $user?->work_end_time ?: $defaultEnd, '17:00:00');

        $shiftStart = Carbon::parse("{$workDate} {$startTime}");
        $shiftEnd = Carbon::parse("{$workDate} {$endTime}");

        // Handle overnight shift where end time is on the following calendar day
        if ($shiftEnd->lte($shiftStart)) {
            $shiftEnd->addDay();
        }

        $leave = $record->relationLoaded('leaveRequest') ? $record->leaveRequest : $record->leaveRequest()->first();
        if ($leave && $leave->is_half_day && $leave->half_day_period === HalfDayPeriod::AFTERNOON && $user) {
            $halfMinutes = (int) round(($user->getDailyCapacity() / 2.0) * 60);
            $shiftEnd->subMinutes($halfMinutes);
            if ($shiftEnd->lt($shiftStart)) {
                $shiftEnd = $shiftStart->copy();
            }
        }

        return $shiftEnd;
    }

    /**
     * Compute the employee's expected shift start datetime accounting for approved morning half-day leave.
     */
    public function computeExpectedShiftStartAt(AttendanceRecord $record): ?Carbon
    {
        if (!$record->work_date) {
            return null;
        }

        $workDate = $record->work_date instanceof Carbon
            ? $record->work_date->toDateString()
            : Carbon::parse((string) $record->work_date)->toDateString();

        $defaultStart = '09:00:00';
        try {
            $defaultStart = (string) app(SettingService::class)->get('default_work_start_time', $defaultStart);
        } catch (\Throwable) {
            // Safe fallback
        }

        $user = $record->relationLoaded('user') ? $record->user : $record->user()->first();
        $startTime = $this->normalizeTime($record->expected_start_time ?: $user?->work_start_time ?: $defaultStart, '09:00:00');
        $shiftStart = Carbon::parse("{$workDate} {$startTime}");

        $leave = $record->relationLoaded('leaveRequest') ? $record->leaveRequest : $record->leaveRequest()->first();
        if ($leave && $leave->is_half_day && $leave->half_day_period === HalfDayPeriod::MORNING && $user) {
            $halfMinutes = (int) round(($user->getDailyCapacity() / 2.0) * 60);
            $shiftStart->addMinutes($halfMinutes);
        }

        return $shiftStart;
    }

    /**
     * Resolve the latest verified proof of work inside OMS (independent of passive mouse/keyboard in browser tab).
     */
    public function resolveLastVerifiedWorkAt(AttendanceRecord $record, ?Carbon $upperBound = null): ?Carbon
    {
        if (!$record->check_in_at) {
            return $record->last_verified_work_at ? $record->last_verified_work_at->copy() : null;
        }

        $checkIn = $record->check_in_at->copy();
        $candidates = [];

        if ($record->last_verified_work_at) {
            $candidates[] = $record->last_verified_work_at->copy();
        }
        if ($record->last_activity_at) {
            $candidates[] = $record->last_activity_at->copy();
        }

        $latestPresence = $record->presenceChecks()
            ->where('status', PresenceCheckStatus::CONFIRMED->value)
            ->whereNotNull('responded_at')
            ->max('responded_at');
        if ($latestPresence) {
            $candidates[] = Carbon::parse($latestPresence);
        }

        $latestBreakStart = $record->breaks()->max('started_at');
        if ($latestBreakStart) {
            $candidates[] = Carbon::parse($latestBreakStart);
        }

        $latestBreakEnd = $record->breaks()->whereNotNull('ended_at')->max('ended_at');
        if ($latestBreakEnd) {
            $candidates[] = Carbon::parse($latestBreakEnd);
        }

        try {
            $maxBound = $upperBound ?? $checkIn->copy()->addHours(20);
            $latestActivityLog = Activity::query()
                ->where('causer_id', $record->user_id)
                ->whereBetween('created_at', [$checkIn, $maxBound])
                ->max('created_at');
            if ($latestActivityLog) {
                $candidates[] = Carbon::parse($latestActivityLog);
            }
        } catch (\Throwable) {
            // Non-blocking if activity log table unavailable in minimal test setups
        }

        $valid = array_filter($candidates, function (Carbon $ts) use ($checkIn, $upperBound) {
            if ($ts->lt($checkIn)) {
                return false;
            }
            if ($upperBound && $ts->gt($upperBound)) {
                return false;
            }
            return true;
        });

        if (empty($valid)) {
            return null;
        }

        usort($valid, static fn (Carbon $a, Carbon $b) => $b->getTimestamp() <=> $a->getTimestamp());

        return $valid[0];
    }

    /**
     * Build transparent multi-signal checkout evidence & fair suggested departure time.
     *
     * Never penalizes designers/off-browser workers using raw tab mouse idle time alone,
     * and prevents unattended overnight devices from auto-counting unearned overtime.
     *
     * @return array<string, mixed>
     */
    public function buildEvidenceSummary(AttendanceRecord $record, ?Carbon $upperBound = null): array
    {
        $checkIn = $record->check_in_at ? $record->check_in_at->copy() : null;
        $expectedEnd = $this->computeExpectedShiftEndAt($record);
        $lastHeartbeat = $record->last_heartbeat_at ? $record->last_heartbeat_at->copy() : null;
        $lastVerified = $this->resolveLastVerifiedWorkAt($record, $upperBound);
        $requested = $record->requested_check_out_at ? $record->requested_check_out_at->copy() : null;

        $suggested = null;
        $suggestedSource = 'expected_shift_end';

        if ($requested && (!$checkIn || $requested->gt($checkIn))) {
            $suggested = $requested;
            $suggestedSource = 'employee_request';
        } elseif ($expectedEnd && (!$checkIn || $expectedEnd->gt($checkIn))) {
            // Use verified work past shift end only when hard work proof exists within a sensible 16h shift ceiling
            $maxOvertimeCap = $checkIn ? $checkIn->copy()->addHours(16) : $expectedEnd->copy()->addHours(6);
            if ($lastVerified && $lastVerified->gt($expectedEnd) && $lastVerified->lte($maxOvertimeCap)) {
                $suggested = $lastVerified;
                $suggestedSource = 'last_verified_work';
            } else {
                $suggested = $expectedEnd;
                $suggestedSource = 'expected_shift_end';
            }
        } else {
            // Checked in after scheduled shift end -> fallback to strongest available positive proof
            $fallback = $lastVerified ?? $lastHeartbeat ?? ($checkIn ? $checkIn->copy()->addHour() : null);
            $suggested = $fallback;
            $suggestedSource = $lastVerified
                ? 'last_verified_work'
                : ($lastHeartbeat ? 'last_heartbeat' : 'check_in_fallback');
        }

        if ($checkIn && $suggested && $suggested->lte($checkIn)) {
            $suggested = $checkIn->copy()->addMinutes(30);
            $suggestedSource = 'check_in_fallback';
        }

        return [
            'expected_shift_end_at' => $expectedEnd?->format('Y-m-d\TH:i'),
            'last_heartbeat_at' => $lastHeartbeat?->format('Y-m-d\TH:i'),
            'last_verified_work_at' => $lastVerified?->format('Y-m-d\TH:i'),
            'requested_check_out_at' => $requested?->format('Y-m-d\TH:i'),
            'suggested_check_out_at' => $suggested?->format('Y-m-d\TH:i'),
            'suggested_source' => $suggestedSource,
            'suggested_carbon' => $suggested,
        ];
    }

    private function normalizeTime(string $time, string $fallback): string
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
}
