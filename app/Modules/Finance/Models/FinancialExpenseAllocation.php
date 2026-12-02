<?php

namespace App\Modules\Finance\Models;

use App\Modules\Finance\Enums\TransactionStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialExpenseAllocation extends Model
{
    protected $table = 'financial_expense_allocations';

    protected $fillable = [
        'transaction_id',
        'category_id',
        'account_id',
        'allocation_month',
        'installment_date',
        'installment_number',
        'total_installments',
        'currency',
        'allocated_amount',
        'amount_in_base_currency',
        'status',
    ];

    protected $casts = [
        'installment_date' => 'date:Y-m-d',
        'installment_number' => 'integer',
        'total_installments' => 'integer',
        'allocated_amount' => 'decimal:2',
        'amount_in_base_currency' => 'decimal:2',
        'status' => TransactionStatus::class,
    ];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(FinancialTransaction::class, 'transaction_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinancialCategory::class, 'category_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', TransactionStatus::COMPLETED->value);
    }
}
