<?php

namespace App\Modules\Finance\Requests;

use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\RevenueNature;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['sometimes', 'required', 'string', Rule::enum(TransactionType::class)],
            'category_id' => ['sometimes', 'required', 'integer', 'exists:financial_categories,id'],
            'account_id' => ['sometimes', 'required', 'integer', 'exists:financial_accounts,id'],
            'amount' => [
                'sometimes',
                'required',
                'numeric',
                'gt:0',
                'max:999999999.99',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],
            'currency' => ['nullable', 'string', 'size:3'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:9999.9999'],
            'payment_method' => ['sometimes', 'nullable', 'string', Rule::enum(PaymentMethod::class)],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::enum(TransactionStatus::class)],

            'entity_type' => ['nullable', 'string', 'max:100'],
            'entity_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'beneficiary_name' => ['nullable', 'string', 'min:2', 'max:191'],

            'revenue_nature' => ['nullable', 'string', Rule::enum(RevenueNature::class)],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],
            'salary_month' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],

            'transaction_date' => [
                'sometimes',
                'required',
                'date',
                'date_format:Y-m-d',
                'after_or_equal:2020-01-01',
                'before_or_equal:' . date('Y-m-d', strtotime('+1 year')),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator) {
            $transaction = $this->route('transaction');
            if ($transaction && $transaction->status === TransactionStatus::VOIDED) {
                $validator->errors()->add('status', 'لا يمكن تعديل معاملة مالية ملغاة أو باطلة نهائياً.');
                return;
            }

            $type = $this->input('type', $transaction?->type?->value ?? TransactionType::EXPENSE->value);
            $accountId = $this->input('account_id', $transaction?->account_id);
            $amount = $this->input('amount', $transaction?->amount);

            // فحص كفاية الرصيد في حالة المصروف
            if ($type === TransactionType::EXPENSE->value && $accountId && is_numeric($amount)) {
                $account = \App\Modules\Finance\Models\FinancialAccount::find($accountId);
                if ($account) {
                    $availableBalance = (float) $account->current_balance;
                    // إذا كان التعديل على نفس المعاملة ونفس الحساب وكانت المعاملة الأصلية مكتملة
                    if ($transaction && $transaction->account_id == $accountId && $transaction->status === TransactionStatus::COMPLETED) {
                        if ($transaction->type === TransactionType::EXPENSE) {
                            $availableBalance += (float) $transaction->amount;
                        } else {
                            $availableBalance -= (float) $transaction->amount;
                        }
                    }

                    $availableStr = number_format($availableBalance, 2, '.', '');
                    $amountStr = number_format((float) $amount, 2, '.', '');

                    if (bccomp($availableStr, $amountStr, 2) === -1) {
                        $validator->errors()->add(
                            'amount',
                            "رصيد وسيلة الدفع / الحساب المالي ({$account->name}) غير كافٍ لإتمام عملية التعديل. الرصيد المتاح: " . number_format($availableBalance, 2) . " {$account->currency}، والمطلوب صرفه: " . number_format((float) $amount, 2) . " {$account->currency}."
                        );
                    }
                }
            }

            // منع تكرار صرف الراتب لنفس الموظف لنفس الشهر عند التعديل
            $targetSalaryMonth = $this->has('salary_month') ? $this->input('salary_month') : $transaction?->salary_month;
            $userId = $this->input('user_id') ?: (
                in_array($this->input('entity_type'), [\App\Models\User::class, 'App\Models\User']) ? $this->input('entity_id') : (
                    ($transaction && $transaction->entity_type === \App\Models\User::class) ? $transaction->entity_id : null
                )
            );

            if ($type === TransactionType::EXPENSE->value && $userId && $targetSalaryMonth) {
                $existingSalary = \App\Modules\Finance\Models\FinancialTransaction::where('type', TransactionType::EXPENSE)
                    ->where('status', '!=', TransactionStatus::VOIDED)
                    ->where('entity_type', \App\Models\User::class)
                    ->where('entity_id', $userId)
                    ->where('salary_month', $targetSalaryMonth)
                    ->when($transaction, fn($q) => $q->where('id', '!=', $transaction->id))
                    ->first();

                if ($existingSalary) {
                    $empUser = \App\Models\User::find($userId);
                    $empName = $empUser ? $empUser->name : 'الموظف';
                    $validator->errors()->add(
                        'salary_month',
                        "تم صرف راتب شهر ({$targetSalaryMonth}) للموظف ({$empName}) مسبقاً بموجب المعاملة رقم [{$existingSalary->transaction_number}]. يمنع النظام صرف الراتب مرتين لنفس الشهر."
                    );
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'amount.numeric' => 'المبلغ المالي يجب أن يكون رقماً صحيحاً فقط ولا يحتوي على حروف.',
            'amount.gt' => 'المبلغ المالي يجب أن يكون أكبر من الصفر.',
            'amount.max' => 'المبلغ المالي يتجاوز الحد الأقصى المسموح به في النظام.',
            'amount.regex' => 'المبلغ المالي يجب ألا يحتوي على أكثر من منزلتين عشريتين.',
            'transaction_date.date_format' => 'صيغة تاريخ المعاملة يجب أن تكون YYYY-MM-DD.',
            'salary_month.regex' => 'شهر الراتب يجب أن يكون بصيغة سنة-شهر صالحة (مثال: 2026-10).',
            'attachment.mimes' => 'المرفق يجب أن يكون ملف PDF أو صورة بتنسيق (JPG, PNG, JPEG).',
            'attachment.max' => 'حجم ملف المرفق لا يجب أن يتجاوز 5 ميجابايت.',
        ];
    }
}
