<?php

namespace App\Modules\Performance\Observers;

use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\Task;
use App\Models\TaskWorkloadAllocation;
use App\Modules\Performance\Services\WorkItemPerformanceService;
use App\Modules\QuickTasks\Models\QuickTask;

class PerformanceTrackingObserver
{
    public static function register(): void
    {
        Task::saving(function (Task $task): void {
            if ($task->status === 'completed' && $task->completed_at === null) {
                $task->completed_at = now();
            } elseif ($task->isDirty('status') && $task->status !== 'completed') {
                $task->completed_at = null;
            }
        });

        Task::saved(function (Task $task): void {
            $relevant = ['status', 'completed_at', 'due_date', 'assigned_to', 'is_displaced', 'is_urgent'];
            if (!$task->wasRecentlyCreated && !$task->wasChanged($relevant)) {
                return;
            }
            $changed = $task->wasRecentlyCreated ? $relevant : array_keys($task->getChanges());
            self::safeRun(fn () => app(WorkItemPerformanceService::class)->evaluateTask($task, $changed));
        });

        QuickTask::saving(function (QuickTask $quickTask): void {
            if ($quickTask->status === 'completed' && $quickTask->completed_at === null) {
                $quickTask->completed_at = now();
            } elseif ($quickTask->isDirty('status') && $quickTask->status !== 'completed') {
                $quickTask->completed_at = null;
            }
        });

        QuickTask::saved(function (QuickTask $quickTask): void {
            $relevant = ['status', 'completed_at', 'deadline', 'assigned_to', 'is_displaced', 'is_urgent'];
            if (!$quickTask->wasRecentlyCreated && !$quickTask->wasChanged($relevant)) {
                return;
            }
            $changed = $quickTask->wasRecentlyCreated ? $relevant : array_keys($quickTask->getChanges());
            self::safeRun(fn () => app(WorkItemPerformanceService::class)->evaluateQuickTask($quickTask, $changed));
        });

        PlanPost::saved(function (PlanPost $post): void {
            $relevant = [
                'delivered_at',
                'deadline',
                'designer_id',
                'is_displaced',
                'is_urgent',
                'department_approved_at',
                'manager_approved_at',
                'review_status',
                'manager_review_status',
            ];
            if (!$post->wasRecentlyCreated && !$post->wasChanged($relevant)) {
                return;
            }
            $changed = $post->wasRecentlyCreated ? $relevant : array_keys($post->getChanges());
            self::safeRun(fn () => app(WorkItemPerformanceService::class)->evaluatePlanPost($post, $changed));
        });

        ContentPlan::saved(function (ContentPlan $plan): void {
            $relevant = [
                'planned_initial_delivery_date',
                'actual_initial_delivery_date',
                'planned_review_date',
                'actual_review_date',
                'planned_delivery_date',
                'actual_delivery_date',
            ];
            if (!$plan->wasRecentlyCreated && !$plan->wasChanged($relevant)) {
                return;
            }
            $changed = $plan->wasRecentlyCreated ? $relevant : array_keys($plan->getChanges());
            self::safeRun(fn () => app(WorkItemPerformanceService::class)->evaluateContentPlan($plan, $changed));
        });

        TaskWorkloadAllocation::saved(fn (TaskWorkloadAllocation $alloc) => self::reevaluateAllocationSource($alloc));
        TaskWorkloadAllocation::deleted(fn (TaskWorkloadAllocation $alloc) => self::reevaluateAllocationSource($alloc));
    }

    private static function reevaluateAllocationSource(TaskWorkloadAllocation $alloc): void
    {
        if (!$alloc->is_shifted) {
            return;
        }

        self::safeRun(function () use ($alloc): void {
            $service = app(WorkItemPerformanceService::class);
            switch ($alloc->allocatable_type) {
                case 'task':
                    $task = Task::find($alloc->allocatable_id);
                    if ($task && $task->status === 'completed') {
                        $service->evaluateTask($task, ['due_date']);
                    }
                    break;
                case 'quick_task':
                    $qt = QuickTask::find($alloc->allocatable_id);
                    if ($qt && $qt->status === 'completed') {
                        $service->evaluateQuickTask($qt, ['deadline']);
                    }
                    break;
                case 'plan_post':
                    $post = PlanPost::find($alloc->allocatable_id);
                    if ($post && $post->delivered_at !== null) {
                        $service->evaluatePlanPost($post, ['deadline']);
                    }
                    break;
            }
        });
    }

    private static function safeRun(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
