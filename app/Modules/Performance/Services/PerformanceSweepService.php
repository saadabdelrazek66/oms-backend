<?php

namespace App\Modules\Performance\Services;

use App\Models\PlanPost;
use App\Models\Task;
use App\Models\User;
use App\Modules\Performance\Database\Seeders\PerformanceRuleSeeder;
use App\Modules\Performance\Enums\PointSourceType;
use App\Modules\Performance\Models\PerformanceMonthlySnapshot;
use App\Modules\Performance\Models\PerformancePointRule;
use App\Modules\QuickTasks\Models\QuickTask;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PerformanceSweepService
{
    public function __construct(
        protected EffectiveDeadlineResolver $deadlineResolver,
        protected PointEvaluationEngine $engine,
        protected PerformanceReportingService $reporting,
        protected WorkingTimeCalculator $workingTime
    ) {}

    /**
     * Sweep open overdue tasks, quick tasks, and plan posts past their fair effective deadline
     * plus the overdue_unclosed_penalty grace buffer, protecting shifted and leave-covered items.
     *
     * @return array{recorded: int, protected_or_reversed: int, checked: int}
     */
    public function sweepOverdueItems(int $limitPerSource = 200, ?Carbon $asOf = null): array
    {
        $now = $asOf?->copy() ?? now();

        if (PerformancePointRule::count() === 0) {
            (new PerformanceRuleSeeder())->run();
        }

        $rule = PerformancePointRule::active()
            ->where('code', 'overdue_unclosed_penalty')
            ->first();

        if (!$rule) {
            return ['recorded' => 0, 'protected_or_reversed' => 0, 'checked' => 0];
        }

        $graceMinutes = max(60, (int) ($rule->grace_minutes ?: 1440));
        $cutoff = $now->copy()->subMinutes($graceMinutes);

        $stats = ['recorded' => 0, 'protected_or_reversed' => 0, 'checked' => 0];

        $tasks = Task::whereProjectActive()
            ->where('status', '!=', 'completed')
            ->whereNotNull('assigned_to')
            ->whereNotNull('due_date')
            ->where('due_date', '<=', $cutoff)
            ->with('assignee')
            ->limit($limitPerSource)
            ->get();

        foreach ($tasks as $task) {
            if (!$task->assignee) {
                continue;
            }
            $this->processOpenCandidate(
                sourceType: PointSourceType::TASK,
                sourceId: $task->id,
                user: $task->assignee,
                rawDeadline: Carbon::parse($task->due_date),
                originalDeadline: $task->original_due_date ? Carbon::parse($task->original_due_date) : null,
                isDisplaced: (bool) $task->is_displaced,
                displacedReason: $task->displaced_reason,
                label: 'مهمة: ' . ($task->title ?: "#{$task->id}"),
                graceMinutes: $graceMinutes,
                now: $now,
                stats: $stats
            );
        }

        $quickTasks = QuickTask::active()
            ->where('status', '!=', 'completed')
            ->whereNotNull('assigned_to')
            ->whereNotNull('deadline')
            ->where('deadline', '<=', $cutoff)
            ->with('assignee')
            ->limit($limitPerSource)
            ->get();

        foreach ($quickTasks as $qt) {
            if (!$qt->assignee) {
                continue;
            }
            $this->processOpenCandidate(
                sourceType: PointSourceType::QUICK_TASK,
                sourceId: $qt->id,
                user: $qt->assignee,
                rawDeadline: Carbon::parse($qt->deadline),
                originalDeadline: $qt->original_deadline ? Carbon::parse($qt->original_deadline) : null,
                isDisplaced: (bool) $qt->is_displaced,
                displacedReason: $qt->displaced_reason,
                label: 'مهمة سريعة: ' . ($qt->title ?: "#{$qt->id}"),
                graceMinutes: $graceMinutes,
                now: $now,
                stats: $stats
            );
        }

        $posts = PlanPost::operationalActive()
            ->whereNull('delivered_at')
            ->whereNotNull('designer_id')
            ->whereNotNull('deadline')
            ->where('deadline', '<=', $cutoff)
            ->with('designer')
            ->limit($limitPerSource)
            ->get();

        foreach ($posts as $post) {
            if (!$post->designer) {
                continue;
            }
            $this->processOpenCandidate(
                sourceType: PointSourceType::PLAN_POST,
                sourceId: $post->id,
                user: $post->designer,
                rawDeadline: Carbon::parse($post->deadline),
                originalDeadline: $post->original_deadline ? Carbon::parse($post->original_deadline) : null,
                isDisplaced: (bool) $post->is_displaced,
                displacedReason: $post->displaced_reason,
                label: 'منشور: ' . ($post->post_type ?: "#{$post->id}"),
                graceMinutes: $graceMinutes,
                now: $now,
                stats: $stats
            );
        }

        return $stats;
    }

    /**
     * Persist or lock monthly employee evaluation snapshots for fast reporting and historical freezes.
     *
     * @return array{month: string, created_or_updated: int, skipped_locked: int, locked: bool}
     */
    public function generateMonthlySnapshots(
        ?string $month = null,
        ?User $actor = null,
        bool $lock = false
    ): array {
        $board = $this->reporting->buildTeamLeaderboard($month);
        $monthKey = $board['month'];
        $rows = $board['leaderboard'];

        $updatedCount = 0;
        $skippedLocked = 0;

        DB::transaction(function () use ($rows, $monthKey, $actor, $lock, &$updatedCount, &$skippedLocked): void {
            $existingByUser = PerformanceMonthlySnapshot::query()
                ->where('month', $monthKey)
                ->get()
                ->keyBy('user_id');

            foreach ($rows as $row) {
                $userId = (int) $row['user']['id'];
                /** @var ?PerformanceMonthlySnapshot $existing */
                $existing = $existingByUser->get($userId);

                if ($existing && $existing->is_locked) {
                    $skippedLocked++;
                    continue;
                }

                $attributes = [
                    'net_points' => (int) $row['net_points'],
                    'earned_points' => (int) $row['earned_points'],
                    'deducted_points' => (int) $row['deducted_points'],
                    'waived_points' => (int) $row['waived_points'],
                    'entries_count' => (int) $row['entries_count'],
                    'on_time_count' => (int) $row['on_time_count'],
                    'late_count' => (int) $row['late_count'],
                    'on_time_rate' => (int) $row['on_time_rate'],
                    'displaced_protected_count' => (int) $row['displaced_protected_count'],
                    'lifetime_points' => (int) $row['lifetime_points'],
                    'rank' => (int) $row['rank'],
                    'tier_key' => (string) ($row['tier']['key'] ?? 'neutral'),
                    'tier_label' => (string) ($row['tier']['label'] ?? 'بدون تقييمات بعد'),
                ];

                if ($lock) {
                    $attributes['is_locked'] = true;
                    $attributes['closed_by'] = $actor?->id;
                    $attributes['closed_at'] = now();
                }

                PerformanceMonthlySnapshot::updateOrCreate(
                    ['user_id' => $userId, 'month' => $monthKey],
                    $attributes
                );

                $updatedCount++;
            }
        });

        return [
            'month' => $monthKey,
            'created_or_updated' => $updatedCount,
            'skipped_locked' => $skippedLocked,
            'locked' => $lock,
        ];
    }

    private function processOpenCandidate(
        PointSourceType $sourceType,
        int $sourceId,
        User $user,
        Carbon $rawDeadline,
        ?Carbon $originalDeadline,
        bool $isDisplaced,
        ?string $displacedReason,
        string $label,
        int $graceMinutes,
        Carbon $now,
        array &$stats
    ): void {
        if ($user->isManager()) {
            return;
        }

        $stats['checked']++;

        $resolved = $this->deadlineResolver->resolve(
            rawDeadline: $rawDeadline,
            originalDeadline: $originalDeadline,
            sourceType: $sourceType->value,
            sourceId: $sourceId,
            user: $user,
            isDisplacedFlag: $isDisplaced,
            displacedReason: $displacedReason
        );

        $effective = $resolved['effective_deadline'];
        $workingDelayMinutes = $effective
            ? $this->workingTime->signedWorkingMinutesBetween($effective, $now, $user)
            : 0;

        if (!$effective || $workingDelayMinutes <= $graceMinutes) {
            $reversed = $this->engine->reverseAppliedEntries($sourceType, $sourceId, 'overdue_open');
            if ($reversed > 0 || ($resolved['is_displaced'] ?? false)) {
                $stats['protected_or_reversed']++;
            }
            return;
        }

        $entry = $this->engine->recordRuleEvent(
            user: $user,
            sourceType: $sourceType,
            sourceId: $sourceId,
            stage: 'overdue_open',
            ruleCode: 'overdue_unclosed_penalty',
            idempotencyKey: "{$sourceType->value}:{$sourceId}:overdue_open",
            workDate: $now,
            reasonAr: "تجاوز الموعد العادل دون تسليم بعد ({$workingDelayMinutes} د عمل) — {$label}",
            meta: [
                'planned_deadline' => $resolved['planned_deadline']?->toDateTimeString(),
                'effective_deadline' => $effective->toDateTimeString(),
                'is_displaced' => (bool) ($resolved['is_displaced'] ?? false),
            ]
        );

        if ($entry && $entry->wasRecentlyCreated) {
            $stats['recorded']++;
        }
    }
}
