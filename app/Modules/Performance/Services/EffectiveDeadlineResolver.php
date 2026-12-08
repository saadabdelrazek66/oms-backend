<?php

namespace App\Modules\Performance\Services;

use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveRequest;
use Carbon\Carbon;

class EffectiveDeadlineResolver
{
    /**
     * Resolve the fair evaluation deadline for an item, honoring workload shifting,
     * approved full-day leaves, and official public holidays.
     *
     * @return array{
     *   planned_deadline: ?Carbon,
     *   effective_deadline: ?Carbon,
     *   is_displaced: bool,
     *   shift_notes: ?string
     * }
     */
    public function resolve(
        ?Carbon $rawDeadline,
        ?Carbon $originalDeadline,
        string $sourceType,
        int $sourceId,
        ?User $user = null,
        bool $isDisplacedFlag = false,
        ?string $displacedReason = null
    ): array {
        $planned = ($originalDeadline ?? $rawDeadline)?->copy();
        $effective = $rawDeadline?->copy();
        $isDisplaced = $isDisplacedFlag;
        $notes = [];

        if ($displacedReason) {
            $notes[] = trim($displacedReason);
        }

        // Check shifted hours recorded by WorkloadCascadingService.
        $shiftedQuery = TaskWorkloadAllocation::query()
            ->where('allocatable_type', $sourceType)
            ->where('allocatable_id', $sourceId)
            ->where('is_shifted', true)
            ->where('allocated_hours', '>', 0);

        if ($user) {
            $shiftedQuery->where('user_id', $user->id);
        }

        $shiftedAllocs = $shiftedQuery
            ->orderByDesc('work_date')
            ->get(['work_date', 'shift_source', 'shift_reason']);

        if ($shiftedAllocs->isNotEmpty()) {
            $isDisplaced = true;
            $latestShift = $shiftedAllocs->first();
            $shiftedDate = Carbon::parse($latestShift->work_date)->startOfDay();
            $shiftedCutoff = $this->endOfShiftOnDate($shiftedDate, $user, $rawDeadline);

            if ($effective === null || $shiftedCutoff->greaterThan($effective)) {
                $effective = $shiftedCutoff;
            }

            $shiftReason = trim((string) ($latestShift->shift_reason ?: ''));
            if ($shiftReason !== '' && !in_array($shiftReason, $notes, true)) {
                $notes[] = $shiftReason;
            } elseif (empty($notes)) {
                $notes[] = 'تم ترحيل ساعات العمل عبر نظام التشفيت إلى ' . $shiftedDate->toDateString();
            }
        }

        if ($effective !== null && $user !== null) {
            [$adjusted, $extendedForAbsence] = $this->advancePastLeaveAndHoliday($effective, $user, $rawDeadline);
            if ($extendedForAbsence) {
                $effective = $adjusted;
                $notes[] = 'تم تمديد الموعد تلقائياً لتزامنه مع إجازة معتمدة أو عطلة رسمية';
            }
        }

        return [
            'planned_deadline' => $planned,
            'effective_deadline' => $effective,
            'is_displaced' => $isDisplaced,
            'shift_notes' => !empty($notes) ? mb_substr(implode(' — ', array_unique($notes)), 0, 255) : null,
        ];
    }

    /**
     * Compute end-of-shift cutoff on a given work date, never earlier than the original time-of-day.
     */
    private function endOfShiftOnDate(Carbon $date, ?User $user, ?Carbon $referenceTime): Carbon
    {
        $endTime = $user?->work_end_time ? substr((string) $user->work_end_time, 0, 8) : '18:00:00';
        if (strlen($endTime) === 5) {
            $endTime .= ':00';
        }

        $cutoff = Carbon::parse($date->toDateString() . ' ' . $endTime);

        if ($referenceTime) {
            $refSameDay = Carbon::parse($date->toDateString() . ' ' . $referenceTime->format('H:i:s'));
            if ($refSameDay->greaterThan($cutoff)) {
                $cutoff = $refSameDay;
            }
        }

        return $cutoff;
    }

    /**
     * Advance deadline past approved full-day leaves and public holidays onto the next working day.
     *
     * @return array{0: Carbon, 1: bool}
     */
    private function advancePastLeaveAndHoliday(Carbon $deadline, User $user, ?Carbon $referenceTime): array
    {
        $candidate = $deadline->copy();
        $initialDate = $candidate->toDateString();

        $approvedLeaves = LeaveRequest::query()
            ->where('user_id', $user->id)
            ->where('status', LeaveRequestStatus::APPROVED->value)
            ->where('is_half_day', false)
            ->whereDate('end_date', '>=', $initialDate)
            ->whereDate('start_date', '<=', $candidate->copy()->addDays(14)->toDateString())
            ->get(['start_date', 'end_date']);

        $holidays = LeaveHoliday::query()
            ->whereBetween('holiday_date', [$initialDate, $candidate->copy()->addDays(14)->toDateString()])
            ->pluck('holiday_date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->flip();

        $isProtectedDate = function (Carbon $day) use ($approvedLeaves, $holidays): bool {
            $dayStr = $day->toDateString();
            if ($holidays->has($dayStr)) {
                return true;
            }
            foreach ($approvedLeaves as $leave) {
                $start = Carbon::parse($leave->start_date)->toDateString();
                $end = Carbon::parse($leave->end_date)->toDateString();
                if ($dayStr >= $start && $dayStr <= $end) {
                    return true;
                }
            }
            return false;
        };

        if (!$isProtectedDate($candidate)) {
            return [$deadline, false];
        }

        $safety = 0;
        while (($isProtectedDate($candidate) || !$user->isWorkingDay($candidate)) && $safety < 14) {
            $candidate->addDay();
            $safety++;
        }

        return [$this->endOfShiftOnDate($candidate, $user, $referenceTime), true];
    }
}
