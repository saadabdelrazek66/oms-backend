<?php

namespace App\Modules\Subscriptions\Rules;

use App\Modules\Subscriptions\Enums\BillingCycle;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidReminderOffsets implements ValidationRule, DataAwareRule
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
        if (!is_array($value) || count($value) === 0) {
            $fail('يجب تحديد يوم تذكير واحد على الأقل قبل موعد الانتهاء.');
            return;
        }

        $maxOffsets = (int) config('subscriptions.validation.max_reminder_offsets', 12);
        if (count($value) > $maxOffsets) {
            $fail("الحد الأقصى لعدد تنبيهات التذكير المسموح بها هو {$maxOffsets} تنبيهات.");
            return;
        }

        $maxDaysAllowed = (int) config('subscriptions.validation.max_reminder_days_before', 365);
        $cycleMaxDays = $this->resolveBillingCycleMaxDays();

        $seen = [];
        foreach ($value as $item) {
            if (is_bool($item) || is_float($item) || filter_var($item, FILTER_VALIDATE_INT) === false) {
                $fail('جميع أيام التذكير يجب أن تكون أرقاماً صحيحة بدون كسور.');
                return;
            }

            $days = (int) $item;

            if ($days < 0 || $days > $maxDaysAllowed) {
                $fail("كل موعد تذكير يجب أن يكون بين 0 و {$maxDaysAllowed} يوماً.");
                return;
            }

            if ($cycleMaxDays !== null && $days > $cycleMaxDays) {
                $fail("أيام التذكير ({$days}) لا يمكن أن تتجاوز مدة دورة الفوترة المحددة ({$cycleMaxDays} يوماً).");
                return;
            }

            if (in_array($days, $seen, true)) {
                $fail("يوجد تكرار في يوم التذكير ({$days})، يرجى إزالة القيم المكررة.");
                return;
            }

            $seen[] = $days;
        }
    }

    protected function resolveBillingCycleMaxDays(): ?int
    {
        $cycleValue = $this->data['billing_cycle'] ?? null;
        if (!$cycleValue) {
            return null;
        }

        $cycle = BillingCycle::tryFrom((string) $cycleValue);
        if (!$cycle) {
            return null;
        }

        return match ($cycle) {
            BillingCycle::MONTHLY => 31,
            BillingCycle::QUARTERLY => 92,
            BillingCycle::SEMI_ANNUAL => 184,
            BillingCycle::ANNUAL => 366,
            BillingCycle::BIENNIAL => 731,
            BillingCycle::CUSTOM_DAYS => isset($this->data['custom_cycle_days']) && is_numeric($this->data['custom_cycle_days'])
                ? (int) $this->data['custom_cycle_days']
                : null,
        };
    }
}
