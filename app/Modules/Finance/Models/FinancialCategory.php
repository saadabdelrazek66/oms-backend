<?php

namespace App\Modules\Finance\Models;

use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\TransactionType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class FinancialCategory extends Model
{
    use SoftDeletes, LogsActivity;

    protected $table = 'financial_categories';

    protected $fillable = [
        'name',
        'type',
        'cost_type',
        'fixed_amount',
        'default_expense_cycle',
        'default_allocation_months',
        'slug',
        'is_system',
        'parent_id',
        'color',
        'icon',
        'description',
        'is_active',
    ];

    protected $casts = [
        'type' => TransactionType::class,
        'cost_type' => 'string',
        'fixed_amount' => 'decimal:2',
        'default_expense_cycle' => ExpenseCycle::class,
        'default_allocation_months' => 'integer',
        'is_system' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('FinanceCategory')
            ->setDescriptionForEvent(fn(string $eventName) => "تم {$eventName} التصنيف المالي {$this->name}");
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(FinancialTransaction::class, 'category_id');
    }
}
