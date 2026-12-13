<?php

namespace App\Models;

use App\Models\Permission;
use App\Services\ActivityLogHelper;
use App\Services\CatalogCache;
use App\Services\PermissionPresetService;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Enums\Role;
use App\Enums\WorkType;
use App\Traits\Archivable;
use Spatie\Activitylog\Contracts\Activity;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['name','job_title', 'email', 'password', 'role', 'salary',
        'default_task_rate', 'commission_type', 'commission_rate',
        'has_custom_permissions', 'phone','work_type', 'work_start_time', 'work_end_time', 'daily_work_hours', 'work_start_day', 'work_end_day', 'working_days', 'hire_date', 'probation_ends_at'])]
#[Hidden(['password', 'remember_token', 'vault_pin', 'vault_recovery_codes'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasApiTokens, LogsActivity, SoftDeletes, Archivable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'work_type' => WorkType::class,
            'daily_work_hours' => 'float',
            'working_days' => 'array',
            'hire_date' => 'date:Y-m-d',
            'probation_ends_at' => 'date:Y-m-d',
            'salary' => 'decimal:2',
            'default_task_rate' => 'decimal:2',
            'commission_rate' => 'decimal:2',
            'vault_recovery_codes' => 'array',
            'vault_pin_updated_at' => 'datetime',
            'vault_recovery_codes_generated_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()
            ->useLogName('User')
            ->setDescriptionForEvent(fn (string $eventName) => 'تم ' . ActivityLogHelper::eventActionArabic($eventName) . ' بيانات الموظف');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        ActivityLogHelper::tapStandardEntity(
            $activity,
            $eventName,
            'بيانات الموظف',
            $this->id,
            $this->name,
            ['user_id' => $this->id],
            self::class
        );
    }

    public function hasRole(Role $role): bool
    {
        return $this->role === $role;
    }

    /**
     * استخراج جدول العمل والعطلة الأسبوعية الفعلي للموظف وفق الهرمية الثلاثية:
     * 1. تخصيص الموظف الشخصي (working_days)
     * 2. جدول القسم الأساسي أو المحدد (departments.weekend_days)
     * 3. الإعداد العام للشركة (SystemSetting: weekend_days)
     *
     * @return array{
     *     source: 'employee'|'department'|'company',
     *     department_id: ?int,
     *     department_name: ?string,
     *     working_days: array<int, string>,
     *     weekend_days: array<int, string>
     * }
     */
    public function getEffectiveSchedule(): array
    {
        $allDays = ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday'];
        $normalize = static function ($list) use ($allDays): array {
            return array_values(array_intersect(
                $allDays,
                array_unique(array_map(static fn ($d) => strtolower(trim((string) $d)), (array) $list))
            ));
        };

        // 1. تخصيص الموظف الشخصي
        $customWorking = $normalize($this->working_days ?? []);
        if (!empty($customWorking)) {
            $weekend = array_values(array_diff($allDays, $customWorking));
            return [
                'source' => 'employee',
                'department_id' => null,
                'department_name' => null,
                'working_days' => $customWorking,
                'weekend_days' => $weekend,
            ];
        }

        // 2. جدول القسم الأساسي للموظف (ثم الأقسام الأخرى إن لم يحدد الأساسي)
        $departments = $this->relationLoaded('departments')
            ? $this->departments
            : $this->departments()->get(['departments.id', 'departments.name', 'departments.weekend_days']);

        if ($departments->isNotEmpty()) {
            $ordered = $departments->sortByDesc(fn ($dept) => (bool) ($dept->pivot?->is_primary ?? false));
            foreach ($ordered as $dept) {
                $deptWeekends = $normalize($dept->weekend_days ?? []);
                if (!empty($deptWeekends)) {
                    $working = array_values(array_diff($allDays, $deptWeekends));
                    return [
                        'source' => 'department',
                        'department_id' => (int) $dept->id,
                        'department_name' => (string) $dept->name,
                        'working_days' => $working,
                        'weekend_days' => $deptWeekends,
                    ];
                }
            }
        }

        // 3. الإعداد العام للشركة
        try {
            $companyWeekends = $normalize(app(\App\Services\SettingService::class)->get('weekend_days', ['friday']));
        } catch (\Throwable $e) {
            $companyWeekends = ['friday'];
        }

        if (empty($companyWeekends)) {
            $companyWeekends = ['friday'];
        }

        return [
            'source' => 'company',
            'department_id' => null,
            'department_name' => null,
            'working_days' => array_values(array_diff($allDays, $companyWeekends)),
            'weekend_days' => $companyWeekends,
        ];
    }

    /**
     * فحص ما إذا كان يوم محدد هو يوم عمل لهذا الموظف
     */
    public function isWorkingDay($date): bool
    {
        $carbon = $date instanceof \Carbon\Carbon ? $date : \Carbon\Carbon::parse($date);
        $dayName = strtolower($carbon->format('l'));
        $schedule = $this->getEffectiveSchedule();

        return !in_array($dayName, $schedule['weekend_days'], true);
    }

    /**
     * الحصول على يوم العمل التالي للموظف مع تخطي أيام العطلة الأسبوعية
     */
    public function getNextWorkingDay($date): \Carbon\Carbon
    {
        $next = ($date instanceof \Carbon\Carbon ? $date->copy() : \Carbon\Carbon::parse($date))->addDay()->startOfDay();
        $safety = 0;
        while (!$this->isWorkingDay($next) && $safety < 14) {
            $next->addDay();
            $safety++;
        }
        return $next;
    }

    /**
     * الحصول على سعة ساعات العمل اليومية المعتمدة للموظف ديناميكياً من الإعدادات
     */
    public function getDailyCapacity(): float
    {
        try {
            $defaultDaily = (float) app(\App\Services\SettingService::class)->get('default_daily_hours', 8.0);
        } catch (\Throwable $e) {
            $defaultDaily = 8.0;
        }

        return (float) ($this->daily_work_hours && (float) $this->daily_work_hours > 0 ? $this->daily_work_hours : $defaultDaily);
    }

    // علاقة الموظف بالخطط المشترك بها
    public function contentPlans()
    {
        return $this->belongsToMany(ContentPlan::class, 'content_plan_user')
            ->withPivot('task_role')
            ->withTimestamps();
    }

    // جلب جميع الأقسام (الأساسية والفرعية) التي يتواجد بها الموظف
    public function departments()
    {
        return $this->belongsToMany(Department::class, 'department_user')
            ->withPivot('is_primary')
            ->withTimestamps();
    }

    // جلب القسم الأساسي فقط للموظف
    public function primaryDepartment()
    {
        return $this->belongsToMany(Department::class, 'department_user')
            ->wherePivot('is_primary', true)
            ->withTimestamps();
    }

    // المشاريع المصرح للمستخدم الدخول إليها
    public function projects()
    {
        return $this->belongsToMany(Project::class, 'project_user');
    }

    // المهام التي قام المستخدم بإنشائها
    public function createdTasks()
    {
        return $this->hasMany(Task::class, 'created_by');
    }

    // المهام المسندة إلى المستخدم لتنفيذها
    public function assignedTasks()
    {
        return $this->hasMany(Task::class, 'assigned_to');
    }

    // --- نظام الصلاحيات (RBAC Permissions) ---

    public function permissions()
    {
        return $this->belongsToMany(Permission::class, 'user_permissions')->withTimestamps();
    }

    public function isManager(): bool
    {
        $roleValue = is_object($this->role) ? ($this->role->value ?? '') : (string)($this->role ?? '');
        return strtolower($roleValue) === 'manager';
    }

    public function getPermissionCodes(): array
    {
        if ($this->isManager()) {
            return Permission::pluck('code')->toArray();
        }

        if ($this->relationLoaded('permissions')) {
            $codes = $this->permissions->pluck('code')->toArray();
        } else {
            $codes = $this->permissions()->pluck('code')->toArray();
        }

        // إذا تم تخصيص صلاحيات للموظف (سواء فارغة أو محددة)، نعتمدها ولا نعود للـ preset
        if ($this->has_custom_permissions) {
            return $codes;
        }

        // إذا لم يكن للموظف أي صلاحية مخصصة، نمنحه الصلاحيات الافتراضية المناسبة لوظيفته
        if (empty($codes)) {
            return PermissionPresetService::getDefaultPermissionsForUser($this);
        }

        return $codes;
    }

    public function getPermissionCodesAttribute(): array
    {
        return $this->getPermissionCodes();
    }

    public function hasPermission(string $permissionCode): bool
    {
        if ($this->isManager()) {
            return true;
        }

        return in_array($permissionCode, $this->getPermissionCodes());
    }

    public function hasAnyPermission(array $permissionCodes): bool
    {
        if ($this->isManager()) {
            return true;
        }

        $userCodes = $this->getPermissionCodes();
        return !empty(array_intersect($permissionCodes, $userCodes));
    }

    protected static function booted(): void
    {
        $invalidate = static function (): void {
            CatalogCache::bump(CatalogCache::DOMAIN_USERS_OPTIONS);
            CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        };
        static::saved($invalidate);
        static::deleted($invalidate);
        static::restored($invalidate);
    }

    public function financialCommissions()
    {
        return $this->hasMany(\App\Modules\Finance\Models\FinancialCommission::class);
    }

    public function managedClients()
    {
        return $this->hasMany(Client::class, 'sales_rep_id');
    }

    public function leaveBalances()
    {
        return $this->hasMany(\App\Modules\Leaves\Models\LeaveBalance::class);
    }

    public function leaveRequests()
    {
        return $this->hasMany(\App\Modules\Leaves\Models\LeaveRequest::class);
    }

    public function attendanceDevices()
    {
        return $this->hasMany(\App\Modules\Attendance\Models\AttendanceDevice::class);
    }

    public function attendanceRecords()
    {
        return $this->hasMany(\App\Modules\Attendance\Models\AttendanceRecord::class);
    }

    public function performancePointEntries()
    {
        return $this->hasMany(\App\Modules\Performance\Models\PerformancePointEntry::class);
    }
}
