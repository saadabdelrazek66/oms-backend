<?php

namespace App\Modules\Subscriptions\Requests;

use App\Modules\Subscriptions\Enums\BillingCycle;
use App\Modules\Subscriptions\Enums\NotificationChannel;
use App\Modules\Subscriptions\Enums\SubscriptionCategory;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Rules\ValidBillingDatesConsistency;
use App\Modules\Subscriptions\Rules\ValidEmailList;
use App\Modules\Subscriptions\Rules\ValidReminderOffsets;
use App\Modules\Subscriptions\Rules\ValidSubscriptionRecipients;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class BaseSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Controlled by route permission middleware
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];

        foreach (['name', 'provider_name', 'domain_or_identifier', 'management_url', 'account_email', 'notes'] as $field) {
            if ($this->has($field)) {
                $val = $this->input($field);
                if (is_string($val)) {
                    $trimmed = trim($val);
                    $normalized[$field] = $trimmed === '' ? null : $trimmed;
                }
            }
        }

        if ($this->has('currency') && is_string($this->input('currency'))) {
            $normalized['currency'] = strtoupper(trim($this->input('currency')));
        }

        if ($this->has('notify_emails') && is_array($this->input('notify_emails'))) {
            $normalized['notify_emails'] = array_map(
                static fn($email) => is_string($email) ? strtolower(trim($email)) : $email,
                $this->input('notify_emails')
            );
        }

        if ($this->has('billing_cycle') && $this->input('billing_cycle') !== BillingCycle::CUSTOM_DAYS->value) {
            $normalized['custom_cycle_days'] = null;
        }

        if (!empty($normalized)) {
            $this->merge($normalized);
        }
    }

    /**
     * Build validation rules shared between Store and Update requests.
     *
     * @return array<string, mixed>
     */
    protected function sharedRules(bool $isUpdate = false): array
    {
        $req = $isUpdate ? 'sometimes' : 'required';
        $supportedCurrencies = config('subscriptions.validation.supported_currencies', ['EGP', 'USD', 'SAR', 'AED', 'EUR', 'GBP']);
        $maxAmount = config('subscriptions.validation.max_amount', 99999999.99);
        $maxCustomCycleDays = (int) config('subscriptions.validation.max_custom_cycle_days', 3650);

        return [
            'name' => [$req, 'string', 'min:2', 'max:191'],
            'category' => [$req, 'string', Rule::enum(SubscriptionCategory::class)],
            'provider_name' => [$req, 'string', 'min:2', 'max:191'],
            'domain_or_identifier' => ['nullable', 'string', 'max:191'],
            'management_url' => ['nullable', 'string', 'url:http,https', 'max:500'],
            'account_email' => ['nullable', 'string', 'email:rfc', 'max:191'],

            'amount' => [$req, 'numeric', 'gt:0', "max:{$maxAmount}", 'regex:/^\d+(\.\d{1,2})?$/'],
            'currency' => [$req, 'string', 'size:3', Rule::in($supportedCurrencies)],
            'billing_cycle' => [$req, 'string', Rule::enum(BillingCycle::class)],
            'custom_cycle_days' => [
                Rule::requiredIf(fn() => $this->effectiveInput('billing_cycle') === BillingCycle::CUSTOM_DAYS->value),
                'nullable',
                'integer',
                'min:1',
                "max:{$maxCustomCycleDays}",
            ],

            'start_date' => [$req, 'date', 'date_format:Y-m-d'],
            'next_expiry_date' => [
                $req,
                'date',
                'date_format:Y-m-d',
                new ValidBillingDatesConsistency(),
            ],

            'auto_renew' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'string', Rule::enum(SubscriptionStatus::class)],
            'grace_period_days' => ['sometimes', 'integer', 'min:0', 'max:90'],

            'channels' => [$req, 'array', 'min:1'],
            'channels.*' => ['required', 'string', 'distinct', Rule::enum(NotificationChannel::class)],

            'reminder_days_before' => [$req, 'array', 'min:1', new ValidReminderOffsets()],
            'reminder_days_before.*' => ['integer', 'min:0'],

            'notify_user_ids' => ['nullable', 'array', new ValidSubscriptionRecipients()],
            'notify_user_ids.*' => ['integer', 'distinct', 'exists:users,id'],

            'notify_emails' => ['nullable', 'array', new ValidEmailList(), new ValidSubscriptionRecipients()],
            'notify_emails.*' => ['string', 'max:191'],

            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * Resolve effective input value (allows subclasses on Update to fall back to current model state).
     */
    protected function effectiveInput(string $key): mixed
    {
        return $this->input($key);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $category = $this->effectiveInput('category');
            $identifier = $this->effectiveInput('domain_or_identifier');

            if ($category === SubscriptionCategory::DOMAIN->value && is_string($identifier) && $identifier !== '') {
                $cleanDomain = preg_replace('/^https?:\/\//i', '', trim($identifier));
                $cleanDomain = rtrim((string) $cleanDomain, '/');

                if (!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/i', $cleanDomain)) {
                    $validator->errors()->add(
                        'domain_or_identifier',
                        'صيغة النطاق (Domain) غير صحيحة، مثال: example.com'
                    );
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'name.required' => 'اسم الاشتراك مطلوب.',
            'name.min' => 'اسم الاشتراك يجب ألا يقل عن حرفين.',
            'category.required' => 'تصنيف الاشتراك مطلوب.',
            'category.Illuminate\Validation\Rules\Enum' => 'تصنيف الاشتراك المختار غير صالح.',
            'provider_name.required' => 'اسم المزود أو الشركة مطلوب.',
            'management_url.url' => 'رابط لوحة التحكم يجب أن يبدأ بـ http:// أو https://.',
            'account_email.email' => 'صيغة بريد الحساب لدى المزود غير صحيحة.',
            'amount.required' => 'قيمة الاشتراك مطلوبة.',
            'amount.gt' => 'قيمة الاشتراك يجب أن تكون أكبر من صفر.',
            'amount.regex' => 'قيمة الاشتراك يجب أن تكون رقماً صالحاً بحد أقصى خانتين عشريتين.',
            'currency.in' => 'العملة المختارة غير مدعومة.',
            'billing_cycle.required' => 'دورة الفوترة مطلوبة.',
            'custom_cycle_days.required' => 'عدد أيام الدورة المخصصة مطلوب عند اختيار دورة مخصصة.',
            'start_date.required' => 'تاريخ بداية الاشتراك مطلوب.',
            'start_date.date_format' => 'صيغة تاريخ البداية يجب أن تكون YYYY-MM-DD.',
            'next_expiry_date.required' => 'تاريخ الانتهاء القادم مطلوب.',
            'next_expiry_date.date_format' => 'صيغة تاريخ الانتهاء يجب أن تكون YYYY-MM-DD.',
            'channels.required' => 'يجب اختيار قناة تنبيه واحدة على الأقل.',
            'channels.min' => 'يجب اختيار قناة تنبيه واحدة على الأقل.',
            'channels.*.distinct' => 'لا يمكن تكرار نفس قناة التنبيه.',
            'reminder_days_before.required' => 'مواعيد التذكير قبل الانتهاء مطلوبة.',
            'notify_user_ids.*.exists' => 'أحد المستخدمين المحددين لاستلام التنبيهات غير موجود في النظام.',
            'notify_user_ids.*.distinct' => 'يوجد تكرار في قائمة المستخدمين المستلمين.',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'اسم الاشتراك',
            'category' => 'التصنيف',
            'provider_name' => 'المزود',
            'domain_or_identifier' => 'النطاق أو المعرف',
            'management_url' => 'رابط لوحة التحكم',
            'account_email' => 'بريد الحساب',
            'amount' => 'التكلفة',
            'currency' => 'العملة',
            'billing_cycle' => 'دورة الفوترة',
            'custom_cycle_days' => 'عدد أيام الدورة المخصصة',
            'start_date' => 'تاريخ البداية',
            'next_expiry_date' => 'تاريخ الانتهاء القادم',
            'grace_period_days' => 'فترة السماح',
            'channels' => 'قنوات التنبيه',
            'reminder_days_before' => 'أيام التذكير',
            'notify_user_ids' => 'المستخدمون المستلمون',
            'notify_emails' => 'الإيميلات الإضافية',
            'notes' => 'الملاحظات',
        ];
    }
}
