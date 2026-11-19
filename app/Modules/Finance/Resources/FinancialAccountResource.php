<?php

namespace App\Modules\Finance\Resources;

use App\Modules\Finance\Enums\AccountType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FinancialAccountResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $typeEnum = $this->type instanceof AccountType
            ? $this->type
            : AccountType::tryFrom($this->type);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $typeEnum?->value ?? $this->type,
            'type_label' => $typeEnum?->label() ?? $this->type,
            'bank_name' => $this->bank_name,
            'account_number' => $this->account_number,
            'balance' => (string) ($this->current_balance ?? '0.00'),
            'current_balance' => (string) ($this->current_balance ?? '0.00'),
            'opening_balance' => (string) ($this->opening_balance ?? '0.00'),
            'currency' => $this->currency,
            'is_active' => (bool) $this->is_active,
            'description' => $this->description,
            'last_reconciled_at' => $this->last_reconciled_at ? $this->last_reconciled_at->format('Y-m-d H:i:s') : null,
            'created_at' => $this->created_at ? $this->created_at->format('Y-m-d H:i:s') : null,
            'updated_at' => $this->updated_at ? $this->updated_at->format('Y-m-d H:i:s') : null,
        ];
    }
}
