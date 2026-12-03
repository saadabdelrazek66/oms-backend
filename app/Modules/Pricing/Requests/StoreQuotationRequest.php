<?php

namespace App\Modules\Pricing\Requests;

use App\Models\Client;
use App\Modules\Pricing\Enums\DiscountType;
use App\Modules\Pricing\Enums\DocumentType;
use App\Modules\Pricing\Enums\QuotationStatus;
use App\Modules\Pricing\Enums\ServiceBillingType;
use App\Modules\Pricing\Models\PricingService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreQuotationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        foreach (['title', 'client_name', 'client_company', 'client_phone', 'client_email', 'client_address', 'notes', 'terms_and_conditions'] as $field) {
            if ($this->has($field) && $this->input($field) !== null) {
                $val = trim((string) $this->input($field));
                $merged[$field] = $val === '' ? null : $val;
            }
        }

        if ($this->has('currency') && $this->input('currency') !== null) {
            $merged['currency'] = strtoupper(trim((string) $this->input('currency')));
        }

        if (is_array($this->input('items'))) {
            $cleanedItems = [];
            foreach ($this->input('items') as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (isset($item['service_name']) && $item['service_name'] !== null) {
                    $item['service_name'] = trim((string) $item['service_name']);
                }
                if (isset($item['description']) && $item['description'] !== null) {
                    $desc = trim((string) $item['description']);
                    $item['description'] = $desc === '' ? null : $desc;
                }
                if (isset($item['deliverables']) && is_array($item['deliverables'])) {
                    $item['deliverables'] = array_values(array_filter(
                        array_map(fn ($d) => is_string($d) ? trim($d) : '', $item['deliverables']),
                        fn ($d) => $d !== ''
                    ));
                }
                $cleanedItems[] = $item;
            }
            $merged['items'] = $cleanedItems;
        }

        if (!empty($merged)) {
            $this->merge($merged);
        }
    }

    public function rules(): array
    {
        $supportedCurrencies = config('pricing.defaults.supported_currencies', ['EGP', 'USD', 'SAR', 'AED', 'EUR', 'GBP']);
        $maxItems = (int) config('pricing.validation.max_items_per_quotation', 100);
        $maxDeliverables = (int) config('pricing.validation.max_deliverables_count', 30);
        $maxDeliverableLen = (int) config('pricing.validation.max_deliverable_length', 255);
        $maxPrice = (float) config('pricing.validation.max_unit_price', 999999999.99);
        $maxQty = (float) config('pricing.validation.max_quantity', 99999.99);

        return [
            'document_type' => ['required', 'string', Rule::enum(DocumentType::class)],
            'status' => ['nullable', 'string', Rule::enum(QuotationStatus::class)],
            'title' => ['nullable', 'string', 'max:200'],

            'client_id' => ['nullable', 'integer', 'exists:clients,id'],
            'client_name' => ['nullable', 'string', 'min:2', 'max:191'],
            'client_company' => ['nullable', 'string', 'max:191'],
            'client_phone' => ['nullable', 'string', 'max:50'],
            'client_email' => ['nullable', 'email:rfc', 'max:150'],
            'client_address' => ['nullable', 'string', 'max:255'],

            'issue_date' => ['required', 'date', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date', 'date_format:Y-m-d', 'after_or_equal:issue_date'],
            'currency' => ['nullable', 'string', 'size:3', Rule::in($supportedCurrencies)],

            'discount_type' => ['nullable', 'string', Rule::enum(DiscountType::class)],
            'discount_value' => ['nullable', 'numeric', 'min:0', "max:{$maxPrice}", 'regex:/^\d+(\.\d{1,2})?$/'],
            'tax_rate' => ['nullable', 'numeric', 'min:0', 'max:100', 'regex:/^\d+(\.\d{1,2})?$/'],

            'notes' => ['nullable', 'string', 'max:3000'],
            'terms_and_conditions' => ['nullable', 'string', 'max:5000'],

            'items' => ['required', 'array', 'min:1', "max:{$maxItems}"],
            'items.*.pricing_service_id' => ['nullable', 'integer', 'exists:pricing_services,id'],
            'items.*.service_name' => ['nullable', 'string', 'min:2', 'max:191'],
            'items.*.service_code' => ['nullable', 'string', 'max:40'],
            'items.*.billing_type' => ['nullable', 'string', Rule::enum(ServiceBillingType::class)],
            'items.*.description' => ['nullable', 'string', 'max:2000'],
            'items.*.deliverables' => ['nullable', 'array', "max:{$maxDeliverables}"],
            'items.*.deliverables.*' => ['required', 'string', 'min:2', "max:{$maxDeliverableLen}"],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', "max:{$maxQty}", 'regex:/^\d+(\.\d{1,2})?$/'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0', "max:{$maxPrice}", 'regex:/^\d+(\.\d{1,2})?$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $clientId = $this->input('client_id');
            $clientName = trim((string) $this->input('client_name'));

            if ($clientId) {
                $clientExists = Client::where('id', (int) $clientId)->exists();
                if (!$clientExists) {
                    $validator->errors()->add('client_id', 'العميل المحدد غير متاح أو محذوف من النظام.');
                }
            } elseif ($clientName === '') {
                $validator->errors()->add('client_name', 'يجب اختيار عميل مسجل بالنظام أو كتابة اسم العميل / الجهة.');
            }

            $items = $this->input('items', []);
            if (!is_array($items) || empty($items)) {
                return;
            }

            $serviceIds = collect($items)->pluck('pricing_service_id')->filter()->unique()->map(fn ($id) => (int) $id)->all();
            $servicesMap = !empty($serviceIds)
                ? PricingService::whereIn('id', $serviceIds)->get()->keyBy('id')
                : collect();

            $subtotal = '0.00';

            foreach ($items as $index => $item) {
                if (!is_array($item)) {
                    continue;
                }

                $serviceId = !empty($item['pricing_service_id']) ? (int) $item['pricing_service_id'] : null;
                $catalogService = $serviceId ? $servicesMap->get($serviceId) : null;

                if ($serviceId && !$catalogService) {
                    $validator->errors()->add("items.{$index}.pricing_service_id", 'الخدمة المختارة غير متاحة أو محذوفة.');
                    continue;
                }

                $resolvedName = trim((string) ($item['service_name'] ?? $catalogService?->name ?? ''));
                if ($resolvedName === '') {
                    $validator->errors()->add("items.{$index}.service_name", 'اسم الخدمة أو البند مطلوب.');
                }

                $unitPrice = $item['unit_price'] ?? $catalogService?->unit_price;
                if ($unitPrice === null || $unitPrice === '') {
                    $validator->errors()->add("items.{$index}.unit_price", 'سعر الوحدة مطلوب.');
                    continue;
                }

                $qty = number_format((float) ($item['quantity'] ?? 0), 2, '.', '');
                $price = number_format((float) $unitPrice, 2, '.', '');
                $subtotal = bcadd($subtotal, bcmul($qty, $price, 2), 2);
            }

            $discountType = DiscountType::tryFrom((string) ($this->input('discount_type') ?: DiscountType::NONE->value)) ?? DiscountType::NONE;
            $discountValue = (float) ($this->input('discount_value') ?? 0);

            if ($discountType === DiscountType::PERCENTAGE && $discountValue > 100) {
                $validator->errors()->add('discount_value', 'نسبة الخصم لا يمكن أن تتجاوز 100%.');
            } elseif ($discountType === DiscountType::FIXED && bccomp(number_format($discountValue, 2, '.', ''), $subtotal, 2) === 1) {
                $validator->errors()->add('discount_value', 'قيمة الخصم الثابت لا يمكن أن تتجاوز إجمالي قيمة الخدمات.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'document_type.required' => 'نوع المستند (عرض سعر أو فاتورة) مطلوب.',
            'client_id.exists' => 'العميل المحدد غير موجود.',
            'client_name.min' => 'اسم العميل يجب أن يكون حرفين على الأقل.',
            'client_email.email' => 'صيغة البريد الإلكتروني للعميل غير صحيحة.',
            'issue_date.required' => 'تاريخ الإصدار مطلوب.',
            'issue_date.date_format' => 'صيغة تاريخ الإصدار يجب أن تكون YYYY-MM-DD.',
            'valid_until.after_or_equal' => 'تاريخ الصلاحية يجب أن يكون مساوياً لتاريخ الإصدار أو بعده.',
            'currency.in' => 'العملة المختارة غير مدعومة.',
            'discount_value.min' => 'قيمة الخصم لا يمكن أن تكون سالبة.',
            'discount_value.regex' => 'قيمة الخصم يجب ألا تتجاوز منزلتين عشريتين.',
            'tax_rate.min' => 'نسبة الضريبة لا يمكن أن تكون سالبة.',
            'tax_rate.max' => 'نسبة الضريبة لا يمكن أن تتجاوز 100%.',
            'tax_rate.regex' => 'نسبة الضريبة يجب ألا تتجاوز منزلتين عشريتين.',
            'items.required' => 'يجب إضافة خدمة واحدة على الأقل إلى العرض.',
            'items.min' => 'يجب إضافة خدمة واحدة على الأقل إلى العرض.',
            'items.*.quantity.required' => 'كمية الخدمة مطلوبة.',
            'items.*.quantity.gt' => 'كمية الخدمة يجب أن تكون أكبر من صفر.',
            'items.*.unit_price.min' => 'سعر الوحدة لا يمكن أن يكون سالباً.',
            'items.*.deliverables.*.min' => 'كل نقطة تفصيلية يجب أن تكون حرفين على الأقل.',
        ];
    }
}
