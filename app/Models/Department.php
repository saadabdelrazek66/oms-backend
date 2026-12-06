<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Illuminate\Database\Eloquent\SoftDeletes;


class Department extends Model
{
    use LogsActivity, SoftDeletes;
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
            ->setDescriptionForEvent(fn(string $eventName) => "قام المستخدم بـ {$eventName} قسم");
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
