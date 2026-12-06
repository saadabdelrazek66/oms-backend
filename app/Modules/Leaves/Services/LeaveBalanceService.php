<?php

namespace App\Modules\Leaves\Services;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Leaves\Enums\LeaveDeductionSource;
use App\Modules\Leaves\Enums\LeaveLedgerAction;
use App\Modules\Leaves\Models\LeaveBalance;
use App\Modules\Leaves\Models\LeaveBalanceLedger;
use App\Modules\Leaves\Models\LeaveType;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveBalanceService
{
    /**
     * Find the primary annual pool LeaveType (code = annual).
     */
    public function getAnnualLeaveType(): ?LeaveType
    {
        return LeaveType::query()
            ->where('code', 'annual')
            ->first()
            ?? LeaveType::query()
                ->where('deduction_source', LeaveDeductionSource::INDEPENDENT->value)
                ->ordered()
                ->first();
    }

    /**
     * Check whether an employee is eligible for a given LeaveType based on work_type.
     */
    public function isUserEligibleForType(User $user, LeaveType $leaveType): bool
    {
        $eligible = $leaveType->eligible_work_types;
        if (empty($eligible) || !is_array($eligible)) {
            return true;
        }

        $workType = $user->work_type instanceof WorkType
            ? $user->work_type->value
            : (string) ($user->work_type ?? '');

        if ($workType === '') {
            return true;
        }

        return in_array($workType, $eligible, true);
    }

    /**
     * Compute prorated allocation when hire_date falls inside the target year (rounded to 0.5 days).
     */
    public function calculateInitialAllocation(User $user, LeaveType $leaveType, int $year, bool $prorateNewHires = true): string
    {
        $baseDays = (float) $leaveType->default_annual_days;
        if ($baseDays <= 0 || !$leaveType->deduction_source || $leaveType->deduction_source === LeaveDeductionSource::UNPAID) {
            return '0.00';
        }

        if ($prorateNewHires && $user->hire_date) {
            $hireDate = $user->hire_date instanceof Carbon ? $user->hire_date->copy() : Carbon::parse($user->hire_date);
            if ((int) $hireDate->year > $year) {
                return '0.00';
            }

            if ((int) $hireDate->year === $year && !($hireDate->month === 1 && $hireDate->day === 1)) {
                $yearStart = Carbon::create($year, 1, 1)->startOfDay();
                $yearEnd = Carbon::create($year, 12, 31)->endOfDay();
                $totalDaysInYear = $yearStart->diffInDays($yearEnd) + 1;
                $remainingDays = $hireDate->startOfDay()->diffInDays($yearEnd) + 1;

                $raw = ($baseDays * $remainingDays) / $totalDaysInYear;
                $roundedHalf = round($raw * 2) / 2;

                return number_format(max(0, $roundedHalf), 2, '.', '');
            }
        }

        return number_format($baseDays, 2, '.', '');
    }

    /**
     * Ensure balance rows exist for a single user for the target year (idempotent).
     */
    public function ensureUserYearBalances(
        User $user,
        int $year,
        bool $prorateNewHires = true,
        ?int $actorId = null
    ): Collection {
        return DB::transaction(function () use ($user, $year, $prorateNewHires, $actorId) {
            $types = LeaveType::active()->ordered()->get();
            $existing = LeaveBalance::query()
                ->where('user_id', $user->id)
                ->where('year', $year)
                ->get()
                ->keyBy('leave_type_id');

            $createdCount = 0;

            foreach ($types as $type) {
                if ($existing->has($type->id)) {
                    continue;
                }

                if (!$this->isUserEligibleForType($user, $type)) {
                    continue;
                }

                $allocated = $this->calculateInitialAllocation($user, $type, $year, $prorateNewHires);

                $balance = LeaveBalance::create([
                    'user_id' => $user->id,
                    'leave_type_id' => $type->id,
                    'year' => $year,
                    'allocated_days' => $allocated,
                    'carried_over_days' => '0.00',
                    'adjusted_days' => '0.00',
                    'pending_days' => '0.00',
                    'used_days' => '0.00',
                ]);

                if (bccomp($allocated, '0.00', 2) !== 0) {
                    $this->recordLedger(
                        $balance,
                        LeaveLedgerAction::ALLOCATE,
                        $allocated,
                        'تهيئة رصيد العام ' . $year,
                        null,
                        $actorId
                    );
                }

                $existing->put($type->id, $balance);
                $createdCount++;
            }

            return $existing->values();
        });
    }

    /**
     * Bulk-initialize missing balances for all (or selected) eligible employees for a year.
     *
     * @param  array<int, int>  $userIds
     * @return array{year: int, employees_processed: int, balances_created: int}
     */
    public function initializeYearForAllEmployees(
        int $year,
        bool $prorateNewHires = true,
        array $userIds = [],
        ?int $actorId = null
    ): array {
        $query = User::query()->orderBy('id');
        if (!empty($userIds)) {
            $query->whereIn('id', array_map('intval', $userIds));
        }

        $users = $query->get();
        $created = 0;

        foreach ($users as $user) {
            $before = LeaveBalance::where('user_id', $user->id)->where('year', $year)->count();
            $this->ensureUserYearBalances($user, $year, $prorateNewHires, $actorId);
            $after = LeaveBalance::where('user_id', $user->id)->where('year', $year)->count();
            $created += max(0, $after - $before);
        }

        return [
            'year' => $year,
            'employees_processed' => $users->count(),
            'balances_created' => $created,
        ];
    }

    /**
     * Adjust a single balance's adjusted_days delta with strict floor validation and audit ledger.
     */
    public function adjustBalance(
        LeaveBalance $balance,
        string $delta,
        string $reason,
        ?int $actorId = null
    ): LeaveBalance {
        return DB::transaction(function () use ($balance, $delta, $reason, $actorId) {
            $locked = LeaveBalance::lockForUpdate()->with('leaveType')->findOrFail($balance->id);
            $deltaStr = number_format((float) $delta, 2, '.', '');

            if (bccomp($deltaStr, '0.00', 2) === 0) {
                throw ValidationException::withMessages([
                    'days_delta' => ['قيمة التسوية يجب أن تكون مختلفة عن الصفر.'],
                ]);
            }

            $newAdjusted = bcadd(number_format((float) $locked->adjusted_days, 2, '.', ''), $deltaStr, 2);
            $newTotal = bcadd(
                bcadd(
                    number_format((float) $locked->allocated_days, 2, '.', ''),
                    number_format((float) $locked->carried_over_days, 2, '.', ''),
                    2
                ),
                $newAdjusted,
                2
            );

            $lockedObligated = bcadd(
                number_format((float) $locked->used_days, 2, '.', ''),
                number_format((float) $locked->pending_days, 2, '.', ''),
                2
            );

            if (bccomp($newTotal, $lockedObligated, 2) === -1) {
                throw ValidationException::withMessages([
                    'days_delta' => ["لا يمكن خفض إجمالي الرصيد ({$newTotal} يوم) ليصبح أقل من الأيام المستخدمة والمحجوزة بالفعل ({$lockedObligated} يوم)."],
                ]);
            }

            $locked->adjusted_days = $newAdjusted;
            $locked->save();

            $this->recordLedger(
                $locked,
                LeaveLedgerAction::MANUAL_ADJUST,
                $deltaStr,
                trim($reason),
                null,
                $actorId
            );

            return $locked->fresh(['user:id,name,job_title', 'leaveType']);
        });
    }

    /**
     * Update allocated_days or carried_over_days on an employee balance safely.
     */
    public function updateAllocationOrCarryOver(
        LeaveBalance $balance,
        array $data,
        ?int $actorId = null
    ): LeaveBalance {
        return DB::transaction(function () use ($balance, $data, $actorId) {
            $locked = LeaveBalance::lockForUpdate()->with('leaveType')->findOrFail($balance->id);

            $oldTotal = $locked->total_entitlement;
            $newAllocated = array_key_exists('allocated_days', $data)
                ? number_format((float) $data['allocated_days'], 2, '.', '')
                : number_format((float) $locked->allocated_days, 2, '.', '');
            $newCarry = array_key_exists('carried_over_days', $data)
                ? number_format((float) $data['carried_over_days'], 2, '.', '')
                : number_format((float) $locked->carried_over_days, 2, '.', '');
            $adjusted = number_format((float) $locked->adjusted_days, 2, '.', '');

            $newTotal = bcadd(bcadd($newAllocated, $newCarry, 2), $adjusted, 2);
            $obligated = bcadd(
                number_format((float) $locked->used_days, 2, '.', ''),
                number_format((float) $locked->pending_days, 2, '.', ''),
                2
            );

            if (bccomp($newTotal, $obligated, 2) === -1) {
                throw ValidationException::withMessages([
                    'allocated_days' => ["إجمالي الرصيد ({$newTotal} يوم) لا يمكن أن يقل عن الأيام المستخدمة والمحجوزة ({$obligated} يوم)."],
                ]);
            }

            $locked->allocated_days = $newAllocated;
            $locked->carried_over_days = $newCarry;
            $locked->save();

            $diff = bcsub($newTotal, $oldTotal, 2);
            if (bccomp($diff, '0.00', 2) !== 0) {
                $this->recordLedger(
                    $locked,
                    LeaveLedgerAction::MANUAL_ADJUST,
                    $diff,
                    trim((string) ($data['reason'] ?? 'تحديث المخصص السنوي أو المرحل')),
                    null,
                    $actorId
                );
            }

            return $locked->fresh(['user:id,name,job_title', 'leaveType']);
        });
    }

    /**
     * Build segmented balance cards for an employee for a given year,
     * factoring shared Annual pool caps for FROM_ANNUAL sub-types like Casual leave.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getSegmentedBalancesForUser(User $user, int $year): array
    {
        $balances = LeaveBalance::query()
            ->with('leaveType')
            ->where('user_id', $user->id)
            ->where('year', $year)
            ->get();

        if ($balances->isEmpty()) {
            $this->ensureUserYearBalances($user, $year, true, null);
            $balances = LeaveBalance::query()
                ->with('leaveType')
                ->where('user_id', $user->id)
                ->where('year', $year)
                ->get();
        }

        $annualType = $this->getAnnualLeaveType();
        $annualBalance = $annualType
            ? $balances->firstWhere('leave_type_id', $annualType->id)
            : null;
        $annualAvailable = $annualBalance ? $annualBalance->available_days : '0.00';

        return $balances
            ->sortBy(fn (LeaveBalance $b) => (int) ($b->leaveType?->sort_order ?? 999))
            ->values()
            ->map(function (LeaveBalance $bal) use ($annualAvailable) {
                $type = $bal->leaveType;
                $source = $type?->deduction_source instanceof LeaveDeductionSource
                    ? $type->deduction_source
                    : LeaveDeductionSource::tryFrom((string) $type?->deduction_source);

                $rawAvailable = $bal->available_days;
                $effectiveAvailable = $rawAvailable;

                if ($source === LeaveDeductionSource::FROM_ANNUAL) {
                    $effectiveAvailable = bccomp($rawAvailable, $annualAvailable, 2) === -1
                        ? $rawAvailable
                        : $annualAvailable;
                    if (bccomp($effectiveAvailable, '0.00', 2) === -1) {
                        $effectiveAvailable = '0.00';
                    }
                } elseif ($source === LeaveDeductionSource::UNPAID) {
                    $effectiveAvailable = null;
                }

                return [
                    'id' => $bal->id,
                    'year' => $bal->year,
                    'leave_type_id' => $bal->leave_type_id,
                    'leave_type' => $type ? [
                        'id' => $type->id,
                        'code' => $type->code,
                        'name' => $type->name,
                        'description' => $type->description,
                        'color' => $type->color,
                        'deduction_source' => $source?->value ?? LeaveDeductionSource::INDEPENDENT->value,
                        'deduction_source_label' => $source?->labelAr() ?? '',
                        'min_notice_days' => (int) $type->min_notice_days,
                        'allow_backdated_days' => (int) $type->allow_backdated_days,
                        'max_consecutive_days' => $type->max_consecutive_days,
                        'requires_attachment' => (bool) $type->requires_attachment,
                        'attachment_after_days' => $type->attachment_after_days,
                        'allow_half_day' => (bool) $type->allow_half_day,
                        'is_paid' => (bool) $type->is_paid,
                    ] : null,
                    'allocated_days' => number_format((float) $bal->allocated_days, 2, '.', ''),
                    'carried_over_days' => number_format((float) $bal->carried_over_days, 2, '.', ''),
                    'adjusted_days' => number_format((float) $bal->adjusted_days, 2, '.', ''),
                    'total_entitlement' => $bal->total_entitlement,
                    'pending_days' => number_format((float) $bal->pending_days, 2, '.', ''),
                    'used_days' => number_format((float) $bal->used_days, 2, '.', ''),
                    'available_days' => $rawAvailable,
                    'effective_available_days' => $effectiveAvailable,
                ];
            })
            ->all();
    }

    /**
     * List balances for HR / management view filtered by year, user, or leave type.
     */
    public function listAllBalances(int $year, array $filters = []): Collection
    {
        $query = LeaveBalance::query()
            ->with([
                'user:id,name,job_title,work_type',
                'user.departments:id,name',
                'leaveType:id,code,name,color,deduction_source,sort_order',
            ])
            ->where('year', $year);

        if (!empty($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        if (!empty($filters['leave_type_id'])) {
            $query->where('leave_type_id', (int) $filters['leave_type_id']);
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->whereHas('user', fn ($q) => $q->where('name', 'like', "%{$search}%")
                ->orWhere('job_title', 'like', "%{$search}%"));
        }

        return $query->orderBy('user_id')->orderBy('leave_type_id')->get();
    }

    /**
     * Paginated audit ledger of balance movements.
     */
    public function listLedgers(array $filters = []): LengthAwarePaginator
    {
        $query = LeaveBalanceLedger::query()
            ->with([
                'user:id,name',
                'leaveType:id,code,name,color',
                'creator:id,name',
                'leaveRequest:id,request_number',
            ])
            ->latest('id');

        if (!empty($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        if (!empty($filters['year'])) {
            $query->where('year', (int) $filters['year']);
        }

        if (!empty($filters['leave_type_id'])) {
            $query->where('leave_type_id', (int) $filters['leave_type_id']);
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 20), 5), 100);

        return $query->paginate($perPage);
    }

    public function recordLedger(
        LeaveBalance $balance,
        LeaveLedgerAction $action,
        string $daysDelta,
        ?string $reason = null,
        ?int $leaveRequestId = null,
        ?int $actorId = null
    ): LeaveBalanceLedger {
        return LeaveBalanceLedger::create([
            'leave_balance_id' => $balance->id,
            'user_id' => $balance->user_id,
            'leave_type_id' => $balance->leave_type_id,
            'year' => $balance->year,
            'action' => $action->value,
            'days_delta' => number_format((float) $daysDelta, 2, '.', ''),
            'balance_after' => $balance->available_days,
            'leave_request_id' => $leaveRequestId,
            'reason' => $reason,
            'created_by' => $actorId,
            'created_at' => now(),
        ]);
    }
}
