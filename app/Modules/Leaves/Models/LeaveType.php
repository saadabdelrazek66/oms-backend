<?php

namespace App\Modules\Leaves\Models;

use App\Modules\Leaves\Enums\LeaveDeductionSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class LeaveType extends Model
{
    use LogsActivity, SoftDeletes;

    protected $table = 'leave_types';

    protected $fillable = [
        'code',
        'name',
        'description',
        'color',
        'deduction_source',
        'default_annual_days',
        'min_notice_days',
        'allow_backdated_days',
        'max_consecutive_days',
        'requires_attachment',
        'attachment_after_days',
        'counts_weekends',
        'counts_holidays',
        'allow_half_day',
        'is_paid',
        'eligible_work_types',
        'is_system',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'deduction_source' => LeaveDeductionSource::class,
            'default_annual_days' => 'decimal:2',
            'min_notice_days' => 'integer',
            'allow_backdated_days' => 'integer',
            'max_consecutive_days' => 'integer',
            'requires_attachment' => 'boolean',
            'attachment_after_days' => 'integer',
            'counts_weekends' => 'boolean',
            'counts_holidays' => 'boolean',
            'allow_half_day' => 'boolean',
            'is_paid' => 'boolean',
            'eligible_work_types' => 'array',
            'is_system' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('LeaveType')
            ->setDescriptionForEvent(fn (string $eventName) => "تم {$eventName} نوع إجازة ({$this->name})");
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function balances(): HasMany
    {
        return $this->hasMany(LeaveBalance::class, 'leave_type_id');
    }

    public function requests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class, 'leave_type_id');
    }
}
