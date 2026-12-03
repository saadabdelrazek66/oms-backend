<?php

namespace App\Modules\Pricing\Resources;

use App\Modules\Pricing\Enums\ServiceBillingType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QuotationItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $billingEnum = $this->billing_type instanceof ServiceBillingType
            ? $this->billing_type
            : ServiceBillingType::tryFrom((string) $this->billing_type);

        $deliverables = is_array($this->deliverables) ? array_values($this->deliverables) : [];

        return [
            'id' => $this->id,
            'quotation_id' => $this->quotation_id,
            'pricing_service_id' => $this->pricing_service_id,
            'service_name' => $this->service_name,
            'service_code' => $this->service_code,
            'billing_type' => $billingEnum?->value ?? (string) $this->billing_type,
            'billing_type_label' => $billingEnum?->labelAr() ?? (string) $this->billing_type,
            'billing_unit_label' => $billingEnum?->unitLabelAr() ?? '',
            'description' => $this->description,
            'deliverables' => $deliverables,
            'quantity' => (float) $this->quantity,
            'quantity_decimal' => number_format((float) $this->quantity, 2, '.', ''),
            'unit_price' => (float) $this->unit_price,
            'unit_price_decimal' => number_format((float) $this->unit_price, 2, '.', ''),
            'line_total' => (float) $this->line_total,
            'line_total_decimal' => number_format((float) $this->line_total, 2, '.', ''),
            'sort_order' => (int) $this->sort_order,
        ];
    }
}
