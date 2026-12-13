<?php

namespace App\Modules\Performance\Services;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Models\PerformancePointEntry;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PerformanceReportingService
{
    public const ON_TIME_RULE_CODES = [
        'delivery_early',
        'delivery_on_time',
        'plan_stage_on_time',
    ];

    public const LATE_RULE_CODES = [
        'delivery_late_minor',
        'delivery_late_moderate',
        'delivery_late_severe',
        'plan_stage_late',
    ];

    /**
     * Resolve start and end bounds (YYYY-MM-DD) for a YYYY-MM month string.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function monthRange(?string $month): array
    {
        $parsed = $month && preg_match('/^\d{4}-\d{2}$/', $month)
            ? Carbon::createFromFormat('Y-m', $month)->startOfMonth()
            : Carbon::today()->startOfMonth();

        return [
            $parsed->format('Y-m'),
            $parsed->toDateString(),
            $parsed->copy()->endOfMonth()->toDateString(),
        ];
    }

    public function buildUserSummary(int $userId, ?string $month = null): array
    {
        [$monthKey, $startDate, $endDate] = $this->monthRange($month);

        $onTimeList = $this->quotedList(self::ON_TIME_RULE_CODES);
        $lateList = $this->quotedList(self::LATE_RULE_CODES);
        $applied = PointEntryStatus::APPLIED->value;
        $waived = PointEntryStatus::WAIVED->value;

        $row = PerformancePointEntry::query()
            ->where('user_id', $userId)
            ->whereBetween('work_date', [$startDate, $endDate])
            ->selectRaw("
                COALESCE(SUM(CASE WHEN status = ? THEN points ELSE 0 END), 0) as net_points,
                COALESCE(SUM(CASE WHEN status = ? AND points > 0 THEN points ELSE 0 END), 0) as earned_points,
                COALESCE(ABS(SUM(CASE WHEN status = ? AND points < 0 THEN points ELSE 0 END)), 0) as deducted_points,
                COALESCE(ABS(SUM(CASE WHEN status = ? AND points < 0 THEN points ELSE 0 END)), 0) as waived_points,
                COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as entries_count,
                COALESCE(SUM(CASE WHEN status = ? AND rule_code IN ({$onTimeList}) THEN 1 ELSE 0 END), 0) as on_time_count,
                COALESCE(SUM(CASE WHEN status = ? AND rule_code IN ({$lateList}) THEN 1 ELSE 0 END), 0) as late_count,
                COALESCE(SUM(CASE WHEN status = ? AND is_displaced_snapshot = 1 THEN 1 ELSE 0 END), 0) as displaced_protected_count
            ", [$applied, $applied, $applied, $waived, $applied, $applied, $applied, $applied])
            ->first();

        $lifetimePoints = (int) PerformancePointEntry::query()
            ->where('user_id', $userId)
            ->where('status', $applied)
            ->sum('points');

        $netPoints = (int) ($row->net_points ?? 0);
        $onTimeCount = (int) ($row->on_time_count ?? 0);
        $lateCount = (int) ($row->late_count ?? 0);
        $evaluatedCount = $onTimeCount + $lateCount;
        $onTimeRate = $evaluatedCount > 0 ? (int) round(($onTimeCount / $evaluatedCount) * 100) : 100;

        return [
            'month' => $monthKey,
            'net_points' => $netPoints,
            'earned_points' => (int) ($row->earned_points ?? 0),
            'deducted_points' => (int) ($row->deducted_points ?? 0),
            'waived_points' => (int) ($row->waived_points ?? 0),
            'entries_count' => (int) ($row->entries_count ?? 0),
            'on_time_count' => $onTimeCount,
            'late_count' => $lateCount,
            'on_time_rate' => $onTimeRate,
            'displaced_protected_count' => (int) ($row->displaced_protected_count ?? 0),
            'lifetime_points' => $lifetimePoints,
            'tier' => $this->resolveTier($netPoints, $onTimeRate, $evaluatedCount),
        ];
    }

    public function listEntries(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        $query = PerformancePointEntry::query()
            ->select([
                'id',
                'user_id',
                'rule_id',
                'rule_code',
                'source_type',
                'source_id',
                'stage',
                'points',
                'status',
                'work_date',
                'planned_deadline',
                'effective_deadline',
                'completed_at',
                'delay_minutes',
                'is_displaced_snapshot',
                'shift_notes',
                'reason_ar',
                'created_by',
                'waived_by',
                'waived_reason',
                'waived_at',
                'created_at',
            ])
            ->with([
                'user:id,name,job_title',
                'creator:id,name',
                'waivedBy:id,name',
            ]);

        if (!empty($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        if (!empty($filters['month']) && preg_match('/^\d{4}-\d{2}$/', (string) $filters['month'])) {
            [, $startDate, $endDate] = $this->monthRange((string) $filters['month']);
            $query->whereBetween('work_date', [$startDate, $endDate]);
        }

        if (!empty($filters['source_type'])) {
            $query->where('source_type', (string) $filters['source_type']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if (!empty($filters['polarity'])) {
            if ($filters['polarity'] === 'positive') {
                $query->where('points', '>', 0);
            } elseif ($filters['polarity'] === 'negative') {
                $query->where('points', '<', 0);
            }
        }

        if (!empty($filters['only_displaced'])) {
            $query->where('is_displaced_snapshot', true);
        }

        if (!empty($filters['exclude_managers'])) {
            $query->whereHas('user', fn ($q) => $q->where('role', '!=', 'manager'));
        }

        return $query
            ->orderByDesc('work_date')
            ->orderByDesc('id')
            ->paginate(min(100, max(5, $perPage)));
    }

    /**
     * Build ranked monthly team performance summary in O(1) aggregate queries.
     *
     * @return array{month: string, summary: array, leaderboard: array<int, array>}
     */
    public function buildTeamLeaderboard(?string $month = null, ?int $departmentId = null, ?string $search = null): array
    {
        [$monthKey, $startDate, $endDate] = $this->monthRange($month);

        $usersQuery = User::query()
            ->where('role', '!=', 'manager')
            ->where(function ($q) use ($startDate): void {
                $q->whereNull('users.archived_at')
                    ->orWhere('users.archived_at', '>', $startDate);
            })
            ->select(['id', 'name', 'job_title', 'work_type'])
            ->with(['departments:id,name']);

        if ($departmentId) {
            $usersQuery->whereHas('departments', fn ($q) => $q->where('departments.id', $departmentId));
        }

        if ($search !== null && trim($search) !== '') {
            $term = trim($search);
            $usersQuery->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('job_title', 'like', "%{$term}%");
            });
        }

        $users = $usersQuery->orderBy('name')->get();
        $userIds = $users->pluck('id')->all();

        $monthlyByUser = collect();
        $lifetimeByUser = collect();

        if (!empty($userIds)) {
            $onTimeList = $this->quotedList(self::ON_TIME_RULE_CODES);
            $lateList = $this->quotedList(self::LATE_RULE_CODES);
            $applied = PointEntryStatus::APPLIED->value;
            $waived = PointEntryStatus::WAIVED->value;

            $monthlyByUser = PerformancePointEntry::query()
                ->whereIn('user_id', $userIds)
                ->whereBetween('work_date', [$startDate, $endDate])
                ->selectRaw("
                    user_id,
                    COALESCE(SUM(CASE WHEN status = ? THEN points ELSE 0 END), 0) as net_points,
                    COALESCE(SUM(CASE WHEN status = ? AND points > 0 THEN points ELSE 0 END), 0) as earned_points,
                    COALESCE(ABS(SUM(CASE WHEN status = ? AND points < 0 THEN points ELSE 0 END)), 0) as deducted_points,
                    COALESCE(ABS(SUM(CASE WHEN status = ? AND points < 0 THEN points ELSE 0 END)), 0) as waived_points,
                    COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as entries_count,
                    COALESCE(SUM(CASE WHEN status = ? AND rule_code IN ({$onTimeList}) THEN 1 ELSE 0 END), 0) as on_time_count,
                    COALESCE(SUM(CASE WHEN status = ? AND rule_code IN ({$lateList}) THEN 1 ELSE 0 END), 0) as late_count,
                    COALESCE(SUM(CASE WHEN status = ? AND is_displaced_snapshot = 1 THEN 1 ELSE 0 END), 0) as displaced_protected_count
                ", [$applied, $applied, $applied, $waived, $applied, $applied, $applied, $applied])
                ->groupBy('user_id')
                ->get()
                ->keyBy('user_id');

            $lifetimeByUser = PerformancePointEntry::query()
                ->whereIn('user_id', $userIds)
                ->where('status', $applied)
                ->select('user_id', DB::raw('COALESCE(SUM(points), 0) as total_points'))
                ->groupBy('user_id')
                ->pluck('total_points', 'user_id');
        }

        $leaderboard = $users->map(function (User $u) use ($monthlyByUser, $lifetimeByUser) {
            $agg = $monthlyByUser->get($u->id);
            $netPoints = (int) ($agg->net_points ?? 0);
            $onTimeCount = (int) ($agg->on_time_count ?? 0);
            $lateCount = (int) ($agg->late_count ?? 0);
            $evaluated = $onTimeCount + $lateCount;
            $onTimeRate = $evaluated > 0 ? (int) round(($onTimeCount / $evaluated) * 100) : 100;

            return [
                'user' => [
                    'id' => $u->id,
                    'name' => $u->name,
                    'job_title' => $u->job_title,
                    'work_type' => $u->work_type instanceof WorkType ? $u->work_type->value : $u->work_type,
                    'departments' => $u->departments->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values(),
                ],
                'net_points' => $netPoints,
                'earned_points' => (int) ($agg->earned_points ?? 0),
                'deducted_points' => (int) ($agg->deducted_points ?? 0),
                'waived_points' => (int) ($agg->waived_points ?? 0),
                'entries_count' => (int) ($agg->entries_count ?? 0),
                'on_time_count' => $onTimeCount,
                'late_count' => $lateCount,
                'on_time_rate' => $onTimeRate,
                'displaced_protected_count' => (int) ($agg->displaced_protected_count ?? 0),
                'lifetime_points' => (int) ($lifetimeByUser->get($u->id) ?? 0),
                'tier' => $this->resolveTier($netPoints, $onTimeRate, $evaluated),
            ];
        })->sort(function (array $a, array $b): int {
            return [$b['net_points'], $b['on_time_rate'], $a['user']['name']]
                <=> [$a['net_points'], $a['on_time_rate'], $b['user']['name']];
        })->values()->map(function (array $row, int $idx): array {
            $row['rank'] = $idx + 1;
            return $row;
        });

        $totalEmployees = $leaderboard->count();
        $totalOnTime = (int) $leaderboard->sum('on_time_count');
        $totalLate = (int) $leaderboard->sum('late_count');

        return [
            'month' => $monthKey,
            'summary' => [
                'total_employees' => $totalEmployees,
                'total_net_points' => (int) $leaderboard->sum('net_points'),
                'total_earned_points' => (int) $leaderboard->sum('earned_points'),
                'total_deducted_points' => (int) $leaderboard->sum('deducted_points'),
                'total_waived_points' => (int) $leaderboard->sum('waived_points'),
                'total_displaced_protected' => (int) $leaderboard->sum('displaced_protected_count'),
                'avg_points' => $totalEmployees > 0 ? round($leaderboard->sum('net_points') / $totalEmployees, 1) : 0,
                'team_on_time_rate' => ($totalOnTime + $totalLate) > 0
                    ? (int) round(($totalOnTime / ($totalOnTime + $totalLate)) * 100)
                    : 100,
            ],
            'leaderboard' => $leaderboard->all(),
        ];
    }

    /**
     * @return array{key: string, label: string}
     */
    private function resolveTier(int $netPoints, int $onTimeRate, int $evaluatedCount): array
    {
        if ($evaluatedCount === 0 && $netPoints === 0) {
            return ['key' => 'neutral', 'label' => 'بدون تقييمات بعد'];
        }
        if ($netPoints >= 80 && $onTimeRate >= 85) {
            return ['key' => 'excellent', 'label' => 'أداء متميز'];
        }
        if ($netPoints >= 30 && $onTimeRate >= 70) {
            return ['key' => 'committed', 'label' => 'ملتزم'];
        }
        if ($netPoints >= 0) {
            return ['key' => 'steady', 'label' => 'مستقر'];
        }

        return ['key' => 'needs_attention', 'label' => 'يحتاج متابعة'];
    }

    /**
     * @param array<int, string> $codes
     */
    private function quotedList(array $codes): string
    {
        return implode(',', array_map(fn (string $c) => "'" . addslashes($c) . "'", $codes));
    }
}
