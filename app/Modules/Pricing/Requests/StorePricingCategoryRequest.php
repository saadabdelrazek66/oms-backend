<?php

namespace App\Modules\Pricing\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePricingCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('name')) {
            $this->merge(['name' => trim((string) $this->input('name'))]);
        }
        if ($this->has('description') && $this->input('description') !== null) {
            $this->merge(['description' => trim((string) $this->input('description'))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'color' => ['nullable', 'string', 'regex:/^#([a-fA-F0-9]{6}|[a-fA-F0-9]{3})$/'],
            'description' => ['nullable', 'string', 'max:500'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:99999'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'اسم تصنيف الخدمة مطلوب.',
            'name.min' => 'اسم تصنيف الخدمة يجب أن يكون حرفين على الأقل.',
            'name.max' => 'اسم تصنيف الخدمة يجب ألا يتجاوز 150 حرفاً.',
            'color.regex' => 'كود اللون يجب أن يكون بتنسيق HEX صالح (مثال: #0f172a).',
            'description.max' => 'وصف التصنيف يجب ألا يتجاوز 500 حرف.',
            'sort_order.integer' => 'ترتيب العرض يجب أن يكون رقماً صحيحاً.',
            'sort_order.min' => 'ترتيب العرض لا يمكن أن يكون سالباً.',
        ];
    }
}
