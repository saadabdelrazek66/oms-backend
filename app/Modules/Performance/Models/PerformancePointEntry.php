<?php

namespace App\Modules\Performance\Models;

use App\Models\User;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Enums\PointSourceType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class PerformancePointEntry extends Model
{
    use LogsActivity;

    protected $table = 'performance_point_entries';

    protected $fillable = [
        'user_id',
        'rule_id',
        'rule_code',
        'idempotency_key',
        'source_type',
        'source_id',
        'stage',
        'points',
        'status',
        'work_date',
        'planned_deadline',
        'effective_deadline',
        'completed_at',
        'delay_minutes',
        'is_displaced_snapshot',
        'shift_notes',
        'reason_ar',
        'meta',
        'created_by',
        'waived_by',
        'waived_reason',
        'waived_at',
    ];

    protected $casts = [
        'source_type' => PointSourceType::class,
        'status' => PointEntryStatus::class,
        'points' => 'integer',
        'work_date' => 'date',
        'planned_deadline' => 'datetime',
        'effective_deadline' => 'datetime',
        'completed_at' => 'datetime',
        'delay_minutes' => 'integer',
        'is_displaced_snapshot' => 'boolean',
        'meta' => 'array',
        'waived_at' => 'datetime',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['points', 'status', 'waived_reason', 'waived_by', 'waived_at', 'reason_ar'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('PerformancePointEntry')
            ->setDescriptionForEvent(fn (string $eventName) => "تم {$eventName} قيد نقاط أداء");
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(PerformancePointRule::class, 'rule_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function waivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waived_by');
    }

    public function scopeApplied(Builder $query): Builder
    {
        return $query->where('status', PointEntryStatus::APPLIED->value);
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function scopeForPeriod(Builder $query, string $startDate, string $endDate): Builder
    {
        return $query->whereBetween('work_date', [$startDate, $endDate]);
    }
}
