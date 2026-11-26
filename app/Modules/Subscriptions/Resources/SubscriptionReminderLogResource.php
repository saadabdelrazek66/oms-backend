<?php

namespace App\Modules\Subscriptions\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubscriptionReminderLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'subscription_id' => $this->subscription_id,
            'target_expiry_date' => $this->target_expiry_date?->toDateString(),
            'days_before' => $this->days_before,
            'channel' => $this->channel?->value ?? $this->channel,
            'channel_label' => $this->channel?->label(),
            'channel_icon' => $this->channel?->icon(),
            'recipient' => $this->recipient,
            'urgency_level' => $this->urgency_level?->value ?? $this->urgency_level,
            'urgency_label' => $this->urgency_level?->label(),
            'status' => $this->status,
            'is_test' => (bool) $this->is_test,
            'error_message' => $this->error_message,
            'payload_snapshot' => $this->payload_snapshot,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
