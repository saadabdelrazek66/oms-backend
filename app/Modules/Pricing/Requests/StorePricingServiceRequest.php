<?php

namespace App\Modules\Pricing\Requests;

use App\Modules\Pricing\Enums\ServiceBillingType;
use App\Modules\Pricing\Models\PricingCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePricingServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if ($this->has('name')) {
            $merged['name'] = trim((string) $this->input('name'));
        }
        if ($this->has('code') && $this->input('code') !== null) {
            $code = strtoupper(trim((string) $this->input('code')));
            $merged['code'] = $code === '' ? null : $code;
        }
        if ($this->has('currency') && $this->input('currency') !== null) {
            $merged['currency'] = strtoupper(trim((string) $this->input('currency')));
        }
        if ($this->has('summary') && $this->input('summary') !== null) {
            $merged['summary'] = trim((string) $this->input('summary'));
        }
        if (is_array($this->input('deliverables'))) {
            $cleaned = array_values(array_filter(
                array_map(fn ($item) => is_string($item) ? trim($item) : '', $this->input('deliverables')),
                fn ($item) => $item !== ''
            ));
            $merged['deliverables'] = $cleaned;
        }

        if (!empty($merged)) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        $maxDeliverables = (int) config('pricing.validation.max_deliverables_count', 30);
        $maxDeliverableLen = (int) config('pricing.validation.max_deliverable_length', 255);
        $maxPrice = (float) config('pricing.validation.max_unit_price', 999999999.99);
        $supportedCurrencies = config('pricing.defaults.supported_currencies', ['EGP', 'USD', 'SAR', 'AED', 'EUR', 'GBP']);

        return [
            'category_id' => ['nullable', 'integer', 'exists:pricing_categories,id'],
            'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9\-_]+$/', Rule::unique('pricing_services', 'code')],
            'name' => ['required', 'string', 'min:2', 'max:191'],
            'summary' => ['nullable', 'string', 'max:2000'],
            'deliverables' => ['required', 'array', 'min:1', "max:{$maxDeliverables}"],
            'deliverables.*' => ['required', 'string', 'min:2', "max:{$maxDeliverableLen}"],
            'billing_type' => ['required', 'string', Rule::enum(ServiceBillingType::class)],
            'unit_price' => [
                'required',
                'numeric',
                'gt:0',
                "max:{$maxPrice}",
                'regex:/^\d+(\.\d{1,2})?$/',
            ],
            'currency' => ['nullable', 'string', 'size:3', Rule::in($supportedCurrencies)],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:99999'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($this->filled('category_id')) {
                $existsActive = PricingCategory::where('id', $this->input('category_id'))->exists();
                if (!$existsActive) {
                    $validator->errors()->add('category_id', 'التصنيف المحدد غير متاح أو محذوف.');
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'category_id.exists' => 'التصنيف المحدد غير موجود في النظام.',
            'code.regex' => 'كود الخدمة يجب أن يحتوي على حروف إنجليزية وأرقام وشرطات (- أو _) فقط.',
            'code.unique' => 'كود الخدمة مستخدم بالفعل لخدمة أخرى.',
            'name.required' => 'اسم الخدمة مطلوب.',
            'name.min' => 'اسم الخدمة يجب أن يكون حرفين على الأقل.',
            'name.max' => 'اسم الخدمة يجب ألا يتجاوز 191 حرفاً.',
            'deliverables.required' => 'يجب إضافة نقطة واحدة على الأقل توضح ما توفره الخدمة.',
            'deliverables.min' => 'يجب إدخال ميزة أو نقطة تفصيلية واحدة على الأقل للخدمة.',
            'deliverables.max' => 'تم تجاوز الحد الأقصى لعدد نقاط الخدمة المسموح به.',
            'deliverables.*.required' => 'لا يمكن ترك نقطة الميزة فارغة.',
            'deliverables.*.min' => 'كل نقطة في تفاصيل الخدمة يجب أن تكون حرفين على الأقل.',
            'deliverables.*.max' => 'طول النقطة الواحدة يجب ألا يتجاوز 255 حرفاً.',
            'billing_type.required' => 'نوع التسعير للخدمة مطلوب.',
            'unit_price.required' => 'سعر الخدمة مطلوب.',
            'unit_price.numeric' => 'سعر الخدمة يجب أن يكون رقماً صحيحاً.',
            'unit_price.gt' => 'سعر الخدمة يجب أن يكون أكبر من صفر.',
            'unit_price.max' => 'سعر الخدمة يتجاوز الحد الأقصى المسموح به.',
            'unit_price.regex' => 'سعر الخدمة يجب ألا يتجاوز منزلتين عشريتين.',
            'currency.in' => 'العملة المختارة غير مدعومة.',
        ];
    }
}
