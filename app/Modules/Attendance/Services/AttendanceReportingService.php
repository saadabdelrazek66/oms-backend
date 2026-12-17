<?php

namespace App\Modules\Attendance\Services;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Models\AttendanceMonthLock;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Leaves\Enums\LeaveDeductionSource;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Services\LeaveCalculatorService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

class AttendanceReportingService
{
    public function __construct(
        protected LeaveCalculatorService $leaveCalculatorService
    ) {}

    /**
     * Build a monthly attendance, lateness, unpaid leave, and trust-score report per employee
     * ready for HR review and Payroll integration.
     *
     * @return array<string, mixed>
     */
    public function getMonthlySummary(
        string $month,
        ?int $departmentId = null,
        ?int $userId = null,
        ?Carbon $referenceNow = null
    ): array {
        $now = $referenceNow ? $referenceNow->copy() : now();
        $monthStart = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $evalEnd = $monthEnd->gt($now) ? $now->copy()->startOfDay() : $monthEnd->copy()->startOfDay();

        $holidays = $this->leaveCalculatorService->resolveHolidaysInRange($monthStart, $monthEnd);

        $usersQuery = User::query()
            ->where(function ($q) use ($monthStart) {
                $q->whereNull('users.archived_at')
                    ->orWhere('users.archived_at', '>', $monthStart);
            })
            ->with('departments:id,name,weekend_days')
            ->where(function ($q) use ($userId) {
                $q->whereIn('work_type', [WorkType::ONSITE->value, WorkType::REMOTE->value]);
                if ($userId) {
                    $q->orWhere('id', $userId);
                }
            })
            ->select(['id', 'name', 'job_title', 'work_type', 'daily_work_hours', 'working_days', 'hire_date', 'salary']);

        if ($userId) {
            $usersQuery->where('id', $userId);
        }

        if ($departmentId) {
            $usersQuery->whereHas('departments', fn ($q) => $q->where('departments.id', $departmentId));
        }

        $users = $usersQuery->orderBy('name')->get();
        $userIds = $users->pluck('id')->all();

        $recordsByUser = AttendanceRecord::query()
            ->whereIn('user_id', $userIds)
            ->whereBetween('work_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->with([
                'fraudFlags' => fn ($q) => $q->where('is_resolved', false)
                    ->where('flag_type', '!=', FraudFlagType::IDLE_TIMEOUT->value),
            ])
            ->get()
            ->groupBy('user_id');

        $leavesByUser = LeaveRequest::query()
            ->whereIn('user_id', $userIds)
            ->where('status', LeaveRequestStatus::APPROVED->value)
            ->whereDate('start_date', '<=', $monthEnd->toDateString())
            ->whereDate('end_date', '>=', $monthStart->toDateString())
            ->with('leaveType:id,name,deduction_source')
            ->get()
            ->groupBy('user_id');

        $policy = AttendancePolicy::current();
        $absenceFactor = (float) ($policy->unexcused_absence_deduction_days ?? 1.0);
        $lateEnabled = (bool) ($policy->late_deduction_enabled ?? false);
        $freeLateMinutes = max(0, (int) ($policy->late_monthly_free_minutes ?? 45));
        $unitMinutes = max(5, (int) ($policy->late_minutes_per_deduction_unit ?? 60));
        $unitHours = max(0.0, (float) ($policy->late_deduction_unit_hours ?? 1.0));

        $rows = [];
        $totals = [
            'employees_count' => $users->count(),
            'total_worked_hours' => 0.0,
            'total_late_minutes' => 0,
            'total_early_leave_minutes' => 0,
            'total_approved_overtime_minutes' => 0,
            'total_absent_days' => 0,
            'total_unpaid_leave_days' => 0.0,
            'total_incomplete_days' => 0,
            'total_unresolved_flags' => 0,
            'total_attendance_deduction_estimate' => 0.0,
        ];

