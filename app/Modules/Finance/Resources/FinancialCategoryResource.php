<?php

namespace App\Modules\Finance\Resources;

use App\Modules\Finance\Enums\TransactionType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FinancialCategoryResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $typeEnum = $this->type instanceof TransactionType
            ? $this->type
            : TransactionType::tryFrom($this->type);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'type' => $typeEnum?->value ?? $this->type,
            'type_label' => $typeEnum?->label() ?? ($this->type === 'income' ? 'إيراد' : 'مصروف'),
            'cost_type' => $this->cost_type ?? 'variable',
            'cost_type_label' => ($this->cost_type === 'fixed') ? 'مصروف ثابت' : 'مصروف متغير',
            'fixed_amount' => $this->fixed_amount !== null ? (float) $this->fixed_amount : null,
            'fixed_amount_formatted' => $this->fixed_amount !== null ? number_format((float) $this->fixed_amount, 2) : null,
            'icon' => $this->icon,
            'color' => $this->color,
            'description' => $this->description,
            'parent_id' => $this->parent_id,
            'is_active' => (bool) $this->is_active,
            'is_system' => (bool) $this->is_system,
            'children' => FinancialCategoryResource::collection($this->whenLoaded('children')),
            'transactions_count' => $this->whenCounted('transactions'),
            'created_at' => $this->created_at ? $this->created_at->format('Y-m-d H:i:s') : null,
        ];
    }
}
