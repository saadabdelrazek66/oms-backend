<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialExpenseAllocation;
use App\Modules\Finance\Models\FinancialTransaction;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ExpenseAmortizationService
{
    /**
     * Normalize cycle and months based on explicit input or category defaults.
     *
     * @return array{expense_cycle: string, allocation_months: int}
     */
    public function normalizeCycleAndMonths(
        ?string $cycleValue,
        ?int $monthsInput = null,
        ?FinancialCategory $category = null
    ): array {
        $resolvedCycleValue = $cycleValue
            ?? ($category?->default_expense_cycle instanceof ExpenseCycle
                ? $category->default_expense_cycle->value
                : $category?->default_expense_cycle)
            ?? ExpenseCycle::UNSCHEDULED->value;

        $cycle = ExpenseCycle::tryFrom((string) $resolvedCycleValue) ?? ExpenseCycle::UNSCHEDULED;

        if ($cycle === ExpenseCycle::CUSTOM) {
            $months = $monthsInput
                ?: (int) ($category?->default_allocation_months ?: 1);
            $months = max(1, min(120, $months));
        } elseif ($cycle === ExpenseCycle::UNSCHEDULED || $cycle === ExpenseCycle::MONTHLY) {
            $months = 1;
        } else {
            $months = $cycle->defaultMonths();
        }

        return [
            'expense_cycle' => $cycle->value,
            'allocation_months' => $months,
        ];
    }

    /**
     * Resolve amortization attributes when creating a transaction.
     *
     * @return array{expense_cycle: ?string, allocation_months: int, allocation_start_month: ?string}
     */
    public function resolveAttributesForCreate(array $data, TransactionType $type): array
    {
        if ($type !== TransactionType::EXPENSE) {
            return [
                'expense_cycle' => null,
                'allocation_months' => 1,
                'allocation_start_month' => null,
            ];
        }

        $category = !empty($data['category_id']) ? FinancialCategory::find($data['category_id']) : null;
        $cycleInput = $data['expense_cycle'] ?? null;
        $monthsInput = isset($data['allocation_months']) ? (int) $data['allocation_months'] : null;

        $normalized = $this->normalizeCycleAndMonths($cycleInput, $monthsInput, $category);
        $startMonth = !empty($data['allocation_start_month'])
            ? (string) $data['allocation_start_month']
            : Carbon::parse($data['transaction_date'])->format('Y-m');

        return [
            'expense_cycle' => $normalized['expense_cycle'],
            'allocation_months' => $normalized['allocation_months'],
            'allocation_start_month' => $startMonth,
        ];
    }

    /**
     * Resolve amortization attributes when updating an existing transaction.
     *
     * @return array{expense_cycle: ?string, allocation_months: int, allocation_start_month: ?string}
     */
    public function resolveAttributesForUpdate(
        FinancialTransaction $existing,
        array $data,
        TransactionType $newType
    ): array {
        if ($newType !== TransactionType::EXPENSE) {
            return [
                'expense_cycle' => null,
                'allocation_months' => 1,
                'allocation_start_month' => null,
            ];
        }

        $categoryChanged = isset($data['category_id']) && (int) $data['category_id'] !== (int) $existing->category_id;
        $categoryId = $data['category_id'] ?? $existing->category_id;
        $category = $categoryId ? FinancialCategory::find($categoryId) : null;

        $existingCycle = $existing->expense_cycle instanceof ExpenseCycle
            ? $existing->expense_cycle->value
            : $existing->expense_cycle;

        $cycleInput = array_key_exists('expense_cycle', $data)
            ? $data['expense_cycle']
            : ($categoryChanged && empty($existingCycle) ? null : ($existingCycle ?: null));

        $monthsInput = array_key_exists('allocation_months', $data)
            ? ($data['allocation_months'] !== null ? (int) $data['allocation_months'] : null)
            : ($cycleInput === ExpenseCycle::CUSTOM->value ? (int) ($existing->allocation_months ?: 1) : null);

        $normalized = $this->normalizeCycleAndMonths($cycleInput, $monthsInput, $category);

        $newTxDateStr = isset($data['transaction_date'])
            ? Carbon::parse($data['transaction_date'])->toDateString()
            : ($existing->transaction_date ? Carbon::parse($existing->transaction_date)->toDateString() : date('Y-m-d'));

        $oldTxMonth = $existing->transaction_date
            ? Carbon::parse($existing->transaction_date)->format('Y-m')
            : null;

        if (!empty($data['allocation_start_month'])) {
            $startMonth = (string) $data['allocation_start_month'];
        } elseif (isset($data['transaction_date']) && ($existing->allocation_start_month === null || $existing->allocation_start_month === $oldTxMonth)) {
            $startMonth = Carbon::parse($newTxDateStr)->format('Y-m');
        } else {
            $startMonth = $existing->allocation_start_month ?: Carbon::parse($newTxDateStr)->format('Y-m');
        }

        return [
            'expense_cycle' => $normalized['expense_cycle'],
            'allocation_months' => $normalized['allocation_months'],
            'allocation_start_month' => $startMonth,
        ];
    }

    /**
     * Split a decimal monetary string across N months so the sum matches the total to the exact cent.
     *
     * @return array<int, string>
     */
    public function splitAmountEqually(string $totalAmount, int $months): array
    {
        $months = max(1, $months);
        $normalizedTotal = number_format((float) $totalAmount, 2, '.', '');

        if ($months === 1) {
            return [$normalizedTotal];
        }

        $perMonth = bcdiv($normalizedTotal, (string) $months, 2);
        $installments = array_fill(0, $months - 1, $perMonth);
        $accumulated = bcmul($perMonth, (string) ($months - 1), 2);
        $installments[] = bcsub($normalizedTotal, $accumulated, 2);

        return $installments;
    }

    /**
     * Rebuild monthly expense allocations for the given transaction inside an active DB transaction.
     */
    public function syncAllocations(FinancialTransaction $transaction): void
    {
        FinancialExpenseAllocation::where('transaction_id', $transaction->id)->delete();

        $typeVal = $transaction->type instanceof TransactionType
            ? $transaction->type->value
            : (string) $transaction->type;

        if ($typeVal !== TransactionType::EXPENSE->value) {
            return;
        }

        $months = max(1, (int) ($transaction->allocation_months ?: 1));
        $txDate = Carbon::parse($transaction->transaction_date);
        $startMonthStr = $transaction->allocation_start_month ?: $txDate->format('Y-m');
        $startMonth = Carbon::createFromFormat('Y-m', $startMonthStr)->startOfMonth();

        $allocatedParts = $this->splitAmountEqually((string) $transaction->amount, $months);
        $baseParts = $this->splitAmountEqually((string) $transaction->amount_in_base_currency, $months);

        $statusVal = $transaction->status instanceof TransactionStatus
            ? $transaction->status->value
            : (string) $transaction->status;

        $now = now();
        $rows = [];

        for ($i = 0; $i < $months; $i++) {
            $monthCursor = $startMonth->copy()->addMonthsNoOverflow($i);
            $allocMonth = $monthCursor->format('Y-m');
            $installmentDate = ($i === 0 && $allocMonth === $txDate->format('Y-m'))
                ? $txDate->toDateString()
                : $monthCursor->copy()->startOfMonth()->toDateString();

            $rows[] = [
                'transaction_id' => $transaction->id,
                'category_id' => $transaction->category_id,
                'account_id' => $transaction->account_id,
                'allocation_month' => $allocMonth,
                'installment_date' => $installmentDate,
                'installment_number' => $i + 1,
                'total_installments' => $months,
                'currency' => $transaction->currency,
                'allocated_amount' => $allocatedParts[$i],
                'amount_in_base_currency' => $baseParts[$i],
                'status' => $statusVal,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        FinancialExpenseAllocation::insert($rows);
    }

    /**
     * Mark all allocations of a voided transaction as voided.
     */
    public function markVoided(FinancialTransaction $transaction): void
    {
        FinancialExpenseAllocation::where('transaction_id', $transaction->id)
            ->update(['status' => TransactionStatus::VOIDED->value]);
    }

    /**
     * Convert a monthly allocation row into a non-persisted FinancialTransaction projection
     * so transactions list, P&L reports, and Excel exports handle installments uniformly.
     */
    public function projectAllocationAsTransaction(
        FinancialExpenseAllocation $allocation,
        ?FinancialTransaction $parent = null
    ): FinancialTransaction {
        $parent = $parent ?: $allocation->transaction;

        /** @var FinancialTransaction $projected */
        $projected = $parent->replicate();
        $projected->id = $parent->id;
        $projected->created_at = $parent->created_at;
        $projected->updated_at = $parent->updated_at;
        $projected->amount = $allocation->allocated_amount;
        $projected->amount_in_base_currency = $allocation->amount_in_base_currency;
        $projected->transaction_date = $allocation->installment_date;

        // Preserve loaded relations from parent so resources/reports incur zero extra queries
        foreach (['category', 'account', 'entity', 'creator', 'voidedBy', 'project'] as $rel) {
            if ($parent->relationLoaded($rel)) {
                $projected->setRelation($rel, $parent->getRelation($rel));
            }
        }

        $projected->setAttribute('row_key', "alloc-{$allocation->id}");
        $projected->setAttribute('is_amortized_installment', true);
        $projected->setAttribute('allocation_id', $allocation->id);
        $projected->setAttribute('installment_number', (int) $allocation->installment_number);
        $projected->setAttribute('total_installments', (int) $allocation->total_installments);
        $projected->setAttribute('allocation_month', $allocation->allocation_month);
        $projected->setAttribute('original_amount', (string) $parent->amount);
        $projected->setAttribute('original_amount_in_base_currency', (string) $parent->amount_in_base_currency);
        $projected->setAttribute(
            'original_transaction_date',
            $parent->transaction_date ? Carbon::parse($parent->transaction_date)->format('Y-m-d') : null
        );

        return $projected;
    }

    /**
     * Fetch all completed recognized expenses (single-period + multi-month installments)
     * whose recognition date falls inside [$startDate, $endDate].
     *
     * @param  array<int, string|int>  $relations
     * @return Collection<int, FinancialTransaction>
     */
    public function getRecognizedPeriodExpenses(string $startDate, string $endDate, array $relations = []): Collection
    {
        $regular = FinancialTransaction::with($relations)
            ->where('type', TransactionType::EXPENSE)
            ->where('status', TransactionStatus::COMPLETED)
            ->where(function ($q) {
                $q->whereNull('allocation_months')
                    ->orWhere('allocation_months', '<=', 1);
            })
            ->whereBetween('transaction_date', [$startDate, $endDate])
            ->get();

        $txRelations = array_map(fn ($rel) => "transaction.{$rel}", $relations);

        $allocations = FinancialExpenseAllocation::with($txRelations)
            ->where('status', TransactionStatus::COMPLETED)
            ->whereBetween('installment_date', [$startDate, $endDate])
            ->whereHas('transaction', function ($q) {
                $q->where('type', TransactionType::EXPENSE)
                    ->where('status', TransactionStatus::COMPLETED)
                    ->where('allocation_months', '>', 1);
            })
            ->get()
            ->map(fn (FinancialExpenseAllocation $alloc) => $this->projectAllocationAsTransaction($alloc));

        return $regular->concat($allocations)
            ->sortBy([
                fn (FinancialTransaction $t) => $t->transaction_date ? Carbon::parse($t->transaction_date)->format('Y-m-d') : '',
                fn (FinancialTransaction $t) => (int) $t->id,
            ])
            ->values();
    }
}
