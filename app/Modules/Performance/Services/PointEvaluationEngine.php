<?php

namespace App\Modules\Performance\Services;

use App\Models\User;
use App\Modules\Performance\Database\Seeders\PerformanceRuleSeeder;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Enums\PointSourceType;
use App\Modules\Performance\Models\PerformancePointEntry;
use App\Modules\Performance\Models\PerformancePointRule;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PointEvaluationEngine
{
    public function __construct(
        protected EffectiveDeadlineResolver $deadlineResolver,
        protected WorkingTimeCalculator $workingTime
    ) {}

    /**
     * Evaluate delivery/completion timeliness for a work item against its fair effective deadline.
     *
     * @param array{
     *   planned_deadline: ?Carbon,
     *   effective_deadline: ?Carbon,
     *   is_displaced: bool,
     *   shift_notes: ?string
     * } $resolved
     * @param array{
     *   rule_prefix?: string,
     *   is_urgent?: bool,
     *   meta?: array
     * } $options
     */
    public function evaluateTimeliness(
        User $user,
        PointSourceType $sourceType,
        int $sourceId,
        string $stage,
        array $resolved,
        Carbon $completedAt,
        string $itemLabel,
        array $options = []
    ): ?PerformancePointEntry {
        $effective = $resolved['effective_deadline'] ?? null;
        if (!$effective instanceof Carbon) {
            return null;
        }

        $rules = $this->getActiveRules();
        $prefix = $options['rule_prefix'] ?? 'delivery';
        $diffMinutes = $this->workingTime->signedWorkingMinutesBetween($effective, $completedAt, $user);
        $calendarDiffMinutes = (int) $effective->diffInMinutes($completedAt, false);

        [$ruleCode, $isTimely, $graceMinutes] = $this->resolveTimelinessRuleCode($prefix, $diffMinutes, $rules);

        $rule = $rules->get($ruleCode);
        if (!$rule) {
            return null;
        }

        $isDisplaced = (bool) ($resolved['is_displaced'] ?? false);
        $shiftNotes = $resolved['shift_notes'] ?? null;
        $reasonAr = $this->buildTimelinessReason(
            $itemLabel,
            $rule->name_ar,
            $diffMinutes,
            $isDisplaced,
            $shiftNotes
        );

        $baseKey = $options['idempotency_key'] ?? "{$sourceType->value}:{$sourceId}:{$stage}";

        // Replace any open-overdue placeholder penalty with the real completion/delivery outcome to prevent double deduction.
        if (in_array($stage, ['completion', 'delivery'], true)) {
            $this->reverseAppliedEntries($sourceType, $sourceId, 'overdue_open');
        }

        $entry = $this->upsertIdempotentEntry([
            'user_id' => $user->id,
            'rule_id' => $rule->id,
            'rule_code' => $rule->code,
            'idempotency_key' => $baseKey,
            'source_type' => $sourceType->value,
            'source_id' => $sourceId,
            'stage' => $stage,
            'points' => (int) $rule->points,
            'work_date' => $completedAt->toDateString(),
            'planned_deadline' => $resolved['planned_deadline'] ?? $effective,
            'effective_deadline' => $effective,
            'completed_at' => $completedAt,
            'delay_minutes' => $diffMinutes,
            'is_displaced_snapshot' => $isDisplaced,
            'shift_notes' => $shiftNotes,
            'reason_ar' => $reasonAr,
            'meta' => array_merge($options['meta'] ?? [], [
                'grace_minutes' => $graceMinutes,
                'calendar_delay_minutes' => $calendarDiffMinutes,
                'timing_mode' => 'working_minutes',
            ]),
        ]);

        // Award urgent bonus only when completed timely and rule is active; reverse if later marked late.
        if (!empty($options['is_urgent'])) {
            if ($isTimely && $rules->has('urgent_on_time_bonus')) {
                $this->recordRuleEvent(
                    user: $user,
                    sourceType: $sourceType,
                    sourceId: $sourceId,
                    stage: "{$stage}_urgent_bonus",
                    ruleCode: 'urgent_on_time_bonus',
                    idempotencyKey: "{$baseKey}:urgent_bonus",
                    workDate: $completedAt,
                    reasonAr: "مكافأة إنجاز عاجل في الموعد — {$itemLabel}",
                    meta: $options['meta'] ?? []
                );
            } elseif (!$isTimely) {
                $this->reverseAppliedEntries($sourceType, $sourceId, "{$stage}_urgent_bonus");
            }
        }

        return $entry;
    }

    /**
     * Record a standalone rule-based quality or event point entry cleanly without duplicates.
     */
    public function recordRuleEvent(
        User $user,
        PointSourceType $sourceType,
        int $sourceId,
        string $stage,
        string $ruleCode,
        string $idempotencyKey,
        Carbon $workDate,
        string $reasonAr,
        array $meta = []
    ): ?PerformancePointEntry {
        $rule = $this->getActiveRules()->get($ruleCode);
        if (!$rule) {
            return null;
        }

        return $this->upsertIdempotentEntry([
            'user_id' => $user->id,
            'rule_id' => $rule->id,
            'rule_code' => $rule->code,
            'idempotency_key' => $idempotencyKey,
            'source_type' => $sourceType->value,
            'source_id' => $sourceId,
            'stage' => $stage,
            'points' => (int) $rule->points,
            'work_date' => $workDate->toDateString(),
            'planned_deadline' => null,
            'effective_deadline' => null,
            'completed_at' => $workDate,
            'delay_minutes' => 0,
            'is_displaced_snapshot' => false,
            'shift_notes' => null,
            'reason_ar' => mb_substr($reasonAr, 0, 500),
            'meta' => $meta,
        ]);
    }

    /**
     * Reverse any previously applied automated entries for a source stage when status is reverted.
     */
    public function reverseAppliedEntries(PointSourceType $sourceType, int $sourceId, ?string $stage = null): int
    {
        $query = PerformancePointEntry::query()
            ->where('source_type', $sourceType->value)
            ->where('source_id', $sourceId)
            ->where('status', PointEntryStatus::APPLIED->value);

        if ($stage !== null) {
            $query->where('stage', $stage);
        }

        return $query->update([
            'status' => PointEntryStatus::REVERSED->value,
            'updated_at' => now(),
        ]);
    }

    /**
     * Allow a manager to waive an automated deduction with an audited reason.
     */
    public function waiveEntry(PerformancePointEntry $entry, User $actor, string $reason): PerformancePointEntry
    {
        if ($entry->status === PointEntryStatus::WAIVED) {
            return $entry;
        }

        $entry->update([
            'status' => PointEntryStatus::WAIVED->value,
            'waived_by' => $actor->id,
            'waived_reason' => mb_substr(trim($reason), 0, 500),
            'waived_at' => now(),
        ]);

        return $entry->fresh(['user:id,name', 'waivedBy:id,name']);
    }

    /**
     * Add an explicit manual bonus or deduction entry by management.
     */
    public function recordManualAdjustment(
        User $targetUser,
        User $actor,
        int $points,
        string $reasonAr,
        ?Carbon $workDate = null
    ): PerformancePointEntry {
        $date = $workDate ?? Carbon::today();

        return PerformancePointEntry::create([
            'user_id' => $targetUser->id,
            'rule_id' => null,
            'rule_code' => $points >= 0 ? 'manual_bonus' : 'manual_penalty',
            'idempotency_key' => 'manual:' . $targetUser->id . ':' . uniqid('', true),
            'source_type' => PointSourceType::MANUAL->value,
            'source_id' => null,
            'stage' => 'manual',
            'points' => $points,
            'status' => PointEntryStatus::APPLIED->value,
            'work_date' => $date->toDateString(),
            'reason_ar' => mb_substr(trim($reasonAr), 0, 500),
            'created_by' => $actor->id,
        ]);
    }

    /**
     * @return array{0: string, 1: bool, 2: int}
     */
    private function resolveTimelinessRuleCode(string $prefix, int $diffMinutes, Collection $rules): array
    {
        if ($prefix === 'plan_stage') {
            $planOnTime = $rules->get('plan_stage_on_time');
            $grace = $planOnTime ? (int) $planOnTime->grace_minutes : 60;
            if ($diffMinutes <= $grace) {
                return ['plan_stage_on_time', true, $grace];
            }
            return ['plan_stage_late', false, $grace];
        }

        $earlyThreshold = (int) config('performance.early_threshold_minutes', 60);
        $onTimeRule = $rules->get('delivery_on_time');
        $grace = $onTimeRule ? (int) $onTimeRule->grace_minutes : (int) config('performance.default_grace_minutes', 30);

        if ($diffMinutes <= -$earlyThreshold && $rules->has('delivery_early')) {
            return ['delivery_early', true, $grace];
        }

        if ($diffMinutes <= $grace) {
            return ['delivery_on_time', true, $grace];
        }

        $minorMax = $rules->get('delivery_late_minor')?->max_delay_minutes
            ?? (int) config('performance.minor_late_max_minutes', 240);
        if ($diffMinutes <= $minorMax && $rules->has('delivery_late_minor')) {
            return ['delivery_late_minor', false, $grace];
        }

        $moderateMax = $rules->get('delivery_late_moderate')?->max_delay_minutes
            ?? (int) config('performance.moderate_late_max_minutes', 1440);
        if ($diffMinutes <= $moderateMax && $rules->has('delivery_late_moderate')) {
            return ['delivery_late_moderate', false, $grace];
        }

        return ['delivery_late_severe', false, $grace];
    }

    private function upsertIdempotentEntry(array $payload): PerformancePointEntry
    {
        return DB::transaction(function () use ($payload) {
            $baseKey = $payload['idempotency_key'];

            // Respect any existing waived record or identical applied record for this idempotency stream.
            $existingActive = PerformancePointEntry::query()
                ->where('source_type', $payload['source_type'])
                ->where('source_id', $payload['source_id'])
                ->where('stage', $payload['stage'])
                ->where(function ($q) use ($baseKey) {
                    $q->where('idempotency_key', $baseKey)
                        ->orWhere('idempotency_key', 'like', $baseKey . ':v%');
                })
                ->whereIn('status', [PointEntryStatus::WAIVED->value, PointEntryStatus::APPLIED->value])
                ->orderByDesc('id')
                ->first();

            if ($existingActive) {
                if ($existingActive->status === PointEntryStatus::WAIVED) {
                    return $existingActive;
                }

                $sameOutcome = (int) $existingActive->user_id === (int) $payload['user_id']
                    && $existingActive->rule_code === $payload['rule_code']
                    && (int) $existingActive->points === (int) $payload['points']
                    && (int) $existingActive->delay_minutes === (int) $payload['delay_minutes']
                    && (bool) $existingActive->is_displaced_snapshot === (bool) $payload['is_displaced_snapshot'];

                if ($sameOutcome) {
                    return $existingActive;
                }

                // Outcome changed (for example, workload shifting pushed the deadline fairly): reverse old entry cleanly.
                $existingActive->update(['status' => PointEntryStatus::REVERSED->value]);
            }

            $key = $this->nextAvailableIdempotencyKey($baseKey);

            return PerformancePointEntry::create(array_merge($payload, [
                'idempotency_key' => $key,
                'status' => PointEntryStatus::APPLIED->value,
            ]));
        });
    }

    private function nextAvailableIdempotencyKey(string $baseKey): string
    {
        if (!PerformancePointEntry::where('idempotency_key', $baseKey)->exists()) {
            return $baseKey;
        }

        $version = 2;
        while (PerformancePointEntry::where('idempotency_key', "{$baseKey}:v{$version}")->exists()) {
            $version++;
        }

        return "{$baseKey}:v{$version}";
    }

    private function buildTimelinessReason(
        string $itemLabel,
        string $ruleNameAr,
        int $diffMinutes,
        bool $isDisplaced,
        ?string $shiftNotes
    ): string {
        $parts = ["{$ruleNameAr} — {$itemLabel}"];

        if ($diffMinutes > 0) {
            $parts[] = $this->formatDelayText($diffMinutes, 'تأخير') . ' عمل';
        } elseif ($diffMinutes < 0) {
            $parts[] = $this->formatDelayText(abs($diffMinutes), 'تقديم') . ' عمل';
        }

        if ($isDisplaced) {
            $parts[] = $shiftNotes
                ? "(مراعًى فيه التشفيت: {$shiftNotes})"
                : '(تم اعتماد الموعد العادل بعد التشفيت)';
        }

        return mb_substr(implode(' | ', $parts), 0, 500);
    }

    private function formatDelayText(int $minutes, string $label): string
    {
        if ($minutes < 60) {
            return "{$label} {$minutes} دقيقة";
        }

        $hours = intdiv($minutes, 60);
        $rem = $minutes % 60;
        if ($hours < 24) {
            return $rem > 0 ? "{$label} {$hours} س {$rem} د" : "{$label} {$hours} ساعة";
        }

        $days = intdiv($hours, 24);
        $remHours = $hours % 24;
        return $remHours > 0 ? "{$label} {$days} يوم و {$remHours} س" : "{$label} {$days} يوم";
    }

    /**
     * @return Collection<string, PerformancePointRule>
     */
    private function getActiveRules(): Collection
    {
        $rules = PerformancePointRule::active()->orderBy('sort_order')->get()->keyBy('code');

        if ($rules->isEmpty()) {
            (new PerformanceRuleSeeder())->run();
            $rules = PerformancePointRule::active()->orderBy('sort_order')->get()->keyBy('code');
        }

        return $rules;
    }
}
