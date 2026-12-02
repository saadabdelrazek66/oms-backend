<?php

namespace App\Modules\Finance\Requests;

use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\TransactionType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $categoryId = $this->route('id') ?? $this->route('category')?->id ?? $this->route('category');

        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'type' => ['required', 'string', Rule::enum(TransactionType::class)],
            'cost_type' => ['nullable', 'string', 'in:fixed,variable'],
            'fixed_amount' => [
                'nullable',
                'numeric',
                'min:0',
                'max:999999999.99',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],
            'default_expense_cycle' => ['nullable', 'string', Rule::enum(ExpenseCycle::class)],
            'default_allocation_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'slug' => ['nullable', 'string', 'max:100', Rule::unique('financial_categories', 'slug')->ignore($categoryId)],
            'parent_id' => ['nullable', 'integer', 'exists:financial_categories,id'],
            'color' => ['nullable', 'string', 'regex:/^#([a-fA-F0-9]{6}|[a-fA-F0-9]{3})$/'],
            'icon' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'اسم القسم أو التصنيف المالي مطلوب.',
            'name.min' => 'اسم التصنيف يجب أن يكون على الأقل حرفين.',
            'type.required' => 'نوع التصنيف (مصروف أو إيراد) مطلوب.',
            'cost_type.in' => 'طبيعة المصروف يجب أن تكون مصروف ثابت أو مصروف متغير.',
            'fixed_amount.numeric' => 'قيمة المصروف الثابت يجب أن تكون قيمة رقمية صحيحة.',
            'fixed_amount.min' => 'قيمة المصروف الثابت لا يمكن أن تكون سالبة.',
            'fixed_amount.max' => 'قيمة المصروف الثابت تتجاوز الحد الأقصى المسموح به.',
            'fixed_amount.regex' => 'قيمة المصروف الثابت يجب ألا تتجاوز منزلتين عشريتين.',
            'slug.unique' => 'المعرف الفريد (slug) مستخدم بالفعل.',
            'color.regex' => 'كود اللون يجب أن يكون بتنسيق HEX صالح (مثال: #6366f1).',
        ];
    }
}