        foreach ($users as $emp) {
            $empRecords = $recordsByUser->get($emp->id, collect());
            $recordsByDate = $empRecords->keyBy(
                fn (AttendanceRecord $rec) => $rec->work_date->toDateString()
            );
            $empLeaves = $leavesByUser->get($emp->id, collect());

            $scheduledWorkingDays = 0;
            $explicitAbsent = 0;
            $inferredAbsent = 0;
            $paidLeaveDays = 0.0;
            $unpaidLeaveDays = 0.0;

            if ($evalEnd->gte($monthStart)) {
                $hireDate = $emp->hire_date ? Carbon::parse($emp->hire_date)->startOfDay() : null;

                foreach (CarbonPeriod::create($monthStart, $evalEnd) as $day) {
                    $dateStr = $day->toDateString();
                    if ($hireDate && $day->lt($hireDate)) {
                        continue;
                    }
                    if (isset($holidays[$dateStr]) || !$emp->isWorkingDay($day)) {
                        continue;
                    }

                    $scheduledWorkingDays++;

                    /** @var ?LeaveRequest $coveringLeave */
                    $coveringLeave = $empLeaves->first(function (LeaveRequest $lr) use ($dateStr) {
                        $s = Carbon::parse($lr->start_date)->toDateString();
                        $e = Carbon::parse($lr->end_date)->toDateString();

                        return $dateStr >= $s && $dateStr <= $e;
                    });

                    if ($coveringLeave) {
                        $dayWeight = $coveringLeave->is_half_day ? 0.5 : 1.0;
                        $isUnpaid = $coveringLeave->leaveType?->deduction_source === LeaveDeductionSource::UNPAID;
                        if ($isUnpaid) {
                            $unpaidLeaveDays += $dayWeight;
                        } else {
                            $paidLeaveDays += $dayWeight;
                        }
                    }

                    /** @var ?AttendanceRecord $rec */
                    $rec = $recordsByDate->get($dateStr);
                    if ($rec) {
                        if ($rec->status === AttendanceStatus::ABSENT) {
                            $explicitAbsent++;
                        }
                    } elseif ($day->lt($now->copy()->startOfDay()) && (!$coveringLeave || $coveringLeave->is_half_day)) {
                        $inferredAbsent += ($coveringLeave && $coveringLeave->is_half_day) ? 0.5 : 1.0;
                    }
                }
            }

            $presentDays = $empRecords->filter(fn (AttendanceRecord $r) => $r->check_in_at !== null && in_array(
                $r->status instanceof AttendanceStatus ? $r->status->value : (string) $r->status,
                [AttendanceStatus::PRESENT->value, AttendanceStatus::LATE->value, AttendanceStatus::HALF_DAY_LEAVE->value],
                true
            ))->count();

            $lateDays = $empRecords->where('late_minutes', '>', 0)->count();
            $todayStr = $now->toDateString();
            $incompleteDays = $empRecords->filter(function (AttendanceRecord $r) use ($todayStr) {
                if ($r->status === AttendanceStatus::INCOMPLETE) {
                    return true;
                }

                return $r->check_in_at !== null
                    && $r->check_out_at === null
                    && $r->resolved_at === null
                    && $r->work_date
                    && $r->work_date->toDateString() < $todayStr;
            })->count();

            $totalLateMinutes = (int) $empRecords->sum('late_minutes');
            $totalEarlyLeaveMinutes = (int) $empRecords->sum('early_leave_minutes');
            $totalApprovedOvertimeMinutes = (int) $empRecords
                ->where('overtime_approved', true)
                ->sum('overtime_minutes');
            $totalWorkedMinutes = (int) $empRecords->sum('worked_minutes');
            $totalWorkedHours = round($totalWorkedMinutes / 60, 2);
            $totalBreakMinutes = (int) $empRecords->sum('break_minutes');
            $totalIdleMinutes = 0;
            $unresolvedFlagsCount = (int) $empRecords->sum(fn (AttendanceRecord $r) => $r->fraudFlags->count());

            $scoredRecords = $empRecords->whereNotNull('check_in_at');
            $avgScore = $scoredRecords->isNotEmpty()
                ? (int) round($scoredRecords->avg('verification_score'))
                : 100;

            $totalAbsent = $explicitAbsent + $inferredAbsent;
            $exemptedAbsentDays = $empRecords
                ->where('status', AttendanceStatus::ABSENT)
                ->where('penalty_exempted', true)
                ->count();
            $chargeableAbsentDays = max(0, $totalAbsent - $exemptedAbsentDays);

            $nonExemptRecords = $empRecords->where('penalty_exempted', false);
            $chargeableLateMinutes = (int) $nonExemptRecords->sum('late_minutes');
            $chargeableEarlyMinutes = (int) $nonExemptRecords->sum('early_leave_minutes');
            $billableLatenessMinutes = max(0, ($chargeableLateMinutes + $chargeableEarlyMinutes) - $freeLateMinutes);

            $salaryFloat = $emp->salary ? (float) $emp->salary : 0.0;
            $dailyRate = $salaryFloat > 0 ? ($salaryFloat / 30.0) : 0.0;
            $hourlyRate = $dailyRate > 0 ? ($dailyRate / max(1.0, (float) $emp->getDailyCapacity())) : 0.0;

            $absenceDeductionEstimate = $dailyRate > 0
                ? round($chargeableAbsentDays * $absenceFactor * $dailyRate, 2)
                : 0.0;
            $latenessDeductionHours = ($lateEnabled && $billableLatenessMinutes > 0)
                ? round(($billableLatenessMinutes / $unitMinutes) * $unitHours, 2)
                : 0.0;
            $latenessDeductionEstimate = ($hourlyRate > 0 && $latenessDeductionHours > 0)
                ? round($latenessDeductionHours * $hourlyRate, 2)
                : 0.0;
            $totalAttendanceDeduction = round($absenceDeductionEstimate + $latenessDeductionEstimate, 2);

            $workTypeVal = $emp->work_type instanceof WorkType
                ? $emp->work_type->value
                : (string) ($emp->work_type ?: WorkType::ONSITE->value);

            $rows[] = [
                'user' => [
                    'id' => $emp->id,
                    'name' => $emp->name,
                    'job_title' => $emp->job_title,
                    'work_type' => $workTypeVal,
                    'departments' => $emp->departments->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values(),
                ],
                'scheduled_working_days' => $scheduledWorkingDays,
                'present_days' => $presentDays,
                'late_days' => $lateDays,
                'total_late_minutes' => $totalLateMinutes,
                'total_early_leave_minutes' => $totalEarlyLeaveMinutes,
                'total_approved_overtime_minutes' => $totalApprovedOvertimeMinutes,
                'absent_days' => $totalAbsent,
                'exempted_absent_days' => $exemptedAbsentDays,
                'chargeable_absent_days' => $chargeableAbsentDays,
                'chargeable_late_minutes' => $chargeableLateMinutes,
                'chargeable_early_leave_minutes' => $chargeableEarlyMinutes,
                'billable_lateness_minutes' => $billableLatenessMinutes,
                'absence_deduction_estimate' => $absenceDeductionEstimate,
                'lateness_deduction_estimate' => $latenessDeductionEstimate,
                'total_attendance_deduction_estimate' => $totalAttendanceDeduction,
                'paid_leave_days' => $paidLeaveDays,
                'unpaid_leave_days' => $unpaidLeaveDays,
                'incomplete_days' => $incompleteDays,
                'total_worked_minutes' => $totalWorkedMinutes,
                'total_worked_hours' => $totalWorkedHours,
                'total_break_minutes' => $totalBreakMinutes,
                'total_idle_minutes' => $totalIdleMinutes,
                'avg_verification_score' => $avgScore,
                'unresolved_flags_count' => $unresolvedFlagsCount,
            ];

            $totals['total_worked_hours'] = round($totals['total_worked_hours'] + $totalWorkedHours, 2);
            $totals['total_late_minutes'] += $totalLateMinutes;
            $totals['total_early_leave_minutes'] += $totalEarlyLeaveMinutes;
            $totals['total_approved_overtime_minutes'] += $totalApprovedOvertimeMinutes;
            $totals['total_absent_days'] += $totalAbsent;
            $totals['total_unpaid_leave_days'] += $unpaidLeaveDays;
            $totals['total_incomplete_days'] += $incompleteDays;
            $totals['total_unresolved_flags'] += $unresolvedFlagsCount;
            $totals['total_attendance_deduction_estimate'] = round($totals['total_attendance_deduction_estimate'] + $totalAttendanceDeduction, 2);
        }

        $activeLock = AttendanceMonthLock::findActiveForMonth($month);

        return [
            'month' => $month,
            'period_start' => $monthStart->toDateString(),
            'period_end' => $monthEnd->toDateString(),
            'holidays_count' => count($holidays),
            'month_lock' => $activeLock ? [
                'is_locked' => true,
                'locked_at' => $activeLock->locked_at,
                'locked_by' => $activeLock->lockedBy?->only(['id', 'name']),
                'notes' => $activeLock->notes,
            ] : [
                'is_locked' => false,
                'locked_at' => null,
                'locked_by' => null,
                'notes' => null,
            ],
            'totals' => $totals,
            'employees' => $rows,
        ];
    }
}
