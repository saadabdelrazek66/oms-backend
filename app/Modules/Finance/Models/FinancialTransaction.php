<?php

namespace App\Modules\Finance\Models;

use App\Models\User;
use App\Models\Project;
use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\RevenueNature;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class FinancialTransaction extends Model
{
    use SoftDeletes, LogsActivity;

    protected $table = 'financial_transactions';

    protected $fillable = [
        'transaction_number',
        'type',
        'category_id',
        'account_id',
        'amount',
        'currency',
        'exchange_rate',
        'amount_in_base_currency',
        'payment_method',
        'reference_number',
        'status',
        'entity_type',
        'entity_id',
        'beneficiary_name',
        'revenue_nature',
        'project_id',
        'salary_month',
        'expense_cycle',
        'allocation_months',
        'allocation_start_month',
        'transaction_date',
        'created_by',
        'voided_by',
        'voided_at',
        'void_reason',
        'description',
        'attachment_path',
        'metadata',
    ];

    protected $casts = [
        'type' => TransactionType::class,
        'payment_method' => PaymentMethod::class,
        'status' => TransactionStatus::class,
        'revenue_nature' => RevenueNature::class,
        'expense_cycle' => ExpenseCycle::class,
        'allocation_months' => 'integer',
        'amount' => 'decimal:2',
        'exchange_rate' => 'decimal:4',
        'amount_in_base_currency' => 'decimal:2',
        'transaction_date' => 'date:Y-m-d',
        'voided_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('FinanceTransaction')
            ->setDescriptionForEvent(fn(string $eventName) => "تم {$eventName} المعاملة المالية رقم {$this->transaction_number}");
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinancialCategory::class, 'category_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class, 'project_id');
    }

    /**
     * Polymorphic entity relation (User, Client, or null for external)
     */
    public function entity(): MorphTo
    {
        return $this->morphTo();
    }

    public function expenseAllocations(): HasMany
    {
        return $this->hasMany(FinancialExpenseAllocation::class, 'transaction_id')->orderBy('installment_number');
    }
}
