<?php

namespace App\Models;

use App\Traits\Archivable;
use App\Services\CatalogCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class PlanPost extends Model
{
    use HasFactory, LogsActivity, Archivable;

    protected $guarded = ['id', 'created_at', 'updated_at'];

    // تحويل البيانات (Casting)
    protected $casts = [
        'target_date' => 'date',
        'deadline' => 'datetime',
        'ad_platform' => 'array',
        'delivered_at' => 'datetime',
        'final_delivered_at' => 'datetime',
        'original_deadline' => 'datetime',
        'is_urgent' => 'boolean',
        'is_displaced' => 'boolean',
        'estimated_hours' => 'decimal:2',
        'execution_started_at' => 'datetime',
        'department_approved_at' => 'datetime',
        'manager_approved_at' => 'datetime',
        'published_links' => 'array',
        'rejection_history' => 'array',
        'manager_rejection_history' => 'array',
        'reviewer_ids' => 'array',
        'reviewers_statuses' => 'array',
        'locked_fields' => 'array',
        'finance_cost' => 'decimal:2',
        'finance_days' => 'integer',
    ];

    protected static function booted(): void
    {
        $invalidate = static function (): void {
            CatalogCache::bump(CatalogCache::DOMAIN_CONTENT_PLANS_OPTIONS);
            CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        };
        static::saved($invalidate);
        static::deleted($invalidate);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logUnguarded()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('PlanPost')
            ->setDescriptionForEvent(fn(string $eventName) => "قام المستخدم بـ {$eventName} منشور داخل الخطة");
    }

    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    // العلاقات
    public function plan()
    {
        return $this->belongsTo(ContentPlan::class, 'content_plan_id');
    }
    public function designer()
    {
        return $this->belongsTo(User::class, 'designer_id');
    }
    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
    public function contentPlan()
    {
        return $this->belongsTo(ContentPlan::class, 'content_plan_id');
    }
    public function messages()
    {
        return $this->hasMany(PostMessage::class, 'plan_post_id');
    }

    /**
     * Exclude archived posts and posts whose parent content plan is archived.
     */
    public function scopeOperationalActive(Builder $query): Builder
    {
        return $query->active()->where(function (Builder $q) {
            $q->whereNull($this->qualifyColumn('content_plan_id'))
              ->orWhereHas('contentPlan', fn (Builder $cq) => $cq->active());
        });
    }
}
