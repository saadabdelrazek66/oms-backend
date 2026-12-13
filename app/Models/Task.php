<?php

namespace App\Models;

use App\Services\ActivityLogHelper;
use App\Services\CatalogCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class Task extends Model
{
    use LogsActivity;

    protected $fillable = [
        'project_id',
        'created_by',
        'assigned_to',
        'title',
        'description',
        'status',
        'priority',
        'due_date',
        'completed_at',
        'is_urgent',
        'is_displaced',
        'original_due_date',
        'displaced_reason',
        'estimated_hours',
        'task_cost',
        'settlement_status',
        'settled_at',
        'financial_transaction_id',
    ];

    protected $casts = [
        'due_date' => 'datetime',
        'completed_at' => 'datetime',
        'original_due_date' => 'datetime',
        'is_urgent' => 'boolean',
        'is_displaced' => 'boolean',
        'estimated_hours' => 'decimal:2',
        'task_cost' => 'decimal:2',
        'settled_at' => 'datetime',
    ];

    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('Task')
            ->setDescriptionForEvent(fn (string $eventName) => 'تم ' . ActivityLogHelper::eventActionArabic($eventName) . ' المهمة');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        ActivityLogHelper::tapStandardEntity(
            $activity,
            $eventName,
            'المهمة',
            $this->id,
            $this->title,
            ['project_id' => $this->project_id],
            self::class
        );
    }

    protected static function booted(): void
    {
        $invalidate = static fn () => CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignee()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function comments()
    {
        return $this->hasMany(TaskComment::class);
    }

    public function settlementTransaction()
    {
        return $this->belongsTo(\App\Modules\Finance\Models\FinancialTransaction::class, 'financial_transaction_id');
    }

    /**
     * Exclude tasks whose parent project is archived.
     */
    public function scopeWhereProjectActive(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereNull($this->qualifyColumn('project_id'))
              ->orWhereHas('project', fn (Builder $pq) => $pq->active());
        });
    }
}
