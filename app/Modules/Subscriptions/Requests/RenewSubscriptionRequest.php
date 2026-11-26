<?php

namespace App\Modules\Subscriptions\Requests;

use App\Modules\Subscriptions\Enums\BillingCycle;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RenewSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Controlled by route permission middleware
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        if ($this->has('currency') && is_string($this->input('currency'))) {
            $normalized['currency'] = strtoupper(trim($this->input('currency')));
        }

        foreach (['invoice_reference', 'notes'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $trimmed = trim($this->input($field));
                $normalized[$field] = $trimmed === '' ? null : $trimmed;
            }
        }

        if (!empty($normalized)) {
            $this->merge($normalized);
        }
    }

    public function rules(): array
    {
        $supportedCurrencies = config('subscriptions.validation.supported_currencies', ['EGP', 'USD', 'SAR', 'AED', 'EUR', 'GBP']);
        $maxAmount = config('subscriptions.validation.max_amount', 99999999.99);
        $maxCustomCycleDays = (int) config('subscriptions.validation.max_custom_cycle_days', 3650);

        return [
            'new_expiry_date' => ['nullable', 'date', 'date_format:Y-m-d'],
            'amount_paid' => ['nullable', 'numeric', 'gte:0', "max:{$maxAmount}", 'regex:/^\d+(\.\d{1,2})?$/'],
            'currency' => ['nullable', 'string', 'size:3', Rule::in($supportedCurrencies)],
            'billing_cycle' => ['nullable', 'string', Rule::enum(BillingCycle::class)],
            'custom_cycle_days' => [
                Rule::requiredIf(fn() => $this->input('billing_cycle') === BillingCycle::CUSTOM_DAYS->value),
                'nullable',
                'integer',
                'min:1',
                "max:{$maxCustomCycleDays}",
            ],
            'invoice_reference' => ['nullable', 'string', 'max:191'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $newExpiryRaw = $this->input('new_expiry_date');
            if (empty($newExpiryRaw)) {
                return;
            }

            $routeParam = $this->route('subscription');
            $subscription = $routeParam instanceof Subscription
                ? $routeParam
                : (is_numeric($routeParam) ? Subscription::find((int) $routeParam) : null);

            if ($subscription && $subscription->next_expiry_date) {
                $newExpiry = \Carbon\Carbon::parse((string) $newExpiryRaw)->startOfDay();
                $currentExpiry = $subscription->next_expiry_date->copy()->startOfDay();

                if ($newExpiry->lte($currentExpiry)) {
                    $validator->errors()->add(
                        'new_expiry_date',
                        'تاريخ الانتهاء الجديد يجب أن يكون بعد تاريخ الانتهاء الحالي للاشتراك (' . $currentExpiry->toDateString() . ').'
                    );
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'new_expiry_date.date_format' => 'صيغة تاريخ الانتهاء الجديد يجب أن تكون YYYY-MM-DD.',
            'amount_paid.gte' => 'المبلغ المدفوع لا يمكن أن يكون سالباً.',
            'amount_paid.regex' => 'صيغة المبلغ المدفوع غير صالحة.',
            'currency.in' => 'العملة المختارة غير مدعومة.',
            'custom_cycle_days.required' => 'يرجى تحديد عدد أيام الدورة المخصصة.',
        ];
    }
}
