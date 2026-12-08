<?php

namespace App\Modules\Performance\Services;

use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\Task;
use App\Models\User;
use App\Modules\Performance\Enums\PointSourceType;
use App\Modules\QuickTasks\Models\QuickTask;
use Carbon\Carbon;

class WorkItemPerformanceService
{
    public function __construct(
        protected EffectiveDeadlineResolver $deadlineResolver,
        protected PointEvaluationEngine $engine
    ) {}

    public function evaluatePlanPost(PlanPost $post, array $changedAttributes = []): void
    {
        if (!$post->designer_id) {
            return;
        }

        $designer = $post->relationLoaded('designer') ? $post->designer : User::find($post->designer_id);
        if (!$designer || $designer->isManager()) {
            return;
        }

        $label = 'منشور: ' . ($post->post_type ?: "#{$post->id}");

        // 1. Delivery timeliness evaluation
        if ($post->delivered_at !== null) {
            $rawDeadline = $post->deadline
                ? Carbon::parse($post->deadline)
                : ($post->target_date ? Carbon::parse($post->target_date)->endOfDay() : null);

            $resolved = $this->deadlineResolver->resolve(
                rawDeadline: $rawDeadline,
                originalDeadline: $post->original_deadline ? Carbon::parse($post->original_deadline) : null,
                sourceType: PointSourceType::PLAN_POST->value,
                sourceId: $post->id,
                user: $designer,
                isDisplacedFlag: (bool) $post->is_displaced,
                displacedReason: $post->displaced_reason
            );

            $this->engine->evaluateTimeliness(
                user: $designer,
                sourceType: PointSourceType::PLAN_POST,
                sourceId: $post->id,
                stage: 'delivery',
                resolved: $resolved,
                completedAt: Carbon::parse($post->delivered_at),
                itemLabel: $label,
                options: [
                    'rule_prefix' => 'delivery',
                    'is_urgent' => (bool) $post->is_urgent,
                    'meta' => ['content_plan_id' => $post->content_plan_id],
                ]
            );
        } elseif (in_array('delivered_at', $changedAttributes, true)) {
            $this->engine->reverseAppliedEntries(PointSourceType::PLAN_POST, $post->id, 'delivery');
            $this->engine->reverseAppliedEntries(PointSourceType::PLAN_POST, $post->id, 'delivery_urgent_bonus');
        }

        // 2. Clean approval quality bonus (awarded once when approved cleanly without prior rejection)
        $approvedCleanly = ($post->department_approved_at !== null || $post->manager_approved_at !== null)
            && empty($post->rejection_history)
            && empty($post->manager_rejection_history);

        if (
            $approvedCleanly
            && (in_array('department_approved_at', $changedAttributes, true) || in_array('manager_approved_at', $changedAttributes, true))
        ) {
            $approvedAt = Carbon::parse($post->manager_approved_at ?? $post->department_approved_at);
            $this->engine->recordRuleEvent(
                user: $designer,
                sourceType: PointSourceType::PLAN_POST,
                sourceId: $post->id,
                stage: 'clean_approval',
                ruleCode: 'post_clean_approval',
                idempotencyKey: "plan_post:{$post->id}:clean_approval",
                workDate: $approvedAt,
                reasonAr: "اعتماد نظيف بدون ملاحظات رفض — {$label}",
                meta: ['content_plan_id' => $post->content_plan_id]
            );
        }

        // 3. Rejection penalty per recorded department/manager rejection event
        if (in_array('review_status', $changedAttributes, true) && $post->review_status === 'rejected') {
            $this->engine->reverseAppliedEntries(PointSourceType::PLAN_POST, $post->id, 'clean_approval');
            $count = max(1, count((array) ($post->rejection_history ?? [])));
            $this->engine->recordRuleEvent(
                user: $designer,
                sourceType: PointSourceType::PLAN_POST,
                sourceId: $post->id,
                stage: "rejection_dept_{$count}",
                ruleCode: 'post_rejection_penalty',
                idempotencyKey: "plan_post:{$post->id}:rejection:dept_{$count}",
                workDate: now(),
                reasonAr: "رفض جودة من مراجع القسم (المرة #{$count}) — {$label}",
                meta: ['content_plan_id' => $post->content_plan_id, 'level' => 'department']
            );
        }

        if (in_array('manager_review_status', $changedAttributes, true) && $post->manager_review_status === 'rejected') {
            $this->engine->reverseAppliedEntries(PointSourceType::PLAN_POST, $post->id, 'clean_approval');
            $count = max(1, count((array) ($post->manager_rejection_history ?? [])));
            $this->engine->recordRuleEvent(
                user: $designer,
                sourceType: PointSourceType::PLAN_POST,
                sourceId: $post->id,
                stage: "rejection_mgr_{$count}",
                ruleCode: 'post_rejection_penalty',
                idempotencyKey: "plan_post:{$post->id}:rejection:mgr_{$count}",
                workDate: now(),
                reasonAr: "رفض جودة من المدير (المرة #{$count}) — {$label}",
                meta: ['content_plan_id' => $post->content_plan_id, 'level' => 'manager']
            );
        }
    }

