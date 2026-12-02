<?php

namespace App\Modules\Finance\Services;

use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialRecurringObligation;
use App\Modules\Finance\Models\FinancialTransaction;
use Illuminate\Support\Facades\DB;

class FinancialReportService
{
    /**
     * تقرير الأرباح والخسائر (Profit & Loss / P&L) لفترة زمنية محددة
     */
    public function getProfitAndLoss(string $startDate, string $endDate): array
    {
        $incomes = FinancialTransaction::with('category')
            ->where('type', TransactionType::INCOME)
            ->where('status', TransactionStatus::COMPLETED)
            ->whereBetween('transaction_date', [$startDate, $endDate])
            ->get();

        $expenses = app(ExpenseAmortizationService::class)
            ->getRecognizedPeriodExpenses($startDate, $endDate, ['category']);

        $cashExpense = number_format(
            (float) FinancialTransaction::where('type', TransactionType::EXPENSE)
                ->where('status', TransactionStatus::COMPLETED)
                ->whereBetween('transaction_date', [$startDate, $endDate])
                ->sum('amount_in_base_currency'),
            2,
            '.',
            ''
        );

        $totalIncome = '0.00';
        $totalExpense = '0.00';

        $incomeByCategory = [];
        $expenseByCategory = [];

        foreach ($incomes as $trx) {
            $amount = (string) $trx->amount_in_base_currency;
            $catId = $trx->category_id;
            $catName = $trx->category ? $trx->category->name : 'غير مصنف';
            $catColor = $trx->category ? $trx->category->color : '#94a3b8';
            $catIcon = $trx->category ? $trx->category->icon : '📁';

            $totalIncome = bcadd($totalIncome, $amount, 2);

            if (!isset($incomeByCategory[$catId])) {
                $incomeByCategory[$catId] = [
                    'category_id' => $catId,
                    'category_name' => $catName,
                    'color' => $catColor,
                    'icon' => $catIcon,
                    'total' => '0.00',
                    'count' => 0,
                ];
            }
            $incomeByCategory[$catId]['total'] = bcadd($incomeByCategory[$catId]['total'], $amount, 2);
            $incomeByCategory[$catId]['count']++;
        }

        foreach ($expenses as $trx) {
            $amount = (string) $trx->amount_in_base_currency;
            $catId = $trx->category_id;
            $catName = $trx->category ? $trx->category->name : 'غير مصنف';
            $catColor = $trx->category ? $trx->category->color : '#94a3b8';
            $catIcon = $trx->category ? $trx->category->icon : '📁';

            $totalExpense = bcadd($totalExpense, $amount, 2);

            if (!isset($expenseByCategory[$catId])) {
                $expenseByCategory[$catId] = [
                    'category_id' => $catId,
                    'category_name' => $catName,
                    'color' => $catColor,
                    'icon' => $catIcon,
                    'total' => '0.00',
                    'count' => 0,
                ];
            }
            $expenseByCategory[$catId]['total'] = bcadd($expenseByCategory[$catId]['total'], $amount, 2);
            $expenseByCategory[$catId]['count']++;
        }

        // صافي الربح / الخسارة
        $netProfit = bcsub($totalIncome, $totalExpense, 2);
        
        // حساب نسبة هامش الربح
        $profitMargin = '0.0';
        if ((float) $totalIncome > 0) {
            $profitMargin = number_format(((float) $netProfit / (float) $totalIncome) * 100, 1);
        }

        // تحويل المصفوفات وترتيبها
        $incomeBreakdown = array_values($incomeByCategory);
        usort($incomeBreakdown, fn($a, $b) => bccomp($b['total'], $a['total'], 2));

        $expenseBreakdown = array_values($expenseByCategory);
        usort($expenseBreakdown, fn($a, $b) => bccomp($b['total'], $a['total'], 2));

        // حساب النسبة المئوية لكل قسم من إجمالي الإيرادات
        $totalIncomeFloat = (float) $totalIncome;
        foreach ($incomeBreakdown as &$item) {
            $itemTotalFloat = (float) $item['total'];
            $item['percentage'] = $totalIncomeFloat > 0
                ? round(($itemTotalFloat / $totalIncomeFloat) * 100, 1)
                : 0.0;
        }
        unset($item);

        // حساب النسبة المئوية لكل قسم من إجمالي المصروفات
        $totalExpenseFloat = (float) $totalExpense;
        foreach ($expenseBreakdown as &$item) {
            $itemTotalFloat = (float) $item['total'];
            $item['percentage'] = $totalExpenseFloat > 0
                ? round(($itemTotalFloat / $totalExpenseFloat) * 100, 1)
                : 0.0;
        }
        unset($item);

        return [
            'period' => [
                'start_date' => $startDate,
                'end_date' => $endDate,
            ],
            'summary' => [
                'total_income' => $totalIncome,
                'total_expense' => $totalExpense,
                'cash_expense' => $cashExpense,
                'net_profit' => $netProfit,
                'profit_margin_percentage' => (float) $profitMargin,
                'is_profitable' => (float) $netProfit >= 0,
            ],
            'income_breakdown' => $incomeBreakdown,
            'expense_breakdown' => $expenseBreakdown,
        ];
    }

