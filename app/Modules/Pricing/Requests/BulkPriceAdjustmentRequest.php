<?php

namespace App\Modules\Pricing\Requests;

use App\Modules\Pricing\Enums\PriceAdjustmentType;
use App\Modules\Pricing\Enums\RoundingMode;
use App\Modules\Pricing\Models\PricingCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class BulkPriceAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        if ($this->has('reason') && $this->input('reason') !== null) {
            $merged['reason'] = trim((string) $this->input('reason'));
        }
        if ($this->has('currency') && $this->input('currency') !== null) {
            $c = strtoupper(trim((string) $this->input('currency')));
            $merged['currency'] = $c === '' ? null : $c;
        }
        if (!empty($merged)) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        $supportedCurrencies = config('pricing.defaults.supported_currencies', ['EGP', 'USD', 'SAR', 'AED', 'EUR', 'GBP']);

        return [
            'adjustment_type' => ['required', 'string', Rule::enum(PriceAdjustmentType::class)],
            'adjustment_value' => [
                'required',
                'numeric',
                'gt:0',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],
            'rounding_mode' => ['nullable', 'string', Rule::enum(RoundingMode::class)],
            'scope_type' => ['required', 'string', Rule::in(['all', 'category', 'selected'])],
            'category_id' => ['nullable', 'integer', 'required_if:scope_type,category'],
            'service_ids' => ['nullable', 'array', 'required_if:scope_type,selected', 'min:1'],
            'service_ids.*' => ['required', 'integer', 'distinct', 'exists:pricing_services,id'],
            'currency' => ['nullable', 'string', 'size:3', Rule::in($supportedCurrencies)],
            'include_inactive' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $type = PriceAdjustmentType::tryFrom((string) $this->input('adjustment_type'));
            $value = (float) $this->input('adjustment_value');

            if ($type) {
                if ($type === PriceAdjustmentType::PERCENTAGE_INCREASE) {
                    $maxPct = (float) config('pricing.validation.max_percentage_adjustment', 500.0);
                    if ($value > $maxPct) {
                        $validator->errors()->add('adjustment_value', "نسبة الزيادة لا يمكن أن تتجاوز {$maxPct}%.");
                    }
                } elseif ($type === PriceAdjustmentType::PERCENTAGE_DECREASE) {
                    if ($value >= 100) {
                        $validator->errors()->add('adjustment_value', 'نسبة التخفيض يجب أن تكون أقل من 100%.');
                    }
                } else {
                    $maxFixed = (float) config('pricing.validation.max_fixed_adjustment', 99999999.99);
                    if ($value > $maxFixed) {
                        $validator->errors()->add('adjustment_value', 'قيمة التعديل الثابت تتجاوز الحد الأقصى المسموح به.');
                    }
                }
            }

            if ($this->input('scope_type') === 'category' && $this->filled('category_id')) {
                $exists = PricingCategory::where('id', (int) $this->input('category_id'))->exists();
                if (!$exists) {
                    $validator->errors()->add('category_id', 'التصنيف المحدد غير موجود أو محذوف.');
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'adjustment_type.required' => 'نوع التعديل السعري مطلوب.',
            'adjustment_value.required' => 'قيمة أو نسبة التعديل مطلوبة.',
            'adjustment_value.numeric' => 'قيمة التعديل يجب أن تكون رقماً صحيحاً.',
            'adjustment_value.gt' => 'قيمة التعديل يجب أن تكون أكبر من صفر.',
            'adjustment_value.regex' => 'قيمة التعديل يجب ألا تتجاوز منزلتين عشريتين.',
            'scope_type.required' => 'نطاق تطبيق التعديل مطلوب.',
            'scope_type.in' => 'نطاق التطبيق المحدد غير صالح.',
            'category_id.required_if' => 'يرجى اختيار التصنيف المستهدف.',
            'service_ids.required_if' => 'يرجى تحديد خدمة واحدة على الأقل.',
            'service_ids.min' => 'يرجى تحديد خدمة واحدة على الأقل.',
            'service_ids.*.exists' => 'إحدى الخدمات المحددة غير موجودة.',
            'currency.in' => 'العملة المحددة غير مدعومة.',
            'reason.max' => 'سبب التعديل يجب ألا يتجاوز 500 حرف.',
        ];
    }
}
