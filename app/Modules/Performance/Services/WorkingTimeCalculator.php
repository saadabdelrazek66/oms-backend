<?php

namespace App\Modules\Performance\Services;

use App\Models\User;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveRequest;
use Carbon\Carbon;

class WorkingTimeCalculator
{
    /**
     * Calculate signed working minutes from $from (deadline) to $to (completion).
     * Positive = late working minutes; Negative = early working minutes; 0 = exact or zero shift overlap.
     *
     * Excludes off-shift overnight hours, employee weekends, approved full-day leaves, and public holidays.
     */
    public function signedWorkingMinutesBetween(Carbon $from, Carbon $to, ?User $user = null): int
    {
        if ($to->equalTo($from)) {
            return 0;
        }

        if ($to->greaterThan($from)) {
            return $this->workingMinutesBetween($from, $to, $user);
        }

        return -$this->workingMinutesBetween($to, $from, $user);
    }

    /**
     * Sum active working minutes strictly within [$start, $end] ($start <= $end).
     */
    public function workingMinutesBetween(Carbon $start, Carbon $end, ?User $user = null): int
    {
        if ($end->lessThanOrEqualTo($start)) {
            return 0;
        }

        [$shiftStartTime, $shiftEndTime] = $this->resolveShiftTimes($user);

        // Guard against invalid/inverted shift configurations by falling back to wall-clock minutes.
        if ($shiftEndTime <= $shiftStartTime) {
            return (int) $start->diffInMinutes($end);
        }

        $startDate = $start->copy()->startOfDay();
        $endDate = $end->copy()->startOfDay();

        // Hard safety guard on unexpectedly huge spans (> 180 days)
        if ($startDate->diffInDays($endDate) > 180) {
            return (int) $start->diffInMinutes($end);
        }

        $approvedLeaves = $user
            ? LeaveRequest::query()
                ->where('user_id', $user->id)
                ->where('status', LeaveRequestStatus::APPROVED->value)
                ->where('is_half_day', false)
                ->whereDate('end_date', '>=', $startDate->toDateString())
                ->whereDate('start_date', '<=', $endDate->toDateString())
                ->get(['start_date', 'end_date'])
            : collect();

        $holidays = LeaveHoliday::query()
            ->whereBetween('holiday_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->pluck('holiday_date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->flip();

        $weekendDays = $this->resolveWeekendDays($user);
        $totalMinutes = 0;

        for ($cursor = $startDate->copy(); $cursor->lessThanOrEqualTo($endDate); $cursor->addDay()) {
            $dayStr = $cursor->toDateString();
            $dayName = strtolower($cursor->format('l'));

            if (in_array($dayName, $weekendDays, true) || $holidays->has($dayStr)) {
                continue;
            }

            if ($this->coversDate($approvedLeaves, $dayStr)) {
                continue;
            }

            $dayShiftStart = Carbon::parse("{$dayStr} {$shiftStartTime}");
            $dayShiftEnd = Carbon::parse("{$dayStr} {$shiftEndTime}");

            $overlapStart = $start->greaterThan($dayShiftStart) ? $start : $dayShiftStart;
            $overlapEnd = $end->lessThan($dayShiftEnd) ? $end : $dayShiftEnd;

            if ($overlapEnd->greaterThan($overlapStart)) {
                $totalMinutes += (int) $overlapStart->diffInMinutes($overlapEnd);
            }
        }

        return $totalMinutes;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveShiftTimes(?User $user): array
    {
        $start = $user?->work_start_time ? substr((string) $user->work_start_time, 0, 8) : '10:00:00';
        $end = $user?->work_end_time ? substr((string) $user->work_end_time, 0, 8) : '18:00:00';

        if (strlen($start) === 5) {
            $start .= ':00';
        }
        if (strlen($end) === 5) {
            $end .= ':00';
        }

        return [$start, $end];
    }

    /**
     * @return array<int, string>
     */
    private function resolveWeekendDays(?User $user): array
    {
        if ($user) {
            $schedule = $user->getEffectiveSchedule();
            return $schedule['weekend_days'] ?? ['friday'];
        }

        return ['friday'];
    }

    private function coversDate($leaves, string $dayStr): bool
    {
        foreach ($leaves as $leave) {
            $s = Carbon::parse($leave->start_date)->toDateString();
            $e = Carbon::parse($leave->end_date)->toDateString();
            if ($dayStr >= $s && $dayStr <= $e) {
                return true;
            }
        }
        return false;
    }
}
