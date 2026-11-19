<?php

namespace App\Modules\Finance\Models;

use App\Models\Client;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class FinancialCommission extends Model
{
    use LogsActivity, SoftDeletes;

    protected $table = 'financial_commissions';

    protected $fillable = [
        'user_id',
        'client_id',
        'source_transaction_id',
        'revenue_amount',
        'commission_type',
        'commission_rate',
        'commission_amount',
        'status',
        'paid_transaction_id',
        'paid_at',
        'notes',
    ];

    protected $casts = [
        'revenue_amount' => 'decimal:2',
        'commission_rate' => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('FinanceCommission')
            ->setDescriptionForEvent(fn(string $eventName) => "تم {$eventName} استحقاق العمولة للموظف {$this->user?->name}");
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function sourceTransaction(): BelongsTo
    {
        return $this->belongsTo(FinancialTransaction::class, 'source_transaction_id');
    }

    public function paidTransaction(): BelongsTo
    {
        return $this->belongsTo(FinancialTransaction::class, 'paid_transaction_id');
    }
}

