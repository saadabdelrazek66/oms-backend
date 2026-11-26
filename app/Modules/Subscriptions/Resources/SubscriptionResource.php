<?php

namespace App\Modules\Subscriptions\Resources;

use App\Modules\Subscriptions\Contracts\ExpiryCalculatorInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubscriptionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $calculator = app(ExpiryCalculatorInterface::class);
        $monthlyEquivalent = $this->billing_cycle
            ? $calculator->calculateMonthlyEquivalent((float) $this->amount, $this->billing_cycle, $this->custom_cycle_days)
            : 0.0;

        $urgency = $this->computed_urgency;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->category?->value ?? $this->category,
            'category_label' => $this->category?->label(),
            'category_icon' => $this->category?->icon(),
            'provider_name' => $this->provider_name,
            'domain_or_identifier' => $this->domain_or_identifier,
            'management_url' => $this->management_url,
            'account_email' => $this->account_email,

            'amount' => (float) $this->amount,
            'currency' => $this->currency,
            'billing_cycle' => $this->billing_cycle?->value ?? $this->billing_cycle,
            'billing_cycle_label' => $this->billing_cycle?->label(),
            'custom_cycle_days' => $this->custom_cycle_days,
            'monthly_equivalent' => $monthlyEquivalent,

            'start_date' => $this->start_date?->toDateString(),
            'next_expiry_date' => $this->next_expiry_date?->toDateString(),
            'last_renewed_at' => $this->last_renewed_at?->toIso8601String(),
            'days_remaining' => $this->days_remaining,
            'is_overdue' => $this->is_overdue,
            'is_in_grace_period' => $this->is_in_grace_period,

            'auto_renew' => (bool) $this->auto_renew,
            'status' => $this->status?->value ?? $this->status,
            'status_label' => $this->status?->label(),
            'status_color' => $this->status?->color(),
            'urgency' => $urgency->value,
            'urgency_label' => $urgency->label(),
            'urgency_color' => $urgency->color(),
            'grace_period_days' => (int) $this->grace_period_days,

            'channels' => $this->channels ?? [],
            'reminder_days_before' => $this->effective_reminder_days,
            'notify_user_ids' => $this->notify_user_ids ?? [],
            'notify_emails' => $this->notify_emails ?? [],
            'notes' => $this->notes,

            'renewals_count' => $this->whenCounted('renewals'),
            'reminder_logs_count' => $this->whenCounted('reminderLogs'),

            'creator' => $this->whenLoaded('creator', fn() => [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
                'email' => $this->creator->email,
            ]),
            'updater' => $this->whenLoaded('updater', fn() => [
                'id' => $this->updater->id,
                'name' => $this->updater->name,
                'email' => $this->updater->email,
            ]),
            'renewals' => SubscriptionRenewalResource::collection($this->whenLoaded('renewals')),
            'reminder_logs' => SubscriptionReminderLogResource::collection($this->whenLoaded('reminderLogs')),

            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
