<?php

namespace App\Modules\Pricing\Resources;

use App\Modules\Pricing\Enums\ServiceBillingType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PricingServiceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $billingEnum = $this->billing_type instanceof ServiceBillingType
            ? $this->billing_type
            : ServiceBillingType::tryFrom((string) $this->billing_type);

        $deliverables = is_array($this->deliverables) ? array_values($this->deliverables) : [];

        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'category' => $this->relationLoaded('category') && $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'color' => $this->category->color,
            ] : null,
            'code' => $this->code,
            'name' => $this->name,
            'summary' => $this->summary,
            'deliverables' => $deliverables,
            'deliverables_count' => count($deliverables),
            'billing_type' => $billingEnum?->value ?? (string) $this->billing_type,
            'billing_type_label' => $billingEnum?->labelAr() ?? (string) $this->billing_type,
            'billing_unit_label' => $billingEnum?->unitLabelAr() ?? '',
            'unit_price' => (float) $this->unit_price,
            'unit_price_decimal' => number_format((float) $this->unit_price, 2, '.', ''),
            'unit_price_formatted' => number_format((float) $this->unit_price, 2),
            'currency' => $this->currency ?: 'EGP',
            'is_active' => (bool) $this->is_active,
            'sort_order' => (int) $this->sort_order,
            'creator' => $this->relationLoaded('creator') && $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ] : null,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
        ];
    }
}
