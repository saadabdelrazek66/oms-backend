<?php

namespace App\Models;

use App\Traits\Archivable;
use App\Services\ActivityLogHelper;
use App\Services\CatalogCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Spatie\Activitylog\Contracts\Activity;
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
            ->setDescriptionForEvent(function (string $eventName) {
                $action = ActivityLogHelper::eventActionArabic($eventName);
                $postId = $this->id ? "#{$this->id}" : '';

                return trim("تم {$action} المنشور {$postId}");
            });
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $plan = $this->relationLoaded('contentPlan')
            ? $this->getRelation('contentPlan')
            : ($this->content_plan_id
                ? ContentPlan::withTrashed()
                    ->with('client:id,name')
                    ->find($this->content_plan_id, ['id', 'name', 'plan_type', 'client_id'])
                : null);

        if ($plan) {
            $plan->loadMissing('client:id,name');
        }

        $planName = $plan?->name;
        $planId = $plan?->id ?? $this->content_plan_id;
        $postId = $this->id;
        $targetDate = $this->target_date instanceof \DateTimeInterface
            ? $this->target_date->format('Y-m-d')
            : ($this->target_date ? substr((string) $this->target_date, 0, 10) : null);

        $action = ActivityLogHelper::eventActionArabic($eventName);
        $postPart = $postId ? "#{$postId}" : '';
        $typePart = $this->post_type ? " ({$this->post_type})" : '';
        $planPart = $planName
            ? " في خطة «{$planName}» (#{$planId})"
            : ($planId ? " في الخطة (#{$planId})" : '');

        $activity->description = trim("تم {$action} المنشور {$postPart}{$typePart}{$planPart}");

        ActivityLogHelper::mergeActivityProperties($activity, [
            'entity_type' => 'plan_post',
            'post_id' => $postId,
            'post_type' => $this->post_type,
            'target_date' => $targetDate,
            'objective_excerpt' => $this->objective
                ? Str::limit(strip_tags((string) $this->objective), 80)
                : null,
            'plan_id' => $planId,
            'plan_name' => $planName,
            'plan_type' => $plan?->plan_type,
            'client_id' => $plan?->client_id,
            'client_name' => $plan?->client?->name,
        ], [
            'subject_model' => self::class,
            'subject_id' => $postId,
        ]);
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
