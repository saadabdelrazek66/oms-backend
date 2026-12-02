<?php

namespace App\Modules\Finance\Requests;

use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\RevenueNature;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Controlled by permission middleware in routes
    }

    public function rules(): array
    {
        return [
            // 1. النوع الأساسي للمعاملة
            'type' => ['required', 'string', Rule::enum(TransactionType::class)],

            // 2. التصنيف والخزينة
            'category_id' => ['required', 'integer', 'exists:financial_categories,id'],
            'account_id' => ['required', 'integer', 'exists:financial_accounts,id'],

            // 3. المبلغ المالي بدقة (يمنع الحروف، السالب، الصفر، والقيم غير الواقعية)
            'amount' => [
                'required',
                'numeric',
                'gt:0',
                'max:999999999.99',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],
            'currency' => ['nullable', 'string', 'size:3'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0', 'max:9999.9999'],

            // 4. وسيلة الدفع والرقم المرجعي (تحدد تلقائياً من نوع الحساب إن لم تُرسل)
            'payment_method' => ['nullable', 'string', Rule::enum(PaymentMethod::class)],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::enum(TransactionStatus::class)],

            // 5. ربط الطرف المعني (موظف / عميل / طرف خارجي)
            'entity_type' => ['nullable', 'string', 'max:100'],
            'entity_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'beneficiary_name' => ['nullable', 'string', 'min:2', 'max:191'],

            // 6. حقول الإيرادات والمشاريع
            'revenue_nature' => ['nullable', 'string', Rule::enum(RevenueNature::class)],
            'project_id' => ['nullable', 'integer', 'exists:projects,id'],

            // 7. حقول الرواتب والعقود الشهرية ودورية المصروف
            'salary_month' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'allow_duplicate_salary' => ['nullable', 'boolean'],
            'allow_duplicate_retainer' => ['nullable', 'boolean'],
            'expense_cycle' => ['nullable', 'string', Rule::enum(ExpenseCycle::class)],
            'allocation_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'allocation_start_month' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],

            // 8. التاريخ والمرفقات
            'transaction_date' => [
                'required',
                'date',
                'date_format:Y-m-d',
                'after_or_equal:2020-01-01',
                'before_or_equal:' . date('Y-m-d', strtotime('+1 year')),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'attachment' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'], // 5MB max
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator) {
            $type = $this->input('type');
            $categoryId = $this->input('category_id');
            $beneficiaryName = trim((string) $this->input('beneficiary_name'));
            $userId = $this->input('user_id') ?: (in_array($this->input('entity_type'), [\App\Models\User::class, 'App\Models\User']) ? $this->input('entity_id') : null);
            $clientId = $this->input('client_id') ?: (in_array($this->input('entity_type'), [\App\Models\Client::class, 'App\Models\Client']) ? $this->input('entity_id') : null);

            // التحقق من توافق نوع التصنيف مع نوع المعاملة
            if ($categoryId) {
                $category = FinancialCategory::find($categoryId);
                if ($category && $category->type->value !== $type) {
                    $validator->errors()->add(
                        'category_id',
                        "التصنيف المختار ({$category->name}) هو تصنيف {$category->type->labelAr()} ولا يتطابق مع نوع المعاملة المحدد ({$type})."
                    );
                }

                // التحقق الخاص بالرواتب
                if ($category && $category->slug === 'salaries') {
                    if (!$userId && empty($beneficiaryName)) {
                        $validator->errors()->add(
                            'beneficiary_name',
                            'في بند الرواتب، يجب اختيار موظف من النظام أو كتابة اسم الشخص المستحق للراتب.'
                        );
                    }
                }

                // التحقق من المصروفات الثابتة محددة القيمة (مثل الإيجار)
                if ($category && $category->type === TransactionType::EXPENSE && $category->cost_type === 'fixed' && (float) $category->fixed_amount > 0) {
                    $inputAmount = (string) $this->input('amount');
                    $expectedAmount = (string) $category->fixed_amount;
                    if (bccomp($inputAmount, $expectedAmount, 2) !== 0) {
                        $validator->errors()->add(
                            'amount',
                            "قيمة هذا البند ({$category->name}) محددة ومثبتة مسبقاً بمبلغ " . number_format((float) $category->fixed_amount, 2) . " ج.م، ولا يمكن تغييرها إلا من شاشة (أقسام وتصنيفات الحسابات)."
                        );
                    }
                }
            }

            // منع تسجيل صرف الراتب مرتين لنفس الموظف لنفس الشهر نهائياً
            $salaryMonth = $this->input('salary_month');
            if ($type === TransactionType::EXPENSE->value && $userId && $salaryMonth) {
                $existingSalary = \App\Modules\Finance\Models\FinancialTransaction::where('type', TransactionType::EXPENSE)
                    ->where('status', '!=', \App\Modules\Finance\Enums\TransactionStatus::VOIDED)
                    ->where('entity_type', \App\Models\User::class)
                    ->where('entity_id', $userId)
                    ->where('salary_month', $salaryMonth)
                    ->first();

                if ($existingSalary) {
                    $empUser = \App\Models\User::find($userId);
                    $empName = $empUser ? $empUser->name : 'الموظف';
                    $validator->errors()->add(
                        'salary_month',
                        "تم صرف راتب شهر ({$salaryMonth}) للموظف ({$empName}) مسبقاً بموجب المعاملة رقم [{$existingSalary->transaction_number}] بمبلغ " . number_format((float) $existingSalary->amount, 2) . " ج.م. غير مسموح بتكرار صرف الراتب لنفس الشهر لمنع الازدواجية المالية."
                    );
                }
            }

            // في المقبوضات: إذا لم يتم اختيار عميل ولم يكتب اسم، يجب توفير اسم الجهة الدافعة
            if ($type === TransactionType::INCOME->value) {
                if (!$clientId && empty($beneficiaryName)) {
                    $validator->errors()->add(
                        'beneficiary_name',
                        'يجب تحديد العميل المسجل في النظام أو كتابة اسم المصدر / الطرف الدافع.'
                    );
                }

                // فحص تكرار سداد العقد الشهري المستمر (Retainer) لنفس العميل في نفس الشهر
                $revenueNature = $this->input('revenue_nature');
                $isRetainer = ($revenueNature === RevenueNature::RETAINER->value || $revenueNature === 'recurring_retainer');
                if (!$isRetainer && $categoryId) {
                    $catObj = FinancialCategory::find($categoryId);
                    if ($catObj && ($catObj->slug === 'client_monthly_retainers' || str_contains($catObj->name, 'عقود شهرية') || stripos($catObj->name, 'retainer') !== false)) {
                        $isRetainer = true;
                    }
                }

                if ($isRetainer && $clientId && !$this->boolean('allow_duplicate_retainer')) {
                    $trxDate = $this->input('transaction_date', date('Y-m-d'));
                    $month = date('Y-m', strtotime($trxDate));

                    $existingRetainer = \App\Modules\Finance\Models\FinancialTransaction::where('type', TransactionType::INCOME)
                        ->where('status', '!=', \App\Modules\Finance\Enums\TransactionStatus::VOIDED)
                        ->where(function ($q) use ($clientId) {
                            $q->where(function ($sub) use ($clientId) {
                                $sub->where('entity_type', \App\Models\Client::class)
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
                        ->first();

                    if ($existingRetainer) {
                        $client = \App\Models\Client::find($clientId);
                        $clientName = $client ? $client->name : 'هذا العميل';
                        $amountFormatted = number_format((float) $existingRetainer->amount, 2);

                        $validator->errors()->add(
                            'revenue_nature',
                            "تم تسجيل سداد إيراد العقد الشهري المستمر لـ ({$clientName}) لشهر ({$month}) مسبقاً بموجب المعاملة رقم [{$existingRetainer->transaction_number}] بمبلغ {$amountFormatted} {$existingRetainer->currency} بتاريخ {$existingRetainer->transaction_date}. يلزم تأكيد رغبتك في إضافة دفعة ثانية لهذا الشهر للمتابعة."
                        );
                    }
                }
            }

            // التحقق من تحديد عدد الشهور عند اختيار دورية مصروف مخصصة
            if ($type === TransactionType::EXPENSE->value && $this->input('expense_cycle') === ExpenseCycle::CUSTOM->value && !$this->filled('allocation_months')) {
                $validator->errors()->add('allocation_months', 'يرجى تحديد عدد الأشهر عند اختيار مدة توزيع مخصصة.');
            }

            // التحقق من كفاية رصيد الخزينة/المحفظة في حالة المصروف لمنع الرصيد السالب نهائياً
            if ($type === TransactionType::EXPENSE->value && $this->filled('account_id') && $this->filled('amount') && is_numeric($this->input('amount'))) {
                $account = \App\Modules\Finance\Models\FinancialAccount::find($this->input('account_id'));
                if ($account) {
                    $amountVal = number_format((float) $this->input('amount'), 2, '.', '');
                    $balanceVal = number_format((float) $account->current_balance, 2, '.', '');
                    if (bccomp($balanceVal, $amountVal, 2) === -1) {
                        $validator->errors()->add(
                            'amount',
                            "رصيد وسيلة الدفع / الحساب المالي ({$account->name}) غير كافٍ لإتمام عملية الصرف. الرصيد المتاح حالياً: " . number_format((float)$balanceVal, 2) . " {$account->currency}، بينما المبلغ المراد صرفه: " . number_format((float)$amountVal, 2) . " {$account->currency}. غير مسموح بتحول رصيد أي وسيلة دفع إلى سالب."
                        );
                    }
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'type.required' => 'نوع المعاملة المالي (إيراد أو مصروف) مطلوب.',
            'type.enum' => 'نوع المعاملة المالي غير صالح.',
            'category_id.required' => 'قسم / تصنيف المعاملة مطلوب.',
            'category_id.exists' => 'التصنيف المالي المختار غير موجود في النظام.',
            'account_id.required' => 'الخزينة أو الحساب البنكي مطلوب لتحديد حركة الأموال.',
            'account_id.exists' => 'الحساب أو الخزينة المحددة غير صالحة.',
            'amount.required' => 'مبلغ المعاملة المالية مطلوب.',
            'amount.numeric' => 'المبلغ المالي يجب أن يكون رقماً صحيحاً فقط ولا يحتوي على حروف.',
            'amount.gt' => 'المبلغ المالي يجب أن يكون أكبر من الصفر.',
            'amount.max' => 'المبلغ المالي يتجاوز الحد الأقصى المسموح به في النظام.',
            'amount.regex' => 'المبلغ المالي يجب ألا يحتوي على أكثر من منزلتين عشريتين (قروش/سنتات).',
            'transaction_date.required' => 'تاريخ المعاملة الفعلي مطلوب.',
            'transaction_date.date_format' => 'صيغة تاريخ المعاملة يجب أن تكون YYYY-MM-DD.',
            'transaction_date.after_or_equal' => 'تاريخ المعاملة غير واقعي ولا يمكن أن يسبق سنة 2020.',
            'transaction_date.before_or_equal' => 'تاريخ المعاملة لا يمكن أن يتجاوز سنة من تاريخ اليوم.',
            'salary_month.regex' => 'شهر الراتب يجب أن يكون بصيغة سنة-شهر صالحة (مثال: 2026-10).',
            'expense_cycle.enum' => 'دورية المصروف المحددة غير صالحة.',
            'allocation_months.integer' => 'عدد أشهر التوزيع يجب أن يكون رقماً صحيحاً.',
            'allocation_months.min' => 'عدد أشهر التوزيع يجب أن يكون شهراً واحداً على الأقل.',
            'allocation_months.max' => 'عدد أشهر التوزيع لا يمكن أن يتجاوز 120 شهراً.',
            'allocation_start_month.regex' => 'شهر بداية التوزيع يجب أن يكون بصيغة YYYY-MM.',
            'revenue_nature.enum' => 'طبيعة الإيراد المحددة غير صالحة.',
            'revenue_nature.Illuminate\Validation\Rules\Enum' => 'طبيعة الإيراد المحددة غير صالحة.',
            'beneficiary_name.required' => 'اسم الجهة أو المستفيد مطلوب.',
            'beneficiary_name.min' => 'اسم الجهة أو المستفيد يجب ألا يقل عن حرفين.',
            'beneficiary_name.max' => 'اسم الجهة أو المستفيد يجب ألا يتجاوز 191 حرفاً.',
            'client_id.exists' => 'العميل المختار غير موجود بالنظام.',
            'user_id.exists' => 'الموظف المختار غير موجود بالنظام.',
            'attachment.mimes' => 'المرفق يجب أن يكون ملف PDF أو صورة بتنسيق (JPG, PNG, JPEG).',
            'attachment.max' => 'حجم ملف المرفق لا يجب أن يتجاوز 5 ميجابايت.',
        ];
    }
}
