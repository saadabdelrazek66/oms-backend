<?php

namespace App\Modules\Leaves\Services;

use App\Enums\WorkType;
use App\Models\Department;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Support\Collection;

class LeaveWorkScheduleService
{
    public const ALL_DAYS = [
        'saturday',
        'sunday',
        'monday',
        'tuesday',
        'wednesday',
        'thursday',
        'friday',
    ];

    public const DAY_LABELS_AR = [
        'saturday' => 'السبت',
        'sunday' => 'الأحد',
        'monday' => 'الإثنين',
        'tuesday' => 'الثلاثاء',
        'wednesday' => 'الأربعاء',
        'thursday' => 'الخميس',
        'friday' => 'الجمعة',
    ];

    public const SOURCE_LABELS_AR = [
        'employee' => 'تخصيص فردي للموظف',
        'department' => 'جدول القسم',
        'company' => 'الإعداد العام للشركة',
    ];

    /**
     * Normalize an array of day names against ALL_DAYS preserving canonical order.
     *
     * @return array<int, string>
     */
    public function normalizeWeekdays(?array $days): array
    {
        if (empty($days)) {
            return [];
        }

        $clean = array_unique(array_map(
            static fn ($d) => strtolower(trim((string) $d)),
            $days
        ));

        return array_values(array_intersect(self::ALL_DAYS, $clean));
    }

    /**
     * Resolve effective working & weekend schedule for a single employee.
     *
     * @return array{
     *     source: 'employee'|'department'|'company',
     *     source_label: string,
     *     department_id: ?int,
     *     department_name: ?string,
     *     working_days: array<int, string>,
     *     weekend_days: array<int, string>,
     *     weekend_days_labels: array<int, string>,
     *     work_days_per_week: int
     * }
     */
    public function getUserSchedule(User $user): array
    {
        $resolved = $user->getEffectiveSchedule();
        $weekendLabels = array_values(array_map(
            static fn (string $day) => self::DAY_LABELS_AR[$day] ?? $day,
            $resolved['weekend_days']
        ));

        return [
            'source' => $resolved['source'],
            'source_label' => self::SOURCE_LABELS_AR[$resolved['source']] ?? $resolved['source'],
            'department_id' => $resolved['department_id'],
            'department_name' => $resolved['department_name'],
            'working_days' => $resolved['working_days'],
            'weekend_days' => $resolved['weekend_days'],
            'weekend_days_labels' => $weekendLabels,
            'work_days_per_week' => count($resolved['working_days']),
        ];
    }

    /**
     * Get the current company-wide default weekend days from system settings.
     *
     * @return array<int, string>
     */
    public function getCompanyWeekendDays(): array
    {
        try {
            $days = $this->normalizeWeekdays((array) SettingService::get('weekend_days', ['friday']));
        } catch (\Throwable $e) {
            $days = ['friday'];
        }

        return empty($days) ? ['friday'] : $days;
    }

    /**
     * List all departments with their custom or inherited weekend configurations.
     */
    public function listDepartmentSchedules(): Collection
    {
        $companyDefaults = $this->getCompanyWeekendDays();

        return Department::query()
            ->unarchived()
            ->withCount(['users' => fn ($q) => $q->unarchived()])
            ->orderBy('name')
            ->get()
            ->map(function (Department $dept) use ($companyDefaults) {
                $custom = $this->normalizeWeekdays($dept->weekend_days);
                $inherits = empty($custom);
                $effective = $inherits ? $companyDefaults : $custom;

                return [
                    'id' => $dept->id,
                    'name' => $dept->name,
                    'description' => $dept->description,
                    'users_count' => (int) $dept->users_count,
                    'inherits_company_default' => $inherits,
                    'weekend_days' => $custom ?: null,
                    'effective_weekend_days' => $effective,
                    'effective_weekend_labels' => array_values(array_map(
                        static fn (string $d) => self::DAY_LABELS_AR[$d] ?? $d,
                        $effective
                    )),
                ];
            });
    }

    /**
     * List employees with their resolved schedule hierarchy and individual override metadata.
     */
    public function listEmployeeSchedules(array $filters = []): Collection
    {
        $query = User::query()
            ->with(['departments:id,name,weekend_days'])
            ->orderBy('name');

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('job_title', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['department_id'])) {
            $deptId = (int) $filters['department_id'];
            $query->whereHas('departments', fn ($q) => $q->where('departments.id', $deptId));
        }

        return $query->get()->map(function (User $user) {
            $schedule = $this->getUserSchedule($user);
            $primaryDept = $user->departments
                ->sortByDesc(fn ($d) => (bool) ($d->pivot?->is_primary ?? false))
                ->first();

            $workTypeVal = $user->work_type instanceof WorkType
                ? $user->work_type->value
                : (string) ($user->work_type ?? '');

            return [
                'id' => $user->id,
                'name' => $user->name,
                'job_title' => $user->job_title,
                'work_type' => $workTypeVal,
                'work_type_label' => $user->work_type instanceof WorkType ? $user->work_type->label() : $workTypeVal,
                'hire_date' => $user->hire_date?->format('Y-m-d'),
                'probation_ends_at' => $user->probation_ends_at?->format('Y-m-d'),
                'primary_department' => $primaryDept ? [
                    'id' => $primaryDept->id,
                    'name' => $primaryDept->name,
                ] : null,
                'has_personal_override' => $schedule['source'] === 'employee',
                'effective_schedule' => $schedule,
            ];
        });
    }

    /**
     * Update department weekend days (null/empty inherits from company settings).
     */
    public function updateDepartmentWeekendDays(Department $department, ?array $weekendDays): Department
    {
        $normalized = $this->normalizeWeekdays($weekendDays);
        $department->weekend_days = empty($normalized) ? null : $normalized;
        $department->save();

        return $department->fresh();
    }

    /**
     * Update employee personal weekend days by translating to working_days (or null to inherit).
     */
    public function updateEmployeeWeekendDays(User $user, ?array $weekendDays): User
    {
        $normalized = $this->normalizeWeekdays($weekendDays);

        if (empty($normalized)) {
            $user->working_days = null;
        } else {
            $user->working_days = array_values(array_diff(self::ALL_DAYS, $normalized));
        }

        $user->save();

        return $user->fresh('departments');
    }
}
