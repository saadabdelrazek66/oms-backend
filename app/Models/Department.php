<?php

namespace App\Models;

use App\Services\ActivityLogHelper;
use App\Traits\Archivable;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Illuminate\Database\Eloquent\SoftDeletes;


class Department extends Model
{
    use LogsActivity, SoftDeletes, Archivable;
    protected $fillable = ['name', 'description', 'weekend_days'];

    protected function casts(): array
    {
        return [
            'weekend_days' => 'array',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()
            ->useLogName('Department')
            ->setDescriptionForEvent(fn (string $eventName) => 'تم ' . ActivityLogHelper::eventActionArabic($eventName) . ' القسم');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        ActivityLogHelper::tapStandardEntity(
            $activity,
            $eventName,
            'القسم',
            $this->id,
            $this->name,
            ['department_id' => $this->id],
            self::class
        );
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'department_user')
            ->withPivot('is_primary')
            ->withTimestamps();
    }

    // المشاريع التابعة لهذا القسم
    public function projects()
    {
        return $this->belongsToMany(Project::class, 'department_project');
    }
}
