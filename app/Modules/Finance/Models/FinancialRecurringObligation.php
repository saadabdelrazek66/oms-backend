<?php

namespace App\Modules\Finance\Models;

use App\Modules\Finance\Enums\RecurringFrequency;
use App\Modules\Finance\Enums\TransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class FinancialRecurringObligation extends Model
{
    use SoftDeletes, LogsActivity;

    protected $table = 'financial_recurring_obligations';

    protected $fillable = [
        'name',
        'type',
        'category_id',
        'account_id',
        'amount',
        'currency',
        'frequency',
        'entity_type',
        'entity_id',
        'beneficiary_name',
        'start_date',
        'end_date',
        'next_due_date',
        'last_recorded_date',
        'auto_record',
        'is_active',
        'notes',
    ];

    protected $casts = [
        'type' => TransactionType::class,
        'frequency' => RecurringFrequency::class,
        'amount' => 'decimal:2',
        'start_date' => 'date',
        'end_date' => 'date',
        'next_due_date' => 'date',
        'last_recorded_date' => 'date',
        'auto_record' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('FinanceRecurring')
            ->setDescriptionForEvent(fn(string $eventName) => "تم {$eventName} الالتزام الدوري {$this->name}");
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(FinancialCategory::class, 'category_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(FinancialAccount::class, 'account_id');
    }

    public function entity(): MorphTo
    {
        return $this->morphTo();
    }
}
