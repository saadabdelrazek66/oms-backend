<?php

namespace App\Modules\Subscriptions\Requests;

use App\Modules\Subscriptions\Models\Subscription;

class UpdateSubscriptionRequest extends BaseSubscriptionRequest
{
    protected ?Subscription $targetSubscription = null;

    protected function targetSubscription(): ?Subscription
    {
        if ($this->targetSubscription !== null) {
            return $this->targetSubscription;
        }

        $routeParam = $this->route('subscription');
        if ($routeParam instanceof Subscription) {
            return $this->targetSubscription = $routeParam;
        }

        if (is_numeric($routeParam)) {
            return $this->targetSubscription = Subscription::find((int) $routeParam);
        }

        return null;
    }

    /**
     * Ensure cross-field rules still receive existing subscription values during partial PATCH updates.
     */
    public function validationData(): array
    {
        $data = parent::validationData();
        $existing = $this->targetSubscription();

        if ($existing) {
            $fallbacks = [
                'category' => $existing->category?->value,
                'domain_or_identifier' => $existing->domain_or_identifier,
                'billing_cycle' => $existing->billing_cycle?->value,
                'custom_cycle_days' => $existing->custom_cycle_days,
                'start_date' => $existing->start_date?->toDateString(),
                'next_expiry_date' => $existing->next_expiry_date?->toDateString(),
                'status' => $existing->status?->value,
                'channels' => $existing->channels,
                'notify_user_ids' => $existing->notify_user_ids,
                'notify_emails' => $existing->notify_emails,
            ];

            foreach ($fallbacks as $key => $fallbackValue) {
                if (!array_key_exists($key, $data)) {
                    $data[$key] = $fallbackValue;
                }
            }
        }

        return $data;
    }

    protected function effectiveInput(string $key): mixed
    {
        if ($this->has($key)) {
            return $this->input($key);
        }

        $existing = $this->targetSubscription();
        if (!$existing) {
            return null;
        }

        return match ($key) {
            'category' => $existing->category?->value,
            'billing_cycle' => $existing->billing_cycle?->value,
            default => $existing->{$key} ?? null,
        };
    }

    public function rules(): array
    {
        return $this->sharedRules(true);
    }
}