    /**
     * نظرة عامة على السيولة النقدية وأرصدة الخزائن والتدفق الشهري
     */
    public function getCashFlowOverview(): array
    {
        // 1. الأرصدة الحالية لجميع الخزائن والحسابات
        $accounts = FinancialAccount::where('is_active', true)->get();
        $totalLiquidity = '0.00';

        $accountsData = [];
        foreach ($accounts as $acc) {
            $balance = (string) $acc->current_balance;
            $totalLiquidity = bcadd($totalLiquidity, $balance, 2);

            $accountsData[] = [
                'id' => $acc->id,
                'name' => $acc->name,
                'type' => $acc->type->value,
                'type_label' => $acc->type->labelAr(),
                'currency' => $acc->currency,
                'current_balance' => $balance,
            ];
        }

        // 2. تحليل التدفق النقدي لآخر 6 أشهر
        $amortizationService = app(ExpenseAmortizationService::class);
        $monthlyTrends = [];
        for ($i = 5; $i >= 0; $i--) {
            $month = date('Y-m', strtotime("-{$i} months"));
            $startDate = "{$month}-01";
            $endDate = date('Y-m-t', strtotime($startDate));

            $income = number_format(
                (float) FinancialTransaction::where('status', TransactionStatus::COMPLETED)
                    ->where('type', TransactionType::INCOME)
                    ->whereBetween('transaction_date', [$startDate, $endDate])
                    ->sum('amount_in_base_currency'),
                2,
                '.',
                ''
            );

            $cashExpense = number_format(
                (float) FinancialTransaction::where('status', TransactionStatus::COMPLETED)
                    ->where('type', TransactionType::EXPENSE)
                    ->whereBetween('transaction_date', [$startDate, $endDate])
                    ->sum('amount_in_base_currency'),
                2,
                '.',
                ''
            );

            $recognizedExpenses = $amortizationService->getRecognizedPeriodExpenses($startDate, $endDate);
            $expense = '0.00';
            foreach ($recognizedExpenses as $expRow) {
                $expense = bcadd($expense, (string) $expRow->amount_in_base_currency, 2);
            }

            $monthlyTrends[] = [
                'month' => $month,
                'month_name_ar' => date('F Y', strtotime($startDate)),
                'income' => $income,
                'expense' => $expense,
                'cash_expense' => $cashExpense,
                'net' => bcsub($income, $expense, 2),
            ];
        }

        // 3. الالتزامات الدورية القادمة خلال الـ 30 يوماً القادمة
        $upcomingObligations = FinancialRecurringObligation::with(['category', 'account'])
            ->where('is_active', true)
            ->where('next_due_date', '<=', date('Y-m-d', strtotime('+30 days')))
            ->orderBy('next_due_date', 'asc')
            ->get();

        return [
            'total_liquidity' => $totalLiquidity,
            'accounts' => $accountsData,
            'monthly_trends' => $monthlyTrends,
            'upcoming_obligations' => $upcomingObligations,
        ];
    }
}
