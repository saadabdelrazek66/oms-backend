<?php

namespace App\Modules\Leaves\Services;

use App\Models\User;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveType;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Validation\ValidationException;

class LeaveCalculatorService
{
    public function __construct(
        protected LeaveWorkScheduleService $scheduleService
    ) {}

    /**
     * Compute working days, excluded weekends/holidays, and snapshot for a leave date range.
     *
     * @return array{
     *     start_date: string,
     *     end_date: string,
     *     is_half_day: bool,
     *     calendar_days_count: int,
     *     working_days_count: string,
     *     working_dates: array<int, string>,
     *     weekend_dates: array<int, string>,
     *     holiday_dates: array<int, array{date: string, name: string}>,
     *     excluded_days_snapshot: array<int, array{date: string, type: string, label: string}>,
     *     effective_weekend_days: array<int, string>,
     *     effective_weekend_labels: array<int, string>,
     *     schedule_source: string,
     *     schedule_source_label: string
     * }
     */
    public function calculateDays(
        User $user,
        LeaveType $leaveType,
        Carbon|string $startDate,
        Carbon|string $endDate,
        bool $isHalfDay = false
    ): array {
        $start = ($startDate instanceof Carbon ? $startDate->copy() : Carbon::parse($startDate))->startOfDay();
        $end = ($endDate instanceof Carbon ? $endDate->copy() : Carbon::parse($endDate))->startOfDay();

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'end_date' => ['تاريخ نهاية الإجازة يجب أن يكون مساوياً أو لاحقاً لتاريخ البداية.'],
            ]);
        }

        $schedule = $this->scheduleService->getUserSchedule($user);
        $weekendSet = array_flip($schedule['weekend_days']);
        $holidaysByDate = $this->resolveHolidaysInRange($start, $end);

        $period = CarbonPeriod::create($start, $end);
        $calendarDaysCount = 0;
        $workingDates = [];
        $weekendDates = [];
        $holidayDates = [];
        $excludedSnapshot = [];

        foreach ($period as $day) {
            $calendarDaysCount++;
            $dateStr = $day->format('Y-m-d');
            $dayName = strtolower($day->format('l'));

            $isWeekend = !$leaveType->counts_weekends && isset($weekendSet[$dayName]);
            if ($isWeekend) {
                $weekendDates[] = $dateStr;
                $excludedSnapshot[] = [
                    'date' => $dateStr,
                    'type' => 'weekend',
                    'label' => LeaveWorkScheduleService::DAY_LABELS_AR[$dayName] ?? $dayName,
                ];
                continue;
            }

            $holidayName = !$leaveType->counts_holidays ? ($holidaysByDate[$dateStr] ?? null) : null;
            if ($holidayName !== null) {
                $holidayDates[] = [
                    'date' => $dateStr,
                    'name' => $holidayName,
                ];
                $excludedSnapshot[] = [
                    'date' => $dateStr,
                    'type' => 'holiday',
                    'label' => $holidayName,
                ];
                continue;
            }

            $workingDates[] = $dateStr;
        }

        $workingCount = (float) count($workingDates);

        if ($isHalfDay) {
            if ($calendarDaysCount !== 1) {
                throw ValidationException::withMessages([
                    'is_half_day' => ['نصف اليوم متاح فقط عند اختيار يوم واحد (تاريخ البداية مطابق لتاريخ النهاية).'],
                ]);
            }
            if (!$leaveType->allow_half_day) {
                throw ValidationException::withMessages([
                    'is_half_day' => ["نوع الإجازة ({$leaveType->name}) لا يدعم نظام نصف اليوم."],
                ]);
            }
            if ($workingCount >= 1.0) {
                $workingCount = 0.5;
            }
        }

        return [
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $end->format('Y-m-d'),
            'is_half_day' => $isHalfDay,
            'calendar_days_count' => $calendarDaysCount,
            'working_days_count' => number_format($workingCount, 2, '.', ''),
            'working_dates' => $workingDates,
            'weekend_dates' => $weekendDates,
            'holiday_dates' => $holidayDates,
            'excluded_days_snapshot' => $excludedSnapshot,
            'effective_weekend_days' => $schedule['weekend_days'],
            'effective_weekend_labels' => $schedule['weekend_days_labels'],
            'schedule_source' => $schedule['source'],
            'schedule_source_label' => $schedule['source_label'],
        ];
    }

    /**
     * Resolve exact and annual-recurring holidays keyed by Y-m-d inside [start, end].
     *
     * @return array<string, string>
     */
    public function resolveHolidaysInRange(Carbon $start, Carbon $end): array
    {
        $map = [];

        $exact = LeaveHoliday::query()
            ->whereBetween('holiday_date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->get(['name', 'holiday_date']);

        foreach ($exact as $holiday) {
            $key = $holiday->holiday_date instanceof Carbon
                ? $holiday->holiday_date->format('Y-m-d')
                : Carbon::parse($holiday->holiday_date)->format('Y-m-d');
            $map[$key] = (string) $holiday->name;
        }

        $recurring = LeaveHoliday::query()
            ->where('is_recurring', true)
            ->get(['name', 'holiday_date']);

        if ($recurring->isNotEmpty()) {
            $years = range((int) $start->year, (int) $end->year);
            foreach ($recurring as $holiday) {
                $baseDate = $holiday->holiday_date instanceof Carbon
                    ? $holiday->holiday_date
                    : Carbon::parse($holiday->holiday_date);
                $monthDay = $baseDate->format('m-d');

                foreach ($years as $year) {
                    $candidateStr = "{$year}-{$monthDay}";
                    if ($candidateStr >= $start->format('Y-m-d') && $candidateStr <= $end->format('Y-m-d')) {
                        $map[$candidateStr] = $map[$candidateStr] ?? (string) $holiday->name;
                    }
                }
            }
        }

        return $map;
    }
}
