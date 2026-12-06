<?php

namespace App\Modules\Attendance\Services;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Services\LeaveCalculatorService;
use Carbon\Carbon;

class AttendanceMaintenanceService
{
    public function __construct(
        protected AttendancePresenceService $presenceService,
        protected LeaveCalculatorService $leaveCalculatorService
    ) {}

    /**
     * Mark open shifts older than policy auto_close_incomplete_after_hours as INCOMPLETE.
     *
     * @return array{closed_count: int, record_ids: array<int, int>}
     */
    public function closeIncompleteShifts(?Carbon $now = null): array
    {
        $now = $now ? $now->copy() : now();
        $policy = AttendancePolicy::current();
        $thresholdHours = max(6, (int) $policy->auto_close_incomplete_after_hours);
        $cutoff = $now->copy()->subHours($thresholdHours);

        $staleRecords = AttendanceRecord::query()
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->where('check_in_at', '<=', $cutoff)
            ->where('status', '!=', AttendanceStatus::INCOMPLETE->value)
            ->get();

        $recordIds = [];
        foreach ($staleRecords as $record) {
            $this->presenceService->expireOverdueChecksForRecord($record, $now);

            $record->forceFill([
                'status' => AttendanceStatus::INCOMPLETE,
            ])->save();

            $recordIds[] = $record->id;
        }

        return [
            'closed_count' => count($recordIds),
            'record_ids' => $recordIds,
        ];
    }

    /**
     * Finalize attendance records for a past date (marks ABSENT or ON_LEAVE for unclocked salaried staff).
     *
     * @return array{work_date: string, is_holiday: bool, marked_absent: int, marked_on_leave: int, skipped: int}
     */
    public function markAbsencesForDate(?Carbon $date = null): array
    {
        $targetDate = ($date ? $date->copy() : now()->subDay())->startOfDay();
        $workDate = $targetDate->toDateString();

        $holidays = $this->leaveCalculatorService->resolveHolidaysInRange($targetDate, $targetDate);
        if (isset($holidays[$workDate])) {
            return [
                'work_date' => $workDate,
                'is_holiday' => true,
                'marked_absent' => 0,
                'marked_on_leave' => 0,
                'skipped' => 0,
            ];
        }

        $users = User::query()
            ->whereIn('work_type', [WorkType::ONSITE->value, WorkType::REMOTE->value])
            ->with('departments:id,weekend_days')
            ->get();

        $existingUserIds = AttendanceRecord::query()
            ->whereDate('work_date', $workDate)
            ->pluck('user_id')
            ->flip();

        $approvedLeaves = LeaveRequest::query()
            ->where('status', LeaveRequestStatus::APPROVED->value)
            ->whereDate('start_date', '<=', $workDate)
            ->whereDate('end_date', '>=', $workDate)
            ->get()
            ->keyBy('user_id');

        $markedAbsent = 0;
        $markedOnLeave = 0;
        $skipped = 0;

        foreach ($users as $user) {
            if ($existingUserIds->has($user->id)) {
                $skipped++;
                continue;
            }

            if ($user->hire_date && Carbon::parse($user->hire_date)->startOfDay()->gt($targetDate)) {
                $skipped++;
                continue;
            }

            if (!$user->isWorkingDay($targetDate)) {
                $skipped++;
                continue;
            }

            $workTypeVal = $user->work_type instanceof WorkType
                ? $user->work_type->value
                : (string) $user->work_type;

            /** @var ?LeaveRequest $leave */
            $leave = $approvedLeaves->get($user->id);

            if ($leave) {
                AttendanceRecord::create([
                    'user_id' => $user->id,
                    'work_date' => $workDate,
                    'work_type_snapshot' => $workTypeVal,
                    'status' => $leave->is_half_day ? AttendanceStatus::HALF_DAY_LEAVE : AttendanceStatus::ON_LEAVE,
                    'leave_request_id' => $leave->id,
                    'verification_score' => 100,
                ]);
                $markedOnLeave++;
                continue;
            }

            AttendanceRecord::create([
                'user_id' => $user->id,
                'work_date' => $workDate,
                'work_type_snapshot' => $workTypeVal,
                'status' => AttendanceStatus::ABSENT,
                'verification_score' => 100,
            ]);
            $markedAbsent++;
        }

        return [
            'work_date' => $workDate,
            'is_holiday' => false,
            'marked_absent' => $markedAbsent,
            'marked_on_leave' => $markedOnLeave,
            'skipped' => $skipped,
        ];
    }
}
