<?php

namespace App\Modules\Subscriptions\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubscriptionRenewalResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'subscription_id' => $this->subscription_id,
            'previous_expiry_date' => $this->previous_expiry_date?->toDateString(),
            'new_expiry_date' => $this->new_expiry_date?->toDateString(),
            'amount_paid' => (float) $this->amount_paid,
            'currency' => $this->currency,
            'billing_cycle' => $this->billing_cycle?->value ?? $this->billing_cycle,
            'billing_cycle_label' => $this->billing_cycle?->label(),
            'invoice_reference' => $this->invoice_reference,
            'renewed_by' => $this->renewed_by,
            'renewed_by_user' => $this->whenLoaded('renewedByUser', fn() => [
                'id' => $this->renewedByUser->id,
                'name' => $this->renewedByUser->name,
            ]),
            'renewed_at' => $this->renewed_at?->toIso8601String(),
            'notes' => $this->notes,
        ];
    }
}
