<?php

namespace App\Modules\Finance\Services;

use App\Models\Client;
use App\Models\Project;
use App\Modules\Finance\Enums\RevenueNature;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Helpers\TafqeetHelper;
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

        // في كشف الحساب المالي الرسمي: عرض العمليات المعتمدة والنهائية فقط (COMPLETED)
        // التي كونت الرصيد الفعلي، واستبعاد أي حركات ملغاة ما لم يُطلب صراحة خلاف ذلك
        $statusFilter = $filters['status'] ?? TransactionStatus::COMPLETED;
        if ($statusFilter !== 'all') {
            $query->where('status', $statusFilter);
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
            'statement_number' => 'STM-' . date('Ym') . '-' . str_pad((string)$client->id, 4, '0', STR_PAD_LEFT),
            'issue_date' => date('Y-m-d H:i'),
            'company' => [
                'name' => 'شركة أكتوميديا للحلول الرقمية والتسويق',
                'name_en' => 'OctoMedia Digital Solutions & Marketing L.L.C',
                'commercial_reg' => '194820',
                'tax_number' => '724-819-350',
                'address' => 'مصر، الدقي، الجيزة',
                'contact_email' => 'finance@octomedia.digital',
                'phone' => '+20 101 189 1766',
            ],
            'total_paid_in_words' => TafqeetHelper::inWords($totalPaidLifetime, 'EGP'),
            'client' => [
                'id' => $client->id,
                'name' => $client->name,
                'logo_url' => $client->logo_url,
                'phones' => $client->phones,
                'emails' => $client->emails,
                'bank_name' => $client->bank_name,
                'bank_account' => $client->bank_account,
                'bank_branch' => $client->bank_branch,
                'instapay' => $client->instapay,
                'wallet' => $client->wallet,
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
            $lastPaymentTrxId = null;

            if ($clientTrx->isNotEmpty()) {
                $payingClientsCount++;
                $latestTrx = $clientTrx->first();
                $lastPaymentTrxId = $latestTrx->id;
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
                'last_payment_transaction_id' => $lastPaymentTrxId,
                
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

    /**
     * فحص هل تم سداد إيراد العقد الشهري المستمر (Retainer) لعميل محدد في شهر معين
     */
    public function checkClientRetainerStatus(int $clientId, string $month, ?int $ignoreTransactionId = null): array
    {
        $client = Client::find($clientId);

        $existing = FinancialTransaction::with(['account', 'category'])
            ->where('type', TransactionType::INCOME)
            ->where('status', '!=', TransactionStatus::VOIDED)
            ->where(function ($q) use ($clientId) {
                $q->where(function ($sub) use ($clientId) {
                    $sub->where('entity_type', Client::class)
                        ->where('entity_id', $clientId);
                })->orWhere(function ($sub) use ($clientId) {
                    $sub->where('entity_type', 'App\\Models\\Client')
                        ->where('entity_id', $clientId);
                });
            })
            ->where(function ($q) {
                $q->where('revenue_nature', RevenueNature::RETAINER)
                  ->orWhereHas('category', function ($catQuery) {
                      $catQuery->where('slug', 'client_monthly_retainers')
                               ->orWhere('name', 'like', '%عقود شهرية%')
                               ->orWhere('name', 'like', '%Retainer%');
                  });
            })
            ->where(function ($q) use ($month) {
                $q->where('salary_month', $month)
                  ->orWhereRaw("DATE_FORMAT(transaction_date, '%Y-%m') = ?", [$month]);
            })
            ->when($ignoreTransactionId, fn($q) => $q->where('id', '!=', $ignoreTransactionId))
            ->orderBy('id', 'desc')
            ->first();

        if ($existing) {
            $trxDateStr = $existing->transaction_date instanceof \DateTimeInterface
                ? $existing->transaction_date->format('Y-m-d')
                : (string) $existing->transaction_date;

            $paymentMethodLabel = $existing->payment_method instanceof \BackedEnum
                ? $existing->payment_method->labelAr()
                : (is_string($existing->payment_method) ? $existing->payment_method : 'تحويل');

            return [
                'has_paid_retainer' => true,
                'month' => $month,
                'client_name' => $client?->name,
                'existing_transaction' => [
                    'id' => $existing->id,
                    'transaction_number' => $existing->transaction_number,
                    'amount' => (string) $existing->amount,
                    'currency' => $existing->currency,
                    'transaction_date' => $trxDateStr,
                    'payment_method' => $paymentMethodLabel,
                    'account_name' => $existing->account?->name ?? 'الخزينة المعتمدة',
                    'beneficiary_name' => $existing->beneficiary_name,
                    'description' => $existing->description,
                ],
            ];
        }

        return [
            'has_paid_retainer' => false,
            'month' => $month,
            'client_name' => $client?->name,
            'existing_transaction' => null,
        ];
    }

    /**
     * جلب وتشكيل بيانات سند القبض المعتمد لإيراد عميل برقم المعاملة
     */
    public function getReceiptByTransactionId(int $transactionId): array
    {
        $transaction = FinancialTransaction::with(['account', 'category', 'project', 'creator', 'entity'])
            ->findOrFail($transactionId);

        return $this->formatClientReceipt($transaction);
    }

    /**
     * تشكيل وتنسيق بيانات سند القبض المعتمد للعميل (Official Client Receipt Voucher)
     */
    public function formatClientReceipt(FinancialTransaction $transaction): array
    {
        $transaction->loadMissing(['account', 'category', 'project', 'creator', 'entity']);

        $amount = (string) $transaction->amount;
        $currency = $transaction->currency ?: 'EGP';
        $amountInWords = TafqeetHelper::inWords($amount, $currency);

        // التعرف على العميل (من خلال العلاقة المورفولوجية أو المشروع أو البحث المباشر)
        $client = null;
        if ($transaction->entity instanceof Client) {
            $client = $transaction->entity;
        } elseif (($transaction->entity_type === Client::class || $transaction->entity_type === 'App\\Models\\Client') && $transaction->entity_id) {
            $client = Client::find($transaction->entity_id);
        } elseif ($transaction->project && $transaction->project->client) {
            $client = $transaction->project->client;
        }

        $clientName = $client ? $client->name : ($transaction->beneficiary_name ?: 'العميل');

        // استخراج رقم الهاتف والبريد للعميل
        $phone = null;
        if ($client && !empty($client->phones)) {
            $phonesList = is_array($client->phones) ? $client->phones : json_decode($client->phones, true);
            if (is_array($phonesList)) {
                foreach ($phonesList as $p) {
                    $num = is_array($p) ? ($p['number'] ?? '') : (string) $p;
                    if (!$phone && !empty($num)) {
                        $phone = $num;
                        break;
                    }
                }
            }
        }

        // استخراج البريد الإلكتروني للعميل
        $email = null;
        if ($client && !empty($client->emails)) {
            $emailsList = is_array($client->emails) ? $client->emails : json_decode($client->emails, true);
            if (is_array($emailsList) && count($emailsList) > 0) {
                $email = is_array($emailsList[0]) ? ($emailsList[0]['email'] ?? '') : (string) $emailsList[0];
            }
        }

        // تحديد طبيعة الإيراد وصياغة البيان المالي
        $revenueNatureVal = $transaction->revenue_nature instanceof \BackedEnum
            ? $transaction->revenue_nature->value
            : (string) $transaction->revenue_nature;

        $natureLabel = 'إيراد ومقبوضات';
        $natureSubLabel = null;

        if ($revenueNatureVal === RevenueNature::RETAINER->value || $revenueNatureVal === 'recurring_retainer' || $revenueNatureVal === 'retainer') {
            $monthStr = $transaction->salary_month ?: date('Y-m', strtotime((string)$transaction->transaction_date));
            $natureLabel = 'سداد دفعة عقد شهري مستمر (Retainer)';
            $natureSubLabel = "استحقاق شهر {$this->formatMonthLabel($monthStr)}";
        } elseif ($revenueNatureVal === RevenueNature::PROJECT_MILESTONE->value || $revenueNatureVal === 'project_milestone') {
            $projectName = $transaction->project ? $transaction->project->name : 'المشروع';
            $natureLabel = 'سداد دفعة مرحلية لمشروع';
            $natureSubLabel = "مشروع: {$projectName}";
        } elseif ($transaction->category) {
            $natureLabel = $transaction->category->name;
        }

        $descriptionText = $transaction->description ?: $transaction->notes;
        if (empty($descriptionText)) {
            $descriptionText = $natureSubLabel ? "{$natureLabel} - {$natureSubLabel}" : $natureLabel;
        }

        $paymentMethodLabel = $transaction->payment_method instanceof \BackedEnum
            ? $transaction->payment_method->labelAr()
            : ($transaction->payment_method ? (string)$transaction->payment_method : 'تحويل مالي');

        $accountName = $transaction->account ? $transaction->account->name : 'الخزينة المعتمدة';
        $accountBankName = $transaction->account?->bank_name;

        // إحصائيات مدفوعات العميل الإجمالية (LTV)
        $clientLtv = null;
        $clientPaymentsCount = null;
        if ($client) {
            $clientStats = FinancialTransaction::where('type', TransactionType::INCOME)
                ->where('status', TransactionStatus::COMPLETED)
                ->where(function ($q) use ($client) {
                    $q->where(function ($sub) use ($client) {
                        $sub->where('entity_type', Client::class)
                            ->where('entity_id', $client->id);
                    })->orWhere(function ($sub) use ($client) {
                        $sub->where('entity_type', 'App\\Models\\Client')
                            ->where('entity_id', $client->id);
                    });
                })
                ->selectRaw('COALESCE(SUM(amount), 0) as total_ltv, COUNT(*) as cnt')
                ->first();

            $clientLtv = (string) ($clientStats->total_ltv ?? '0.00');
            $clientPaymentsCount = (int) ($clientStats->cnt ?? 0);
        }

        $formattedAmount = number_format((float) $amount, 2);
        $currencySymbol = $currency === 'EGP' ? 'ج.م' : $currency;
        $trxDate = date('Y-m-d', strtotime((string)$transaction->transaction_date));

        // نص الإشعار الرسمي المعتمد
        $notificationText = "📄 سند وإيصال استلام مالي معتمد\n"
            . "السادة الكرام / {$clientName}\n"
            . "• رقم سند القبض: {$transaction->transaction_number}\n"
            . "• المبلغ المقبوض: {$formattedAmount} {$currencySymbol}\n"
            . "• المبلغ بالحروف: {$amountInWords}\n"
            . "• البيان: {$descriptionText}\n"
            . "• طريقة الدفع: {$paymentMethodLabel}\n"
            . "• الخزينة المودع بها: {$accountName}\n"
            . "• تاريخ الاستلام: {$trxDate}\n";

        if (!empty($transaction->reference_number)) {
            $notificationText .= "• رقم المرجع / الإيصال: {$transaction->reference_number}\n";
        }

        $notificationText .= "\nشركة أكتوميديا للخدمات الرقمية والتسويق L.L.C";

        $securityHash = strtoupper(substr(hash('sha256', "CLIENT-RECEIPT-{$transaction->id}-{$transaction->transaction_number}-{$amount}-{$clientName}"), 0, 16));

        return [
            'voucher_number' => $transaction->transaction_number,
            'transaction_id' => $transaction->id,
            'issue_date' => date('Y-m-d H:i'),
            'transaction_date' => $trxDate,
            'status' => $transaction->status instanceof \BackedEnum ? $transaction->status->value : (string)$transaction->status,
            'status_label' => $transaction->status instanceof \BackedEnum ? $transaction->status->labelAr() : 'معتمد بالدفاتر',
            'is_valid' => ($transaction->status instanceof \BackedEnum ? $transaction->status->value : $transaction->status) !== 'voided',
            'company' => [
                'name' => 'شركة أكتوميديا للحلول الرقمية والتسويق',
                'name_en' => 'OctoMedia Digital Solutions & Marketing L.L.C',
                'commercial_reg' => '194820',
                'tax_number' => '724-819-350',
                'address' => 'مصر، الدقي، الجيزة',
                'contact_email' => 'finance@octomedia.digital',
                'phone' => '+20 101 189 1766',
            ],
            'client' => [
                'id' => $client?->id,
                'name' => $clientName,
                'logo_url' => $client?->logo_url,
                'phone' => $phone,
                'email' => $email,
                'bank_name' => $client?->bank_name,
                'bank_account' => $client?->bank_account,
                'instapay' => $client?->instapay,
                'wallet' => $client?->wallet,
                'total_paid_lifetime' => $clientLtv,
                'payments_count' => $clientPaymentsCount,
            ],
            'financials' => [
                'amount' => $amount,
                'amount_formatted' => $formattedAmount,
                'currency' => $currency,
                'currency_symbol' => $currencySymbol,
                'amount_in_words' => $amountInWords,
                'revenue_nature' => $revenueNatureVal,
                'nature_label' => $natureLabel,
                'nature_sub_label' => $natureSubLabel,
                'description' => $descriptionText,
                'payment_method' => $paymentMethodLabel,
                'payment_method_code' => $transaction->payment_method instanceof \BackedEnum ? $transaction->payment_method->value : $transaction->payment_method,
                'account_name' => $accountName,
                'account_bank_name' => $accountBankName,
                'reference_number' => $transaction->reference_number,
                'project_name' => $transaction->project?->name,
            ],
            'audit' => [
                'created_by' => $transaction->creator ? $transaction->creator->name : 'النظام الآلي',
                'created_at' => $transaction->created_at?->format('Y-m-d H:i'),
                'security_hash' => $securityHash,
            ],
            'notification_text' => $notificationText,
        ];
    }

    private function formatMonthLabel(string $month): string
    {
        $parts = explode('-', $month);
        if (count($parts) !== 2) return $month;
        $y = $parts[0];
        $m = (int) $parts[1];
        $arabicMonths = [
            1 => 'يناير', 2 => 'فبراير', 3 => 'مارس', 4 => 'أبريل',
            5 => 'مايو', 6 => 'يونيو', 7 => 'يوليو', 8 => 'أغسطس',
            9 => 'سبتمبر', 10 => 'أكتوبر', 11 => 'نوفمبر', 12 => 'ديسمبر',
        ];
        $name = $arabicMonths[$m] ?? $month;
        return "{$name} {$y}";
    }
}
