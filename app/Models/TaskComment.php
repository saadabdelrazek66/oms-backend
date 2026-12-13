<?php
namespace App\Models;
use App\Services\ActivityLogHelper;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class TaskComment extends Model
{
    use LogsActivity;
    protected $fillable = ['task_id', 'user_id', 'comment', 'is_deleted', 'is_edited'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()
            ->useLogName('TaskComment')
            ->setDescriptionForEvent(fn (string $eventName) => 'تم ' . ActivityLogHelper::eventActionArabic($eventName) . ' تعليق على المهمة');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        ActivityLogHelper::tapStandardEntity(
            $activity,
            $eventName,
            'تعليق على المهمة',
            $this->id,
            $this->task_id ? "مهمة #{$this->task_id}" : null,
            ['task_id' => $this->task_id],
            self::class
        );
    }

    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
