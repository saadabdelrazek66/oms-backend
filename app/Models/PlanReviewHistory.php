<?php

namespace App\Models;

use App\Services\ActivityLogHelper;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class PlanReviewHistory extends Model
{
    use LogsActivity;
    protected $fillable = [
        'content_plan_id',
        'reviewer_id',
        'action',
        'notes',
    ];

    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()
            ->useLogName('PlanReviewHistory')
            ->setDescriptionForEvent(fn (string $eventName) => 'تم ' . ActivityLogHelper::eventActionArabic($eventName) . ' سجل مراجعة الخطة');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $plan = $this->content_plan_id
            ? ContentPlan::withTrashed()->with('client:id,name')->find($this->content_plan_id, ['id', 'name', 'client_id'])
            : null;

        ActivityLogHelper::tapStandardEntity(
            $activity,
            $eventName,
            'مراجعة خطة المحتوى',
            $this->id,
            $plan?->name,
            array_filter([
                'plan_id' => $plan?->id ?? $this->content_plan_id,
                'plan_name' => $plan?->name,
                'client_name' => $plan?->client?->name,
                'review_action' => $this->action,
            ], static fn ($v) => $v !== null && $v !== ''),
            self::class
        );
    }

    // الخطة المرتبطة
    public function plan()
    {
        return $this->belongsTo(ContentPlan::class, 'content_plan_id');
    }

    // المراجع الذي قام بالقرار
    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
