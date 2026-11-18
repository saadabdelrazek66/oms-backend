<?php

namespace App\Modules\Finance\Models;

use App\Modules\Finance\Enums\AccountType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class FinancialAccount extends Model
{
    use SoftDeletes, LogsActivity;

    protected $table = 'financial_accounts';

    protected $fillable = [
        'name',
        'type',
        'account_number',
        'bank_name',
        'currency',
        'opening_balance',
        'current_balance',
        'is_active',
        'description',
    ];

    protected $casts = [
        'type' => AccountType::class,
        'opening_balance' => 'decimal:2',
        'current_balance' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function getBalanceAttribute(): string
    {
        return (string) ($this->attributes['current_balance'] ?? '0.00');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('FinanceAccount')
            ->setDescriptionForEvent(fn(string $eventName) => "تم {$eventName} الحساب المالي {$this->name}");
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(FinancialTransaction::class, 'account_id');
    }
}
