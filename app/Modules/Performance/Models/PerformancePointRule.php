<?php

namespace App\Modules\Performance\Models;

use App\Models\User;
use App\Modules\Performance\Enums\PointRuleCategory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class PerformancePointRule extends Model
{
    use LogsActivity;

    protected $table = 'performance_point_rules';

    protected $fillable = [
        'code',
        'name_ar',
        'description_ar',
        'category',
        'points',
        'grace_minutes',
        'min_delay_minutes',
        'max_delay_minutes',
        'is_active',
        'sort_order',
        'updated_by',
    ];

    protected $casts = [
        'category' => PointRuleCategory::class,
        'points' => 'integer',
        'grace_minutes' => 'integer',
        'min_delay_minutes' => 'integer',
        'max_delay_minutes' => 'integer',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('PerformancePointRule')
            ->setDescriptionForEvent(fn (string $eventName) => "تم {$eventName} قاعدة نقاط التقييم");
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
