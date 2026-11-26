<?php

namespace App\Modules\Subscriptions\Requests;

use App\Modules\Subscriptions\Enums\SubscriptionStatus;

class StoreSubscriptionRequest extends BaseSubscriptionRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $defaults = [];
        if (!$this->has('status')) {
            $defaults['status'] = SubscriptionStatus::ACTIVE->value;
        }
        if (!$this->has('grace_period_days')) {
            $defaults['grace_period_days'] = (int) config('subscriptions.defaults.grace_period_days', 7);
        }
        if (!$this->has('channels')) {
            $defaults['channels'] = config('subscriptions.defaults.channels', ['email', 'system', 'browser']);
        }
        if (!$this->has('reminder_days_before')) {
            $defaults['reminder_days_before'] = config('subscriptions.defaults.reminder_days_before', [30, 14, 7, 3, 1, 0]);
        }

        if (!empty($defaults)) {
            $this->merge($defaults);
        }
    }

    public function rules(): array
    {
        return $this->sharedRules(false);
    }
}
