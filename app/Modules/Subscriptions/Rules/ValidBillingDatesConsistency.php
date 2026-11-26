<?php

namespace App\Modules\Subscriptions\Rules;

use App\Modules\Subscriptions\Enums\BillingCycle;
use Carbon\Carbon;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidBillingDatesConsistency implements ValidationRule, DataAwareRule
{
    /**
     * @var array<string, mixed>
     */
    protected array $data = [];

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $startRaw = $this->data['start_date'] ?? null;
        if (empty($startRaw) || empty($value)) {
            return;
        }

        try {
            $start = Carbon::parse((string) $startRaw)->startOfDay();
            $expiry = Carbon::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            return;
        }

        if ($expiry->lte($start)) {
            $fail('تاريخ الانتهاء القادم يجب أن يكون بعد تاريخ بداية الاشتراك.');
            return;
        }

        $cycleValue = $this->data['billing_cycle'] ?? null;
        if ($cycleValue === BillingCycle::CUSTOM_DAYS->value) {
            $customDays = $this->data['custom_cycle_days'] ?? null;
            $maxCustomDays = (int) config('subscriptions.validation.max_custom_cycle_days', 3650);

            if (!is_numeric($customDays) || (int) $customDays < 1 || (int) $customDays > $maxCustomDays) {
                $fail("يجب تحديد عدد أيام دورة الفوترة المخصصة بين 1 و {$maxCustomDays} يوماً.");
            }
        }
    }
}