    public function evaluateTask(Task $task, array $changedAttributes = []): void
    {
        if ($task->status !== 'completed') {
            if (in_array('status', $changedAttributes, true)) {
                $this->engine->reverseAppliedEntries(PointSourceType::TASK, $task->id);
            }
            return;
        }

        if (!$task->assigned_to || !$task->due_date) {
            return;
        }

        $assignee = $task->relationLoaded('assignee') ? $task->assignee : User::find($task->assigned_to);
        if (!$assignee || $assignee->isManager()) {
            return;
        }

        $completedAt = $task->completed_at ? Carbon::parse($task->completed_at) : now();
        $resolved = $this->deadlineResolver->resolve(
            rawDeadline: Carbon::parse($task->due_date),
            originalDeadline: $task->original_due_date ? Carbon::parse($task->original_due_date) : null,
            sourceType: PointSourceType::TASK->value,
            sourceId: $task->id,
            user: $assignee,
            isDisplacedFlag: (bool) $task->is_displaced,
            displacedReason: $task->displaced_reason
        );

        $this->engine->evaluateTimeliness(
            user: $assignee,
            sourceType: PointSourceType::TASK,
            sourceId: $task->id,
            stage: 'completion',
            resolved: $resolved,
            completedAt: $completedAt,
            itemLabel: 'مهمة: ' . ($task->title ?: "#{$task->id}"),
            options: [
                'rule_prefix' => 'delivery',
                'is_urgent' => (bool) $task->is_urgent,
                'meta' => ['project_id' => $task->project_id],
            ]
        );
    }

    public function evaluateQuickTask(QuickTask $quickTask, array $changedAttributes = []): void
    {
        if ($quickTask->status !== 'completed') {
            if (in_array('status', $changedAttributes, true)) {
                $this->engine->reverseAppliedEntries(PointSourceType::QUICK_TASK, $quickTask->id);
            }
            return;
        }

        if (!$quickTask->assigned_to || !$quickTask->deadline) {
            return;
        }

        $assignee = $quickTask->relationLoaded('assignee') ? $quickTask->assignee : User::find($quickTask->assigned_to);
        if (!$assignee || $assignee->isManager()) {
            return;
        }

        $completedAt = $quickTask->completed_at ? Carbon::parse($quickTask->completed_at) : now();
        $resolved = $this->deadlineResolver->resolve(
            rawDeadline: Carbon::parse($quickTask->deadline),
            originalDeadline: $quickTask->original_deadline ? Carbon::parse($quickTask->original_deadline) : null,
            sourceType: PointSourceType::QUICK_TASK->value,
            sourceId: $quickTask->id,
            user: $assignee,
            isDisplacedFlag: (bool) $quickTask->is_displaced,
            displacedReason: $quickTask->displaced_reason
        );

        $this->engine->evaluateTimeliness(
            user: $assignee,
            sourceType: PointSourceType::QUICK_TASK,
            sourceId: $quickTask->id,
            stage: 'completion',
            resolved: $resolved,
            completedAt: $completedAt,
            itemLabel: 'مهمة سريعة: ' . ($quickTask->title ?: "#{$quickTask->id}"),
            options: [
                'rule_prefix' => 'delivery',
                'is_urgent' => (bool) $quickTask->is_urgent,
            ]
        );
    }

    public function evaluateContentPlan(ContentPlan $plan, array $changedAttributes = []): void
    {
        $stages = [
            'initial_delivery' => [
                'planned_field' => 'planned_initial_delivery_date',
                'actual_field' => 'actual_initial_delivery_date',
                'task_role' => 'responsible',
                'label' => 'تسليم ابتدائي للخطة',
            ],
            'review' => [
                'planned_field' => 'planned_review_date',
                'actual_field' => 'actual_review_date',
                'task_role' => 'reviewer',
                'label' => 'مراجعة خطة المحتوى',
            ],
            'final_delivery' => [
                'planned_field' => 'planned_delivery_date',
                'actual_field' => 'actual_delivery_date',
                'task_role' => 'responsible',
                'label' => 'تسليم نهائي للخطة',
            ],
        ];

        foreach ($stages as $stageKey => $cfg) {
            $plannedAttr = $cfg['planned_field'];
            $actualAttr = $cfg['actual_field'];

            if (
                !in_array($plannedAttr, $changedAttributes, true)
                && !in_array($actualAttr, $changedAttributes, true)
            ) {
                continue;
            }

            if (!$plan->{$plannedAttr} || !$plan->{$actualAttr}) {
                continue;
            }

            $plannedDeadline = $this->normalizePlanDeadline($plan->{$plannedAttr});
            $completedAt = Carbon::parse($plan->{$actualAttr});
            $users = $plan->users()->wherePivot('task_role', $cfg['task_role'])->get();

            foreach ($users as $member) {
                if ($member->isManager()) {
                    continue;
                }
                $resolved = $this->deadlineResolver->resolve(
                    rawDeadline: $plannedDeadline,
                    originalDeadline: null,
                    sourceType: PointSourceType::CONTENT_PLAN->value,
                    sourceId: $plan->id,
                    user: $member
                );

                $this->engine->evaluateTimeliness(
                    user: $member,
                    sourceType: PointSourceType::CONTENT_PLAN,
                    sourceId: $plan->id,
                    stage: $stageKey,
                    resolved: $resolved,
                    completedAt: $completedAt,
                    itemLabel: "{$cfg['label']}: " . ($plan->name ?: "#{$plan->id}"),
                    options: [
                        'rule_prefix' => 'plan_stage',
                        'idempotency_key' => "content_plan:{$plan->id}:{$stageKey}:u{$member->id}",
                        'meta' => ['client_id' => $plan->client_id, 'task_role' => $cfg['task_role']],
                    ]
                );
            }
        }
    }

    /**
     * Date-only plan targets stored at midnight (00:00:00) extend to end-of-day (23:59:59).
     */
    private function normalizePlanDeadline($dateValue): Carbon
    {
        $dt = Carbon::parse($dateValue);
        if ($dt->format('H:i:s') === '00:00:00') {
            return $dt->endOfDay();
        }
        return $dt;
    }
}
