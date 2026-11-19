<?php

namespace App\Modules\Finance\Services;

use App\Models\Client;
use App\Models\User;
use App\Modules\Finance\Contracts\CompensationStrategyInterface;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialCommission;
use App\Modules\Finance\Models\FinancialTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommissionService implements CompensationStrategyInterface
{
    /**
     * كشف شامل لجميع العمولات المستحقة والمسددة مع إحصائيات ومسؤولي المبيعات
     */
    public function getCommissionsSheet(): array
    {
        // 1. جلب مسؤولي المبيعات والشركاء المسجلين بنظام العمل بالعمولة مع عملائهم دفعة واحدة
        $salesReps = User::with(['managedClients:id,name,sales_rep_id'])
            ->where(function ($q) {
                $q->where('work_type', \App\Enums\WorkType::COMMISSION)
                  ->orWhere('work_type', 'commission');
            })
            ->orderBy('name', 'asc')
            ->get();

        $repIds = $salesReps->pluck('id')->all();

        // جلب جميع عمولات هؤلاء الموظفين دفعة واحدة مجمعة (No N+1)
        $commissionsByUser = !empty($repIds) 
            ? FinancialCommission::whereIn('user_id', $repIds)->get()->groupBy('user_id')
            : collect();

        $repsData = [];
        foreach ($salesReps as $sr) {
            $managedClients = $sr->managedClients ?? collect();
            $userComms = $commissionsByUser->get($sr->id, collect());

            $pendingComms = $userComms->where('status', 'pending');
            $pendingAmt = '0.00';
            foreach ($pendingComms as $pc) {
                $pendingAmt = bcadd($pendingAmt, (string) $pc->commission_amount, 2);
            }

            $paidComms = $userComms->where('status', 'paid');
            $paidAmt = '0.00';
            foreach ($paidComms as $pc) {
                $paidAmt = bcadd($paidAmt, (string) $pc->commission_amount, 2);
            }

            $rateVal = (string) ($sr->commission_rate ?? '0.00');
            $typeVal = $sr->commission_type ?? 'percentage';

            $repsData[] = [
                'id' => $sr->id,
                'user_id' => $sr->id,
                'name' => $sr->name,
                'email' => $sr->email,
                'phone' => $sr->phone,
                'job_title' => $sr->job_title,
                'commission_type' => $typeVal,
                'commission_rate' => $rateVal,
                'commission_label' => $typeVal === 'percentage'
                    ? (rtrim(rtrim($rateVal, '0'), '.') . '% من الإيراد')
                    : (number_format((float) $rateVal) . ' ج.م ثابت'),
                'clients_count' => $managedClients->count(),
                'clients' => $managedClients,
                'pending_commissions_count' => $pendingComms->count(),
                'pending_amount' => $pendingAmt,
                'paid_commissions_count' => $paidComms->count(),
                'total_paid_amount' => $paidAmt,
                'total_commissions_count' => $pendingComms->count() + $paidComms->count(),
                'has_pending_commissions' => $pendingComms->count() > 0,
            ];
        }

        // 2. كشف سجل حركات واستحقاقات العمولات الناتجة عن إيرادات العملاء
        $commissions = FinancialCommission::with(['user', 'client', 'sourceTransaction', 'paidTransaction'])
            ->orderBy('id', 'desc')
            ->get();

        $totalPendingAmount = '0.00';
        $pendingCount = 0;
        $totalPaidAmount = '0.00';
        $paidCount = 0;

        $items = [];
        foreach ($commissions as $comm) {
            $amt = (string) $comm->commission_amount;
            if ($comm->status === 'pending') {
                $totalPendingAmount = bcadd($totalPendingAmount, $amt, 2);
                $pendingCount++;
            } elseif ($comm->status === 'paid') {
                $totalPaidAmount = bcadd($totalPaidAmount, $amt, 2);
                $paidCount++;
            }

            $items[] = [
                'id' => $comm->id,
                'user_id' => $comm->user_id,
                'user_name' => $comm->user?->name ?? 'موظف مبيعات',
                'client_id' => $comm->client_id,
                'client_name' => $comm->client?->name ?? 'عميل مباشر',
                'revenue_amount' => (string) $comm->revenue_amount,
                'commission_type' => $comm->commission_type,
                'commission_type_label' => $comm->commission_type === 'percentage' ? 'نسبة مئوية %' : 'مبلغ مقطوع ثابت',
                'commission_rate' => (string) $comm->commission_rate,
                'commission_amount' => $amt,
                'status' => $comm->status,
                'status_label' => match($comm->status) {
                    'pending' => 'بانتظار الصرف ⏳',
                    'approved' => 'معتمدة للصرف 📝',
                    'paid' => 'تم الصرف بنجاح ✅',
                    'cancelled' => 'ملغاة ❌',
                    default => $comm->status,
                },
                'source_transaction_number' => $comm->sourceTransaction?->transaction_number,
                'source_transaction_date' => $comm->sourceTransaction?->transaction_date ? date('Y-m-d', strtotime($comm->sourceTransaction->transaction_date)) : null,
                'paid_transaction_id' => $comm->paid_transaction_id,
                'paid_transaction_number' => $comm->paidTransaction?->transaction_number,
                'paid_at' => $comm->paid_at ? $comm->paid_at->format('Y-m-d H:i') : null,
                'notes' => $comm->notes,
                'created_at' => $comm->created_at ? $comm->created_at->format('Y-m-d H:i') : null,
            ];
        }

        return [
            'sales_reps' => $repsData,
            'commissions' => $items,
            'summary' => [
                'total_sales_reps' => count($repsData),
                'total_commissions_count' => count($items),
                'pending_count' => $pendingCount,
                'total_pending_amount' => $totalPendingAmount,
                'paid_count' => $paidCount,
                'total_paid_amount' => $totalPaidAmount,
            ],
        ];
    }

    /**
     * احتساب وقيد استحقاق عمولة تلقائياً عند تسجيل أي إيراد مقبوض من عميل
     */
    public function recordCommissionForIncome(FinancialTransaction $incomeTrx): ?FinancialCommission
    {
        if ($incomeTrx->type !== TransactionType::INCOME && $incomeTrx->type !== TransactionType::INCOME->value) {
            return null;
        }

        $clientId = $incomeTrx->entity_type === Client::class || $incomeTrx->entity_type === 'App\Models\Client'
            ? $incomeTrx->entity_id
            : null;

        if (!$clientId) {
            return null;
        }

        $client = Client::find($clientId);
        if (!$client || !$client->sales_rep_id) {
            return null;
        }

        $salesRep = User::find($client->sales_rep_id);
        if (!$salesRep) {
            return null;
        }

        // فحص إذا كان تم قيد عمولة عن هذه المعاملة مسبقاً
        $existing = FinancialCommission::where('source_transaction_id', $incomeTrx->id)->first();
        if ($existing) {
            return $existing;
        }

        $rate = $client->custom_commission_rate ?? $salesRep->commission_rate ?? 0;
        $type = $salesRep->commission_type ?? 'percentage';

        if (bccomp((string) $rate, '0.00', 2) <= 0) {
            return null;
        }

        $revenue = (string) $incomeTrx->amount;
        $commissionAmount = '0.00';

        if ($type === 'percentage') {
            $commissionAmount = bcmul($revenue, bcdiv((string) $rate, '100', 4), 2);
        } else {
            $commissionAmount = (string) $rate;
        }

        if (bccomp($commissionAmount, '0.00', 2) <= 0) {
            return null;
        }

        return FinancialCommission::create([
            'user_id' => $salesRep->id,
            'client_id' => $client->id,
            'source_transaction_id' => $incomeTrx->id,
            'revenue_amount' => $revenue,
            'commission_type' => $type,
            'commission_rate' => $rate,
            'commission_amount' => $commissionAmount,
            'status' => 'pending',
            'notes' => "عمولة مستحقة للمسؤول {$salesRep->name} عن إيراد العميل {$client->name} (إيراد رقم: {$incomeTrx->transaction_number})",
        ]);
    }

    /**
     * تنفيذ صرف العمولة وسدادها لموظف المبيعات رسمياً
     */
    public function payoutCommission(int $commissionId, array $payoutData, User $creator): array
    {
        return DB::transaction(function () use ($commissionId, $payoutData, $creator) {
            $commission = FinancialCommission::with(['user', 'client', 'sourceTransaction'])
                ->where('id', $commissionId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($commission->status === 'paid') {
                throw ValidationException::withMessages([
                    'status' => ['تم صرف هذه العمولة مسبقاً! يمنع النظام صرف العمولة مرتين منعاً للازدواجية.'],
                ]);
            }

            if ($commission->status === 'cancelled') {
                throw ValidationException::withMessages([
                    'status' => ['هذه العمولة ملغاة ولا يمكن صرفها.'],
                ]);
            }

            // استخراج تصنيف عمولات المبيعات
            $category = FinancialCategory::where('slug', 'sales_commissions')->first();
            $categoryId = $category ? $category->id : FinancialCategory::where('slug', 'salaries')->value('id');

            // تجهيز المعاملة المالية
            $trxData = [
                'type' => TransactionType::EXPENSE->value,
                'category_id' => $categoryId,
                'account_id' => $payoutData['account_id'],
                'amount' => $commission->commission_amount,
                'payment_method' => $payoutData['payment_method'] ?? null,
                'reference_number' => $payoutData['reference_number'] ?? null,
                'transaction_date' => $payoutData['transaction_date'] ?? date('Y-m-d'),
                'entity_type' => User::class,
                'entity_id' => $commission->user_id,
                'beneficiary_name' => $commission->user?->name,
                'description' => "صرف عمولة مبيعات للموظف {$commission->user?->name} عن العميل {$commission->client?->name}",
                'metadata' => [
                    'settlement_type' => 'sales_commission',
                    'commission_id' => $commission->id,
                    'client_id' => $commission->client_id,
                    'source_transaction_id' => $commission->source_transaction_id,
                    'commission_rate' => $commission->commission_rate,
                    'commission_type' => $commission->commission_type,
                ],
            ];

            // إنشاء قيد الصرف عبر TransactionService
            $transactionService = app(TransactionService::class);
            $transaction = $transactionService->createTransaction($trxData, null, $creator);

            // تحديث حالة العمولة
            $commission->update([
                'status' => 'paid',
                'paid_transaction_id' => $transaction->id,
                'paid_at' => now(),
            ]);

            return [
                'transaction' => $transaction,
                'commission' => $commission->fresh(['paidTransaction']),
                'message' => "تم صرف العمولة بنجاح بمبلغ {$commission->commission_amount} ج.م",
            ];
        });
    }

    /**
     * تجهيز بيانات سند صرف العمولة الرسمي
     */
    public function formatCommissionVoucher(FinancialCommission $commission): array
    {
        $commission->loadMissing(['user', 'client', 'sourceTransaction', 'paidTransaction.account', 'paidTransaction.creator']);

        $amount = (string) $commission->commission_amount;
        $currency = 'EGP';
        $amountInWords = class_exists(\App\Modules\Finance\Helpers\TafqeetHelper::class)
            ? \App\Modules\Finance\Helpers\TafqeetHelper::inWords($amount, $currency)
            : ($amount . ' ' . $currency);

        $paymentMethodLabel = $commission->paidTransaction?->payment_method ? (
            method_exists($commission->paidTransaction->payment_method, 'labelAr')
                ? $commission->paidTransaction->payment_method->labelAr()
                : (is_string($commission->paidTransaction->payment_method) ? $commission->paidTransaction->payment_method : 'تحويل مالي')
        ) : 'تحويل بنكي / إلكتروني';

        $user = $commission->user;

        return [
            'voucher_type' => 'commission_payout',
            'voucher_title' => 'سند صرف عمولة مبيعات وتعاقدات',
            'voucher_title_en' => 'SALES COMMISSION PAYOUT VOUCHER',
            'voucher_number' => $commission->paidTransaction?->transaction_number ?? 'TRX-COMM-' . $commission->id,
            'commission_id' => $commission->id,
            'transaction_id' => $commission->paid_transaction_id,
            'transaction_number' => $commission->paidTransaction?->transaction_number ?? '—',
            'issue_date' => date('Y-m-d H:i'),
            'transaction_date' => $commission->paid_at ? $commission->paid_at->format('Y-m-d') : date('Y-m-d'),
            'beneficiary_name' => $user?->name ?? 'مسؤول المبيعات',
            'client_name' => $commission->client?->name ?? 'العميل',
            'company' => [
                'name' => 'شركة أكتوميديا للخدمات الرقمية والتسويق',
                'name_en' => 'OctoMedia Digital Solutions & Marketing L.L.C',
                'tax_number' => '724-819-350',
                'commercial_reg' => '194820',
                'address' => 'مصر، الدقي، الجيزة',
                'contact_email' => 'finance@octomedia.digital',
                'phone' => '+20 101 189 1766',
            ],
            'employee' => [
                'id' => $user?->id,
                'name' => $user?->name ?? 'مسؤول المبيعات',
                'email' => $user?->email,
                'phone' => $user?->phone,
                'job_title' => $user?->job_title ?: 'مسؤول مبيعات / تعاقدات',
                'role_label' => 'مسؤول مبيعات (بالعمولة)',
                'work_type' => 'commission',
            ],
            'financials' => [
                'amount' => $amount,
                'amount_formatted' => number_format((float) $amount, 2),
                'currency' => $currency,
                'currency_symbol' => 'ج.م',
                'amount_in_words' => $amountInWords,
                'source_revenue_amount' => (string) $commission->revenue_amount,
                'commission_type_label' => $commission->commission_type === 'percentage' ? "نسبة {$commission->commission_rate}% من الإيراد" : "مبلغ مقطوع ثابت",
                'commission_rate' => (string) $commission->commission_rate,
                'payment_method' => $paymentMethodLabel,
                'account_name' => $commission->paidTransaction?->account?->name ?? 'الخزينة المعتمدة',
                'reference_number' => $commission->paidTransaction?->reference_number,
                'notes' => $commission->notes,
            ],
            'audit' => [
                'created_by' => $commission->paidTransaction?->creator?->name ?? 'النظام المالي الآلي',
                'created_at' => $commission->paidTransaction?->created_at?->format('Y-m-d H:i') ?? date('Y-m-d H:i'),
                'security_hash' => strtoupper(substr(hash('sha256', "COMM-PAYOUT-{$commission->id}-{$amount}"), 0, 16)),
            ],
            // Backward compatibility flat keys
            'source_revenue_amount' => (string) $commission->revenue_amount,
            'commission_type_label' => $commission->commission_type === 'percentage' ? "نسبة {$commission->commission_rate}% من الإيراد" : "مبلغ مقطوع ثابت",
            'commission_rate' => (string) $commission->commission_rate,
            'amount' => $amount,
            'currency' => 'EGP',
            'payment_method' => $paymentMethodLabel,
            'account_name' => $commission->paidTransaction?->account?->name ?? 'الخزينة العامة',
            'reference_number' => $commission->paidTransaction?->reference_number,
            'notes' => $commission->notes,
        ];
    }

    // دوال الواجهة البرمجية (Strategy Pattern implementation)
    public function calculateDueAmount(User $user, array $params = []): array
    {
        $pending = FinancialCommission::where('user_id', $user->id)
            ->where('status', 'pending')
            ->sum('commission_amount');

        $count = FinancialCommission::where('user_id', $user->id)
            ->where('status', 'pending')
            ->count();

        return [
            'total_due' => (string) $pending,
            'count' => $count,
        ];
    }

    public function getUnsettledItems(User $user, array $params = []): Collection|array
    {
        return FinancialCommission::with(['client', 'sourceTransaction'])
            ->where('user_id', $user->id)
            ->where('status', 'pending')
            ->get();
    }

    public function processPayout(User $user, array $payoutData, int $creatorId): FinancialTransaction
    {
        $creator = User::findOrFail($creatorId);
        $commissionId = $payoutData['commission_id'] ?? 0;
        $res = $this->payoutCommission($commissionId, $payoutData, $creator);
        return $res['transaction'];
    }
}

