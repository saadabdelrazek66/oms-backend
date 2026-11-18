<?php

namespace App\Modules\Finance\Services;

use App\Models\Client;
use App\Models\Project;
use App\Modules\Finance\Enums\RevenueNature;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialTransaction;

class ClientLedgerService
{
    /**
     * استخراج كشف الحساب المالي التفصيلي للعميل مع مؤشرات الأداء والتحليلات
     */
    public function getClientLedger(int $clientId, array $filters = []): array
    {
        $client = Client::findOrFail($clientId);

        $query = FinancialTransaction::with(['account', 'category', 'project'])
            ->where('entity_type', Client::class)
            ->where('entity_id', $clientId)
            ->where('type', TransactionType::INCOME);

        // فلاتر اختيارية
        if (!empty($filters['project_id'])) {
            $query->where('project_id', $filters['project_id']);
        }

        if (!empty($filters['revenue_nature'])) {
            $query->where('revenue_nature', $filters['revenue_nature']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['start_date'])) {
            $query->where('transaction_date', '>=', $filters['start_date']);
        }

        if (!empty($filters['end_date'])) {
            $query->where('transaction_date', '<=', $filters['end_date']);
        }

        $transactions = $query->orderBy('transaction_date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        // احتساب المؤشرات المالية بدقة سنتية عبر bcmath
        $totalPaidLifetime = '0.00';
        $totalPaidYear = '0.00';
        $totalPaidMonth = '0.00';
        $totalRetainers = '0.00';
        $totalProjectMilestones = '0.00';
        $lastPaymentDate = null;

        $currentYear = date('Y');
        $currentMonth = date('Y-m');

        foreach ($transactions as $trx) {
            if ($trx->status !== TransactionStatus::COMPLETED) {
                continue;
            }

            $amount = (string) $trx->amount;
            $totalPaidLifetime = bcadd($totalPaidLifetime, $amount, 2);

            $trxYear = date('Y', strtotime((string)$trx->transaction_date));
            $trxMonth = date('Y-m', strtotime((string)$trx->transaction_date));

            if ($trxYear === $currentYear) {
                $totalPaidYear = bcadd($totalPaidYear, $amount, 2);
            }

            if ($trxMonth === $currentMonth) {
                $totalPaidMonth = bcadd($totalPaidMonth, $amount, 2);
            }

            if ($trx->revenue_nature === RevenueNature::RETAINER) {
                $totalRetainers = bcadd($totalRetainers, $amount, 2);
            } elseif ($trx->revenue_nature === RevenueNature::PROJECT_MILESTONE) {
                $totalProjectMilestones = bcadd($totalProjectMilestones, $amount, 2);
            }

            if (!$lastPaymentDate || $trx->transaction_date > $lastPaymentDate) {
                $lastPaymentDate = $trx->transaction_date;
            }
        }

        // تفصيل المدفوعات حسب المشاريع إن وجدت
        $projectsBreakdown = [];
        $projectIds = $transactions->pluck('project_id')->filter()->unique();
        if ($projectIds->isNotEmpty()) {
            $projects = Project::whereIn('id', $projectIds)->get()->keyBy('id');
            foreach ($projectIds as $pId) {
                $projectTrx = $transactions->where('project_id', $pId)->where('status', TransactionStatus::COMPLETED);
                $projectTotal = '0.00';
                foreach ($projectTrx as $pt) {
                    $projectTotal = bcadd($projectTotal, (string) $pt->amount, 2);
                }

                $projectObj = $projects->get($pId);
                $projectsBreakdown[] = [
                    'project_id' => $pId,
                    'project_name' => $projectObj ? $projectObj->name : 'مشروع #' . $pId,
                    'project_status' => $projectObj ? $projectObj->status : 'unknown',
                    'total_collected' => $projectTotal,
                    'payments_count' => $projectTrx->count(),
                ];
            }
        }

        return [
            'client' => [
                'id' => $client->id,
                'name' => $client->name,
                'logo_url' => $client->logo_url,
                'phones' => $client->phones,
                'emails' => $client->emails,
            ],
            'metrics' => [
                'total_paid_lifetime' => $totalPaidLifetime,
                'total_paid_current_year' => $totalPaidYear,
                'total_paid_current_month' => $totalPaidMonth,
                'total_retainers' => $totalRetainers,
                'total_project_milestones' => $totalProjectMilestones,
                'last_payment_date' => $lastPaymentDate,
                'completed_transactions_count' => $transactions->where('status', TransactionStatus::COMPLETED)->count(),
            ],
            'projects_breakdown' => $projectsBreakdown,
            'transactions' => $transactions,
        ];
    }

    /**
     * تقرير ملخص المقبوضات لجميع العملاء (Client Ranking / Revenue Contribution)
     */
    public function getAllClientsFinancialSummary(): array
    {
        $clients = Client::all();
        $summary = [];

        // تجميع كل المعاملات المكتملة للعملاء دفعة واحدة لتحقيق أعلى أداء (No N+1)
        $completedTransactions = FinancialTransaction::whereIn('entity_type', [Client::class, 'App\\Models\\Client', 'Client', 'client'])
            ->where('type', TransactionType::INCOME)
            ->where('status', TransactionStatus::COMPLETED)
            ->latest('transaction_date')
            ->latest('id')
            ->get()
            ->groupBy('entity_id');

        $overallLifetime = '0.00';
        $overallThisMonth = '0.00';
        $overallThisYear = '0.00';
        $payingClientsCount = 0;
        $currentMonth = date('Y-m');
        $currentYear = date('Y');

        foreach ($clients as $client) {
            $clientTrx = $completedTransactions->get($client->id, collect());
            
            $totalLifetime = '0.00';
            $totalThisYear = '0.00';
            $totalThisMonth = '0.00';
            $totalRetainers = '0.00';
            $totalMilestones = '0.00';
            $lastPaymentDate = null;
            $lastPaymentAmount = null;
            $lastPaymentMethod = null;

            if ($clientTrx->isNotEmpty()) {
                $payingClientsCount++;
                $latestTrx = $clientTrx->first();
                $lastPaymentDate = $latestTrx->transaction_date ? $latestTrx->transaction_date->format('Y-m-d') : null;
                $lastPaymentAmount = (string) $latestTrx->amount;
                $lastPaymentMethod = $latestTrx->payment_method instanceof \App\Modules\Finance\Enums\PaymentMethod
                    ? $latestTrx->payment_method->labelAr()
                    : ($latestTrx->payment_method ? (string)$latestTrx->payment_method : null);
            }

            foreach ($clientTrx as $trx) {
                $amount = (string) $trx->amount;
                $totalLifetime = bcadd($totalLifetime, $amount, 2);

                $trxDateStr = $trx->transaction_date ? $trx->transaction_date->format('Y-m-d') : '';
                if (str_starts_with($trxDateStr, $currentYear)) {
                    $totalThisYear = bcadd($totalThisYear, $amount, 2);
                }
                if (str_starts_with($trxDateStr, $currentMonth)) {
                    $totalThisMonth = bcadd($totalThisMonth, $amount, 2);
                }

                if ($trx->revenue_nature === RevenueNature::RETAINER || $trx->revenue_nature === 'recurring_retainer') {
                    $totalRetainers = bcadd($totalRetainers, $amount, 2);
                } elseif ($trx->revenue_nature === RevenueNature::PROJECT_MILESTONE || $trx->revenue_nature === 'project_milestone') {
                    $totalMilestones = bcadd($totalMilestones, $amount, 2);
                }
            }

            $overallLifetime = bcadd($overallLifetime, $totalLifetime, 2);
            $overallThisMonth = bcadd($overallThisMonth, $totalThisMonth, 2);
            $overallThisYear = bcadd($overallThisYear, $totalThisYear, 2);

            $summary[] = [
                'client_id' => $client->id,
                'client_name' => $client->name,
                'logo_url' => $client->logo_url,
                'phones' => $client->phones,
                'emails' => $client->emails,
                
                // المقبوضات المالية
                'total_paid_lifetime' => $totalLifetime,
                'lifetime_value' => $totalLifetime, // Alias
                'total_paid_this_year' => $totalThisYear,
                'total_paid_this_month' => $totalThisMonth,
                'retainers_total' => $totalRetainers,
                'milestones_total' => $totalMilestones,
                
                // الإحصائيات والمعاملات
                'payments_count' => $clientTrx->count(),
                'transactions_count' => $clientTrx->count(), // Alias
                'last_payment_date' => $lastPaymentDate,
                'last_transaction_date' => $lastPaymentDate, // Alias
                'last_payment_amount' => $lastPaymentAmount,
                'last_payment_method' => $lastPaymentMethod,
                
                // الحالة والتصنيف
                'has_paid_this_month' => bccomp($totalThisMonth, '0.00', 2) > 0,
                'is_active_client' => $clientTrx->count() > 0,
            ];
        }

        // ترتيب العملاء من الأكثر دفعاً للأقل
        usort($summary, function ($a, $b) {
            return bccomp($b['total_paid_lifetime'], $a['total_paid_lifetime'], 2);
        });

        // إضافة الترتيب
        foreach ($summary as $idx => &$item) {
            $item['rank'] = $idx + 1;
        }
        unset($item);

        return [
            'clients' => $summary,
            'metrics' => [
                'total_clients_count' => count($clients),
                'active_paying_clients_count' => $payingClientsCount,
                'overall_lifetime_revenue' => $overallLifetime,
                'overall_revenue_this_month' => $overallThisMonth,
                'overall_revenue_this_year' => $overallThisYear,
                'average_client_ltv' => $payingClientsCount > 0 ? bcdiv($overallLifetime, (string) $payingClientsCount, 2) : '0.00',
            ],
        ];
    }
}
