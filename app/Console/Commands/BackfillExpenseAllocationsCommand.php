<?php

namespace App\Console\Commands;

use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialExpenseAllocation;
use App\Modules\Finance\Models\FinancialTransaction;
use App\Modules\Finance\Services\ExpenseAmortizationService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillExpenseAllocationsCommand extends Command
{
    protected $signature = 'finance:backfill-expense-allocations
                            {--dry-run : Preview changes without modifying the database}';

    protected $description = 'Backfill expense cycle metadata and monthly allocation rows for historical expense transactions (idempotent).';

    public function handle(ExpenseAmortizationService $amortizationService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $scanned = 0;
        $updatedMeta = 0;
        $syncedAllocations = 0;

        FinancialTransaction::query()
            ->where('type', TransactionType::EXPENSE->value)
            ->orderBy('id')
            ->chunkById(100, function ($transactions) use (
                $amortizationService,
                $dryRun,
                &$scanned,
                &$updatedMeta,
                &$syncedAllocations
            ) {
                $existingCounts = FinancialExpenseAllocation::query()
                    ->whereIn('transaction_id', $transactions->pluck('id'))
                    ->selectRaw('transaction_id, COUNT(*) as cnt')
                    ->groupBy('transaction_id')
                    ->pluck('cnt', 'transaction_id');

                foreach ($transactions as $trx) {
                    $scanned++;
                    $dirty = false;

                    $currentCycle = $trx->expense_cycle instanceof ExpenseCycle
                        ? $trx->expense_cycle->value
                        : $trx->expense_cycle;

                    if (empty($currentCycle)) {
                        $trx->expense_cycle = ExpenseCycle::UNSCHEDULED->value;
                        $dirty = true;
                    }

                    $months = (int) ($trx->allocation_months ?: 0);
                    if ($months < 1) {
                        $trx->allocation_months = 1;
                        $months = 1;
                        $dirty = true;
                    }

                    if (empty($trx->allocation_start_month) && $trx->transaction_date) {
                        $trx->allocation_start_month = Carbon::parse($trx->transaction_date)->format('Y-m');
                        $dirty = true;
                    }

                    $currentAllocCount = (int) ($existingCounts[$trx->id] ?? 0);
                    $needsAllocSync = $currentAllocCount !== $months;

                    if (!$dirty && !$needsAllocSync) {
                        continue;
                    }

                    if ($dryRun) {
                        if ($dirty) {
                            $updatedMeta++;
                        }
                        if ($needsAllocSync) {
                            $syncedAllocations++;
                        }
                        continue;
                    }

                    DB::transaction(function () use (
                        $trx,
                        $dirty,
                        $needsAllocSync,
                        $amortizationService,
                        &$updatedMeta,
                        &$syncedAllocations
                    ) {
                        if ($dirty) {
                            $trx->save();
                            $updatedMeta++;
                        }

                        if ($needsAllocSync) {
                            $amortizationService->syncAllocations($trx);
                            $syncedAllocations++;
                        }
                    });
                }
            });

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$prefix}Scanned {$scanned} expense transaction(s). Metadata updated: {$updatedMeta}. Allocations synced: {$syncedAllocations}.");

        return self::SUCCESS;
    }
}
