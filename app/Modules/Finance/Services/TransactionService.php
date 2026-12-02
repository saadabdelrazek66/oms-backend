<?php

namespace App\Modules\Finance\Services;

use App\Models\Client;
use App\Models\User;
use App\Modules\Finance\Enums\AccountType;
use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\RevenueNature;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialTransaction;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class TransactionService
{
    /**
     * تسجيل معاملة مالية جديدة داخل Database Transaction مع تحديث الرصيد ومكافحة الأخطاء
     */
    public function createTransaction(array $data, ?UploadedFile $attachment = null, ?User $user = null): FinancialTransaction
    {
        return DB::transaction(function () use ($data, $attachment, $user) {
            // 1. توليد كود معاملة فريد
            $transactionNumber = $this->generateTransactionNumber();

            // 2. معالجة وحساب المبالغ بدقة رياضية عالية عبر bcmath
            $amount = number_format((float) $data['amount'], 2, '.', '');
            $exchangeRate = isset($data['exchange_rate']) && (float) $data['exchange_rate'] > 0
                ? number_format((float) $data['exchange_rate'], 4, '.', '')
                : '1.0000';
            
            $amountInBase = bcmul($amount, $exchangeRate, 2);

            // 3. تحديد الكيان المرتبط (Polymorphic Resolution)
            [$entityType, $entityId, $beneficiaryName] = $this->resolveEntity($data);

            // 4. معالجة وتخزين المرفق بأمان إن وجد
            $attachmentPath = null;
            if ($attachment) {
                $attachmentPath = $attachment->store('finance/attachments', 'public');
            }

            // 5. قفل صف الحساب المالي في قاعدة البيانات لمنع تضارب العمليات (Pessimistic Locking)
            $account = FinancialAccount::where('id', $data['account_id'])->lockForUpdate()->firstOrFail();

            $status = isset($data['status']) ? TransactionStatus::from($data['status']) : TransactionStatus::COMPLETED;

            // فحص كفاية رصيد الحساب المالي في حالة المصروف المكتمل لمنع الرصيد السالب نهائياً
            if ($status === TransactionStatus::COMPLETED && $data['type'] === TransactionType::EXPENSE->value) {
                $curBal = number_format((float) $account->current_balance, 2, '.', '');
                if (bccomp($curBal, $amount, 2) === -1) {
                    throw ValidationException::withMessages([
                        'amount' => ["رصيد وسيلة الدفع / الحساب المالي ({$account->name}) غير كافٍ لإتمام عملية الصرف. الرصيد المتاح: " . number_format((float) $curBal, 2) . " {$account->currency}، والمطلوب صرفه: " . number_format((float) $amount, 2) . " {$account->currency}. غير مسموح بتحول الرصيد إلى سالب."]
                    ]);
                }
            }

            // استنتاج وسيلة الدفع تلقائياً من نوع الحساب المالي إن لم تكن محددة
            $paymentMethod = $data['payment_method'] ?? null;
            if (!$paymentMethod) {
                $accTypeVal = $account->type instanceof \BackedEnum ? $account->type->value : (is_string($account->type) ? $account->type : 'other');
                $paymentMethod = match ($accTypeVal) {
                    AccountType::CASH->value => PaymentMethod::CASH->value,
                    AccountType::BANK->value => PaymentMethod::BANK_TRANSFER->value,
                    AccountType::POS->value => PaymentMethod::CREDIT_CARD->value,
                    AccountType::WALLET->value => (
                        (stripos($account->name, 'insta') !== false || stripos($account->name, 'إنستا') !== false)
                            ? PaymentMethod::INSTAPAY->value
                            : PaymentMethod::VODAFONE_CASH->value
                    ),
                    default => PaymentMethod::OTHER->value,
                };
            }

            // فحص ومنع تكرار صرف الراتب لنفس الموظف لنفس الشهر نهائياً
            $salaryMonth = $data['salary_month'] ?? null;
            $trxType = $data['type'] instanceof TransactionType ? $data['type'] : TransactionType::from($data['type']);
            if ($trxType === TransactionType::EXPENSE && !empty($salaryMonth) && ($entityType === User::class || $entityType === 'App\Models\User') && !empty($entityId)) {
                $existingSalary = FinancialTransaction::where('type', TransactionType::EXPENSE)
                    ->where('status', '!=', TransactionStatus::VOIDED)
                    ->where('entity_type', User::class)
                    ->where('entity_id', $entityId)
                    ->where('salary_month', $salaryMonth)
                    ->first();

                if ($existingSalary) {
                    throw ValidationException::withMessages([
                        'salary_month' => ["تم صرف راتب شهر ({$salaryMonth}) لهذا الموظف ({$beneficiaryName}) مسبقاً بموجب المعاملة رقم [{$existingSalary->transaction_number}] بتاريخ {$existingSalary->transaction_date} بمبلغ " . number_format((float) $existingSalary->amount, 2) . " {$existingSalary->currency}. يمنع النظام صرف الراتب مرتين لنفس الشهر منعاً للازدواجية المالية."]
                    ]);
                }
            }

            // 6. إنشاء سجل المعاملة
            $amortizationService = app(ExpenseAmortizationService::class);
            $amortizationAttrs = $amortizationService->resolveAttributesForCreate($data, $trxType);

            $transaction = FinancialTransaction::create([
                'transaction_number' => $transactionNumber,
                'type' => $data['type'],
                'category_id' => $data['category_id'],
                'account_id' => $account->id,
                'amount' => $amount,
                'currency' => $data['currency'] ?? $account->currency,
                'exchange_rate' => $exchangeRate,
                'amount_in_base_currency' => $amountInBase,
                'payment_method' => $paymentMethod,
                'reference_number' => $data['reference_number'] ?? null,
                'status' => $status,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'beneficiary_name' => $beneficiaryName,
                'revenue_nature' => $data['revenue_nature'] ?? null,
                'project_id' => $data['project_id'] ?? null,
                'salary_month' => $data['salary_month'] ?? (($data['type'] === TransactionType::INCOME->value && ($data['revenue_nature'] ?? null) === RevenueNature::RETAINER->value) ? date('Y-m', strtotime($data['transaction_date'])) : null),
                'expense_cycle' => $amortizationAttrs['expense_cycle'],
                'allocation_months' => $amortizationAttrs['allocation_months'],
                'allocation_start_month' => $amortizationAttrs['allocation_start_month'],
                'transaction_date' => $data['transaction_date'],
                'created_by' => $user?->id,
                'description' => $data['description'] ?? null,
                'attachment_path' => $attachmentPath,
                'metadata' => $data['metadata'] ?? null,
            ]);

            $amortizationService->syncAllocations($transaction);

            // 7. تحديث رصيد الخزينة بالدقة المطلقة إن كانت المعاملة مكتملة
            if ($status === TransactionStatus::COMPLETED) {
                $this->applyBalanceEffect($account, $transaction->type, $amount);
            }

            // 8. احتساب وقيد عمولة المبيعات آلياً إن كانت المعاملة إيراد لعميل
            if ($status === TransactionStatus::COMPLETED && ($transaction->type === TransactionType::INCOME || $transaction->type === TransactionType::INCOME->value)) {
                try {
                    app(CommissionService::class)->recordCommissionForIncome($transaction);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Failed to auto-record commission for transaction {$transaction->id}: " . $e->getMessage());
                }
            }

            return $transaction->load(['category', 'account', 'creator', 'project', 'expenseAllocations']);
        });
    }

    /**
     * إلغاء وإبطال معاملة مالية (Void) وعكس أثرها المالي على الخزينة
     */
    public function voidTransaction(FinancialTransaction $transaction, string $reason, ?User $user = null): FinancialTransaction
    {
        return DB::transaction(function () use ($transaction, $reason, $user) {
            if ($transaction->status === TransactionStatus::VOIDED) {
                throw ValidationException::withMessages([
                    'status' => ['هذه المعاملة المالية تم إبطالها وإلغاؤها مسبقاً.'],
                ]);
            }

            // عكس الأثر المالي على رصيد الخزينة إذا كانت المعاملة الأصلية مكتملة
            if ($transaction->status === TransactionStatus::COMPLETED) {
                $account = FinancialAccount::where('id', $transaction->account_id)->lockForUpdate()->firstOrFail();

                // في حالة إلغاء إيراد: التأكد أن رصيد الحساب يكفي لخصم الإيراد حتى لا يصبح سالباً
                if ($transaction->type === TransactionType::INCOME) {
                    $curBal = number_format((float) $account->current_balance, 2, '.', '');
                    if (bccomp($curBal, (string) $transaction->amount, 2) === -1) {
                        throw ValidationException::withMessages([
                            'status' => ["لا يمكن إبطال أو إلغاء هذه المعاملة لأن رصيد الحساب ({$account->name}) الحالي (" . number_format((float) $curBal, 2) . " {$account->currency}) أقل من مبلغ الإيراد المراد إلغاؤه (" . number_format((float) $transaction->amount, 2) . " {$account->currency})، وسيؤدي ذلك لتحول الرصيد إلى سالب."]
                        ]);
                    }
                }

                $this->reverseBalanceEffect($account, $transaction->type, (string) $transaction->amount);
            }

            // تحديث بيانات الإبطال
            $transaction->update([
                'status' => TransactionStatus::VOIDED,
                'voided_by' => $user?->id,
                'voided_at' => now(),
                'void_reason' => $reason,
            ]);

            app(ExpenseAmortizationService::class)->markVoided($transaction);

            // عكس وإلغاء الاستحقاقات التابعة للمعاملة المبطلة
            \App\Modules\Finance\Models\FinancialCommission::where('source_transaction_id', $transaction->id)
                ->where('status', 'pending')
                ->update(['status' => 'cancelled', 'notes' => 'تم إلغاء الاستحقاق تلقائياً لإبطال معاملة الإيراد']);

            \App\Modules\Finance\Models\FinancialCommission::where('paid_transaction_id', $transaction->id)
                ->update(['status' => 'pending', 'paid_transaction_id' => null, 'paid_at' => null]);

            \App\Models\Task::where('financial_transaction_id', $transaction->id)
                ->update(['settlement_status' => 'unpaid', 'settled_at' => null, 'financial_transaction_id' => null]);

            \App\Modules\QuickTasks\Models\QuickTask::where('financial_transaction_id', $transaction->id)
                ->update(['settlement_status' => 'unpaid', 'settled_at' => null, 'financial_transaction_id' => null]);

            return $transaction->fresh(['category', 'account', 'creator', 'voider']);
        });
    }

    /**
     * تعديل معاملة مالية قائمة مع إعادة احتساب الخزينة بدقة
     */
    public function updateTransaction(FinancialTransaction $transaction, array $data, ?UploadedFile $attachment = null, ?User $user = null): FinancialTransaction
    {
        return DB::transaction(function () use ($transaction, $data, $attachment, $user) {
            if ($transaction->status === TransactionStatus::VOIDED) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن تعديل معاملة تم إبطالها أو إلغاؤها.'],
                ]);
            }

            // 1. عكس الأثر المالي القديم إن كانت المعاملة الأصلية مكتملة
            $oldAccount = FinancialAccount::where('id', $transaction->account_id)->lockForUpdate()->firstOrFail();
            if ($transaction->status === TransactionStatus::COMPLETED) {
                $this->reverseBalanceEffect($oldAccount, $transaction->type, (string) $transaction->amount);
            }

            // 2. تحديث المرفق إن وجد
            if ($attachment) {
                if ($transaction->attachment_path && Storage::disk('public')->exists($transaction->attachment_path)) {
                    Storage::disk('public')->delete($transaction->attachment_path);
                }
                $data['attachment_path'] = $attachment->store('finance/attachments', 'public');
            }

            // 3. المبالغ والكيانات
            $newAmount = isset($data['amount'])
                ? number_format((float) $data['amount'], 2, '.', '')
                : (string) $transaction->amount;

            $exchangeRate = isset($data['exchange_rate'])
                ? number_format((float) $data['exchange_rate'], 4, '.', '')
                : (string) $transaction->exchange_rate;

            $amountInBase = bcmul($newAmount, $exchangeRate, 2);

            [$entityType, $entityId, $beneficiaryName] = $this->resolveEntity($data, $transaction);

            $newAccountId = $data['account_id'] ?? $transaction->account_id;
            $newType = isset($data['type']) ? TransactionType::from($data['type']) : $transaction->type;
            $newStatus = isset($data['status']) ? TransactionStatus::from($data['status']) : $transaction->status;

            $newPaymentMethod = $data['payment_method'] ?? null;
            if (!$newPaymentMethod) {
                if (isset($data['account_id']) && $data['account_id'] != $transaction->account_id) {
                    $targetAcc = FinancialAccount::find($newAccountId);
                    if ($targetAcc) {
                        $accTypeVal = $targetAcc->type instanceof \BackedEnum ? $targetAcc->type->value : (is_string($targetAcc->type) ? $targetAcc->type : 'other');
                        $newPaymentMethod = match ($accTypeVal) {
                            AccountType::CASH->value => PaymentMethod::CASH->value,
                            AccountType::BANK->value => PaymentMethod::BANK_TRANSFER->value,
                            AccountType::POS->value => PaymentMethod::CREDIT_CARD->value,
                            AccountType::WALLET->value => (
                                (stripos($targetAcc->name, 'insta') !== false || stripos($targetAcc->name, 'إنستا') !== false)
                                    ? PaymentMethod::INSTAPAY->value
                                    : PaymentMethod::VODAFONE_CASH->value
                            ),
                            default => PaymentMethod::OTHER->value,
                        };
                    }
                } else {
                    $newPaymentMethod = $transaction->payment_method;
                }
            }

            // فحص ومنع تكرار صرف الراتب لنفس الموظف لنفس الشهر عند التعديل
            $targetSalaryMonth = array_key_exists('salary_month', $data) ? $data['salary_month'] : $transaction->salary_month;
            if ($newType === TransactionType::EXPENSE && !empty($targetSalaryMonth) && ($entityType === User::class || $entityType === 'App\Models\User') && !empty($entityId)) {
                $existingSalary = FinancialTransaction::where('type', TransactionType::EXPENSE)
                    ->where('status', '!=', TransactionStatus::VOIDED)
                    ->where('entity_type', User::class)
                    ->where('entity_id', $entityId)
                    ->where('salary_month', $targetSalaryMonth)
                    ->where('id', '!=', $transaction->id)
                    ->first();

                if ($existingSalary) {
                    throw ValidationException::withMessages([
                        'salary_month' => ["تم صرف راتب شهر ({$targetSalaryMonth}) لهذا الموظف ({$beneficiaryName}) مسبقاً بموجب المعاملة رقم [{$existingSalary->transaction_number}]. يمنع النظام تكرار صرف الراتب لنفس الشهر."]
                    ]);
                }
            }

            // 4. تحديث البيانات
            $amortizationService = app(ExpenseAmortizationService::class);
            $amortizationAttrs = $amortizationService->resolveAttributesForUpdate($transaction, $data, $newType);

            $transaction->update([
                'type' => $newType,
                'category_id' => $data['category_id'] ?? $transaction->category_id,
                'account_id' => $newAccountId,
                'amount' => $newAmount,
                'currency' => $data['currency'] ?? $transaction->currency,
                'exchange_rate' => $exchangeRate,
                'amount_in_base_currency' => $amountInBase,
                'payment_method' => $newPaymentMethod ?? $transaction->payment_method,
                'reference_number' => array_key_exists('reference_number', $data) ? $data['reference_number'] : $transaction->reference_number,
                'status' => $newStatus,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'beneficiary_name' => $beneficiaryName,
                'revenue_nature' => array_key_exists('revenue_nature', $data) ? $data['revenue_nature'] : $transaction->revenue_nature,
                'project_id' => array_key_exists('project_id', $data) ? $data['project_id'] : $transaction->project_id,
                'salary_month' => array_key_exists('salary_month', $data) ? $data['salary_month'] : (($newType === TransactionType::INCOME && (($data['revenue_nature'] ?? ($transaction->revenue_nature instanceof \BackedEnum ? $transaction->revenue_nature->value : $transaction->revenue_nature))) === RevenueNature::RETAINER->value) ? date('Y-m', strtotime($data['transaction_date'] ?? $transaction->transaction_date)) : $transaction->salary_month),
                'expense_cycle' => $amortizationAttrs['expense_cycle'],
                'allocation_months' => $amortizationAttrs['allocation_months'],
                'allocation_start_month' => $amortizationAttrs['allocation_start_month'],
                'transaction_date' => $data['transaction_date'] ?? $transaction->transaction_date,
                'description' => array_key_exists('description', $data) ? $data['description'] : $transaction->description,
                'attachment_path' => $data['attachment_path'] ?? $transaction->attachment_path,
            ]);

            $amortizationService->syncAllocations($transaction);

            // 5. تطبيق الأثر المالي الجديد على الحساب الجديد
            if ($newStatus === TransactionStatus::COMPLETED) {
                $targetAccount = ($newAccountId == $oldAccount->id)
                    ? $oldAccount
                    : FinancialAccount::where('id', $newAccountId)->lockForUpdate()->firstOrFail();

                $this->applyBalanceEffect($targetAccount, $newType, $newAmount);
            }

            return $transaction->fresh(['category', 'account', 'creator', 'project', 'expenseAllocations']);
        });
    }

    /**
     * تطبيق الأثر المالي على رصيد الحساب باستخدام bcmath
     */
    protected function applyBalanceEffect(FinancialAccount $account, TransactionType|string $type, string $amount): void
    {
        $typeVal = is_string($type) ? $type : $type->value;
        $current = number_format((float) $account->current_balance, 2, '.', '');

        if ($typeVal === TransactionType::INCOME->value) {
            $account->current_balance = bcadd($current, $amount, 2);
        } else {
            // التحقق الصارم من عدم تحول الرصيد لسالب
            if (bccomp($current, $amount, 2) === -1) {
                throw ValidationException::withMessages([
                    'amount' => ["رصيد وسيلة الدفع / الحساب المالي ({$account->name}) غير كافٍ لإتمام عملية الصرف. الرصيد المتاح: " . number_format((float) $current, 2) . " {$account->currency}، والمطلوب صرفه: " . number_format((float) $amount, 2) . " {$account->currency}."]
                ]);
            }
            $account->current_balance = bcsub($current, $amount, 2);
        }

        $account->save();
    }

    /**
     * عكس الأثر المالي على رصيد الحساب باستخدام bcmath
     */
    protected function reverseBalanceEffect(FinancialAccount $account, TransactionType|string $type, string $amount): void
    {
        $typeVal = is_string($type) ? $type : $type->value;
        $current = number_format((float) $account->current_balance, 2, '.', '');

        if ($typeVal === TransactionType::INCOME->value) {
            // عكس الإيراد = خصمه من الرصيد مع التحقق الصارم من عدم تحول الرصيد لسالب
            if (bccomp($current, $amount, 2) === -1) {
                throw ValidationException::withMessages([
                    'amount' => ["رصيد وسيلة الدفع / الحساب المالي ({$account->name}) غير كافٍ لخصم مبلغ الإيراد الملغى. الرصيد الحالي: " . number_format((float) $current, 2) . " {$account->currency}، ومبلغ الإيراد: " . number_format((float) $amount, 2) . " {$account->currency}."]
                ]);
            }
            $account->current_balance = bcsub($current, $amount, 2);
        } else {
            // عكس المصروف = إرجاعه للرصيد
            $account->current_balance = bcadd($current, $amount, 2);
        }

        $account->save();
    }

    /**
     * استنتاج وتجهيز الكيان والاسم النصي المستفيد
     */
    protected function resolveEntity(array $data, ?FinancialTransaction $existing = null): array
    {
        $entityType = null;
        $entityId = null;
        $beneficiaryName = $data['beneficiary_name'] ?? $existing?->beneficiary_name ?? '';

        if (!empty($data['user_id'])) {
            $user = User::find($data['user_id']);
            if ($user) {
                $entityType = User::class;
                $entityId = $user->id;
                if (empty($beneficiaryName)) {
                    $beneficiaryName = $user->name;
                }
            }
        } elseif (!empty($data['client_id'])) {
            $client = Client::find($data['client_id']);
            if ($client) {
                $entityType = Client::class;
                $entityId = $client->id;
                if (empty($beneficiaryName)) {
                    $beneficiaryName = $client->name;
                }
            }
        } elseif (!empty($data['entity_type']) && !empty($data['entity_id'])) {
            $entityType = $data['entity_type'];
            $entityId = $data['entity_id'];
            if (empty($beneficiaryName)) {
                if ($entityType === User::class || $entityType === 'App\Models\User') {
                    $u = User::find($entityId);
                    if ($u) $beneficiaryName = $u->name;
                } elseif ($entityType === Client::class || $entityType === 'App\Models\Client') {
                    $c = Client::find($entityId);
                    if ($c) $beneficiaryName = $c->name;
                }
            }
        }

        return [$entityType, $entityId, trim($beneficiaryName)];
    }

    /**
     * توليد كود مالي فريد متسلسل لكل شهر (مثال: TRX-202611-00001)
     */
    protected function generateTransactionNumber(): string
    {
        $prefix = 'TRX-' . date('Ym') . '-';
        
        $latest = FinancialTransaction::withTrashed()
            ->where('transaction_number', 'like', $prefix . '%')
            ->orderBy('id', 'desc')
            ->first();

        if ($latest && preg_match('/-(\d+)$/', $latest->transaction_number, $matches)) {
            $sequence = (int) $matches[1] + 1;
        } else {
            $sequence = 1;
        }

        return $prefix . str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
    }
}
