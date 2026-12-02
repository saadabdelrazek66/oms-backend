<?php

namespace App\Modules\Finance\Resources;

use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\RevenueNature;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class FinancialTransactionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $entityDisplayName = $this->beneficiary_name;
        if (!$entityDisplayName && $this->entity) {
            $entityDisplayName = $this->entity->name ?? null;
        }

        $paymentMethodEnum = $this->payment_method instanceof PaymentMethod
            ? $this->payment_method
            : PaymentMethod::tryFrom($this->payment_method);

        $revenueNatureEnum = $this->revenue_nature instanceof RevenueNature
            ? $this->revenue_nature
            : ($this->revenue_nature ? RevenueNature::tryFrom($this->revenue_nature) : null);

        $typeEnum = $this->type instanceof TransactionType
            ? $this->type
            : TransactionType::tryFrom($this->type);

        $statusEnum = $this->status instanceof TransactionStatus
            ? $this->status
            : TransactionStatus::tryFrom($this->status);

        $expenseCycleEnum = $this->expense_cycle instanceof ExpenseCycle
            ? $this->expense_cycle
            : ($this->expense_cycle ? ExpenseCycle::tryFrom($this->expense_cycle) : null);

        return [
            'id' => $this->id,
            'row_key' => $this->row_key ?? "trx-{$this->id}",
            'transaction_number' => $this->transaction_number,
            'account_id' => $this->account_id,
            'account' => $this->relationLoaded('account') && $this->account ? [
                'id' => $this->account->id,
                'name' => $this->account->name,
                'type' => $this->account->type?->value ?? $this->account->type,
                'type_label' => $this->account->type?->label() ?? null,
                'currency' => $this->account->currency,
            ] : null,
            'category_id' => $this->category_id,
            'category' => $this->relationLoaded('category') && $this->category ? [
                'id' => $this->category->id,
                'name' => $this->category->name,
                'slug' => $this->category->slug,
                'type' => $this->category->type?->value ?? $this->category->type,
                'icon' => $this->category->icon,
                'color' => $this->category->color,
            ] : null,
            'type' => $typeEnum?->value ?? $this->type,
            'type_label' => $typeEnum?->label() ?? ($this->type === 'income' ? 'إيراد' : 'مصروف'),
            'amount' => (string) $this->amount,
            'currency' => $this->currency,
            'amount_in_base_currency' => (string) $this->amount_in_base_currency,
            'payment_method' => $paymentMethodEnum?->value ?? $this->payment_method,
            'payment_method_label' => $paymentMethodEnum?->label() ?? $this->payment_method,
            'transaction_date' => $this->transaction_date ? $this->transaction_date->format('Y-m-d') : null,
            'status' => $statusEnum?->value ?? $this->status,
            'status_label' => $statusEnum?->label() ?? $this->status,
            'reference_number' => $this->reference_number,
            'notes' => $this->notes,
            'attachment_url' => $this->attachment_path ? Storage::disk('public')->url($this->attachment_path) : null,
            'attachment_name' => $this->attachment_path ? basename($this->attachment_path) : null,

            // Entity / Beneficiary / Client / User
            'entity_type' => $this->entity_type,
            'entity_id' => $this->entity_id,
            'beneficiary_name' => $this->beneficiary_name,
            'entity_display_name' => $entityDisplayName,
            'entity' => $this->relationLoaded('entity') && $this->entity ? [
                'id' => $this->entity->id,
                'name' => $this->entity->name ?? null,
                'email' => $this->entity->email ?? null,
                'phone' => $this->entity->phone ?? null,
            ] : null,

            // Business Contexts
            'revenue_nature' => $revenueNatureEnum?->value ?? $this->revenue_nature,
            'revenue_nature_label' => $revenueNatureEnum?->label() ?? null,
            'salary_month' => $this->salary_month,
            'expense_cycle' => $expenseCycleEnum?->value ?? $this->expense_cycle,
            'expense_cycle_label' => $expenseCycleEnum?->labelAr() ?? null,
            'allocation_months' => (int) ($this->allocation_months ?? 1),
            'allocation_start_month' => $this->allocation_start_month,
            'is_distributed_expense' => ($typeEnum === TransactionType::EXPENSE && (int) ($this->allocation_months ?? 1) > 1),
            'is_amortized_installment' => (bool) ($this->is_amortized_installment ?? false),
            'allocation_id' => $this->allocation_id ?? null,
            'installment_number' => $this->installment_number !== null ? (int) $this->installment_number : null,
            'total_installments' => $this->total_installments !== null ? (int) $this->total_installments : null,
            'allocation_month' => $this->allocation_month ?? null,
            'original_amount' => $this->original_amount !== null ? (string) $this->original_amount : null,
            'original_transaction_date' => $this->original_transaction_date ?? null,
            'expense_allocations' => $this->whenLoaded('expenseAllocations', function () {
                return $this->expenseAllocations->map(fn ($alloc) => [
                    'id' => $alloc->id,
                    'allocation_month' => $alloc->allocation_month,
                    'installment_date' => $alloc->installment_date?->format('Y-m-d'),
                    'installment_number' => (int) $alloc->installment_number,
                    'total_installments' => (int) $alloc->total_installments,
                    'allocated_amount' => (string) $alloc->allocated_amount,
                    'amount_in_base_currency' => (string) $alloc->amount_in_base_currency,
                    'status' => $alloc->status instanceof TransactionStatus ? $alloc->status->value : $alloc->status,
                ])->values();
            }),

            // Void Audit trail
            'voided_at' => $this->voided_at ? $this->voided_at->format('Y-m-d H:i:s') : null,
            'void_reason' => $this->void_reason,
            'voided_by' => $this->relationLoaded('voidedBy') && $this->voidedBy ? [
                'id' => $this->voidedBy->id,
                'name' => $this->voidedBy->name,
            ] : null,

            // Creator Audit trail
            'created_by' => $this->relationLoaded('creator') && $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ] : null,
            'created_at' => $this->created_at ? $this->created_at->format('Y-m-d H:i:s') : null,
            'updated_at' => $this->updated_at ? $this->updated_at->format('Y-m-d H:i:s') : null,
        ];
    }
}
