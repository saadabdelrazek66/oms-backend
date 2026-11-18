<?php

namespace App\Modules\Finance\Requests;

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
        $categoryId = $this->route('category')?->id;

        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'type' => ['required', 'string', Rule::enum(TransactionType::class)],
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
            'slug.unique' => 'المعرف الفريد (slug) مستخدم بالفعل.',
            'color.regex' => 'كود اللون يجب أن يكون بتنسيق HEX صالح (مثال: #6366f1).',
        ];
    }
}
