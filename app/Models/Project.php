<?php

namespace App\Models;

use App\Services\ActivityLogHelper;
use App\Services\CatalogCache;
use App\Traits\Archivable;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Illuminate\Database\Eloquent\SoftDeletes;

class Project extends Model
{
    use LogsActivity, SoftDeletes, Archivable;

    protected $fillable = [
        'name',
        'description',
        'status',
        'start_date',
        'end_date',
    ];


    protected $appends = ['progress'];

    protected static function booted(): void
    {
        $invalidate = static fn () => CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()
            ->useLogName('Project')
            ->setDescriptionForEvent(fn (string $eventName) => 'تم ' . ActivityLogHelper::eventActionArabic($eventName) . ' المشروع');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        ActivityLogHelper::tapStandardEntity(
            $activity,
            $eventName,
            'المشروع',
            $this->id,
            $this->name,
            ['project_id' => $this->id],
            self::class
        );
    }

    protected function serializeDate(\DateTimeInterface $date)
    {
        return $date->format('Y-m-d H:i:s');
    }
    // علاقة المشروع بالأقسام (Many-to-Many)
    public function departments()
    {
        return $this->belongsToMany(Department::class, 'department_project');
    }

    // علاقة المشروع بأعضاء الفريق المصرح لهم بالدخول (Many-to-Many)
    public function users()
    {
        return $this->belongsToMany(User::class, 'project_user');
    }

    // المهام التابعة لهذا المشروع
    public function tasks()
    {
        return $this->hasMany(Task::class);
    }

    /**
     * حساب نسبة إنجاز المشروع بناءً على المهام المكتملة
     */
    public function getProgressAttribute()
    {
        if (array_key_exists('tasks_count', $this->attributes) && array_key_exists('completed_tasks_count', $this->attributes)) {
            $totalTasks = (int) $this->attributes['tasks_count'];
            if ($totalTasks === 0) {
                return 0;
            }

            return round(((int) $this->attributes['completed_tasks_count'] / $totalTasks) * 100);
        }

        // استخدام العلاقات المحملة لمنع مشكلة (N+1 Query Problem)
        if ($this->relationLoaded('tasks')) {
            $totalTasks = $this->tasks->count();
            if ($totalTasks === 0)
                return 0;
            $completedTasks = $this->tasks->where('status', 'completed')->count();
            return round(($completedTasks / $totalTasks) * 100);
        }

        // في حالة استدعاء المشروع منفرداً
        $totalTasks = $this->tasks()->count();
        if ($totalTasks === 0)
            return 0;

        $completedTasks = $this->tasks()->where('status', 'completed')->count();
        return round(($completedTasks / $totalTasks) * 100);
    }
}
