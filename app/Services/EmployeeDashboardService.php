<?php

namespace App\Services;

use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\Task;
use App\Models\User;
use App\Modules\QuickTasks\Models\QuickTask;
use Carbon\Carbon;
use Carbon\CarbonInterface;

class EmployeeDashboardService
{
    /**
     * Build accurate employee dashboard statistics, deadline-based monthly KPIs,
     * separated reviewer queue metrics, and upcoming priorities.
     *
     * @return array<string, mixed>
     */
    public function buildForUser(User $user, ?CarbonInterface $now = null): array
    {
        $now = $now ? Carbon::parse($now) : Carbon::now();
        $startOfMonth = $now->copy()->startOfMonth();
        $endOfMonth = $now->copy()->endOfMonth();

        $taskMetrics = $this->computeTaskMetrics($user->id, $now, $startOfMonth, $endOfMonth);
        $postMetrics = $this->computePostExecutionMetrics($user->id, $now, $startOfMonth, $endOfMonth);
        $quickTaskMetrics = $this->computeQuickTaskMetrics($user->id, $now, $startOfMonth, $endOfMonth);
        $reviewQueue = $this->computeReviewQueueMetrics($user->id, $now);

        return [
            'stats' => [
                'tasks' => $taskMetrics['stats'],
                'posts' => $postMetrics['stats'],
                'quick_tasks' => $quickTaskMetrics['stats'],
                'review_queue' => [
                    'pending' => $reviewQueue['pending'],
                    'overdue' => $reviewQueue['overdue'],
                ],
                'total_plans' => $this->countParticipantPlans($user->id),
            ],
            'kpi' => [
                'tasks' => $taskMetrics['kpi'],
                'posts' => $postMetrics['kpi'],
                'quick_tasks' => $quickTaskMetrics['kpi'],
            ],
            'shortcomings' => $this->buildShortcomingsSummary($user->id, $now),
            'review_queue' => $reviewQueue,
            'priorities' => [
                'upcoming_tasks' => $this->getUpcomingTasks($user->id, $now),
                'upcoming_posts' => $this->getUpcomingPosts($user->id, $now),
                'upcoming_quick_tasks' => $this->getUpcomingQuickTasks($user->id, $now),
            ],
        ];
    }

    /**
     * @return array{stats: array<string, int>, kpi: array<string, int>}
     */
    private function computeTaskMetrics(int $userId, Carbon $now, Carbon $startOfMonth, Carbon $endOfMonth): array
    {
        $all = Task::whereProjectActive()
            ->where('assigned_to', $userId)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN status != 'completed' THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN status != 'completed' AND due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END) as overdue", [$now])
            ->first();

        $month = Task::whereProjectActive()
            ->where('assigned_to', $userId)
            ->where(function ($q) use ($startOfMonth, $endOfMonth) {
                $q->whereBetween('due_date', [$startOfMonth, $endOfMonth])
                    ->orWhere(function ($sub) use ($startOfMonth, $endOfMonth) {
                        $sub->whereNull('due_date')->whereBetween('created_at', [$startOfMonth, $endOfMonth]);
                    });
            })
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN status != 'completed' AND due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END) as overdue", [$now])
            ->first();

        $monthTotal = (int) ($month->total ?? 0);
        $monthCompleted = (int) ($month->completed ?? 0);

        return [
            'stats' => [
                'total' => (int) ($all->total ?? 0),
                'completed' => (int) ($all->completed ?? 0),
                'pending' => (int) ($all->pending ?? 0),
                'overdue' => (int) ($all->overdue ?? 0),
            ],
            'kpi' => [
                'completion_rate' => $this->percentage($monthCompleted, $monthTotal),
                'total_this_month' => $monthTotal,
                'completed_this_month' => $monthCompleted,
                'overdue_this_month' => (int) ($month->overdue ?? 0),
            ],
        ];
    }

    /**
     * Designer-only post execution metrics:
     * rejected posts are excluded from completed and counted explicitly alongside delivered_late.
     *
     * @return array{stats: array<string, int>, kpi: array<string, int>}
     */
    private function computePostExecutionMetrics(int $userId, Carbon $now, Carbon $startOfMonth, Carbon $endOfMonth): array
    {
        $notRejectedExpr = "(COALESCE(review_status, '') != 'مرفوض' AND COALESCE(manager_review_status, '') != 'مرفوض')";
        $rejectedExpr = "(review_status = 'مرفوض' OR manager_review_status = 'مرفوض')";

        $all = PlanPost::operationalActive()
            ->where('designer_id', $userId)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN delivered_at IS NOT NULL AND {$notRejectedExpr} THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN {$rejectedExpr} THEN 1 ELSE 0 END) as rejected")
            ->selectRaw("SUM(CASE WHEN delivered_at IS NULL AND {$notRejectedExpr} THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN deadline IS NOT NULL AND deadline < ? AND (delivered_at IS NULL OR {$rejectedExpr}) THEN 1 ELSE 0 END) as overdue", [$now])
            ->selectRaw('SUM(CASE WHEN delivered_at IS NOT NULL AND deadline IS NOT NULL AND delivered_at > deadline THEN 1 ELSE 0 END) as delivered_late')
            ->first();

        $month = PlanPost::operationalActive()
            ->where('designer_id', $userId)
            ->where(function ($q) use ($startOfMonth, $endOfMonth) {
                $q->whereBetween('deadline', [$startOfMonth, $endOfMonth])
                    ->orWhere(function ($sub) use ($startOfMonth, $endOfMonth) {
                        $sub->whereNull('deadline')->whereBetween('created_at', [$startOfMonth, $endOfMonth]);
                    });
            })
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN delivered_at IS NOT NULL AND {$notRejectedExpr} THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN {$rejectedExpr} THEN 1 ELSE 0 END) as rejected")
            ->selectRaw('SUM(CASE WHEN delivered_at IS NOT NULL AND (deadline IS NULL OR delivered_at <= deadline) THEN 1 ELSE 0 END) as on_time_delivered')
            ->selectRaw('SUM(CASE WHEN delivered_at IS NOT NULL THEN 1 ELSE 0 END) as total_delivered')
            ->selectRaw('SUM(CASE WHEN delivered_at IS NOT NULL AND deadline IS NOT NULL AND delivered_at > deadline THEN 1 ELSE 0 END) as delivered_late')
            ->selectRaw("SUM(CASE WHEN deadline IS NOT NULL AND deadline < ? AND (delivered_at IS NULL OR {$rejectedExpr}) THEN 1 ELSE 0 END) as overdue", [$now])
            ->first();

        $monthTotal = (int) ($month->total ?? 0);
        $monthCompleted = (int) ($month->completed ?? 0);
        $monthTotalDelivered = (int) ($month->total_delivered ?? 0);
        $monthOnTimeDelivered = (int) ($month->on_time_delivered ?? 0);

        return [
            'stats' => [
                'total' => (int) ($all->total ?? 0),
                'completed' => (int) ($all->completed ?? 0),
                'pending' => (int) ($all->pending ?? 0),
                'overdue' => (int) ($all->overdue ?? 0),
                'rejected' => (int) ($all->rejected ?? 0),
                'delivered_late' => (int) ($all->delivered_late ?? 0),
            ],
            'kpi' => [
                'completion_rate' => $this->percentage($monthCompleted, $monthTotal),
                'total_this_month' => $monthTotal,
                'completed_this_month' => $monthCompleted,
                'rejected_this_month' => (int) ($month->rejected ?? 0),
                'delivered_late_this_month' => (int) ($month->delivered_late ?? 0),
                'overdue_this_month' => (int) ($month->overdue ?? 0),
                'on_time_rate' => $monthTotalDelivered > 0
                    ? $this->percentage($monthOnTimeDelivered, $monthTotalDelivered)
                    : 100,
            ],
        ];
    }

    /**
     * Separate reviewer workload so designer delays never inflate a reviewer's overdue score.
     *
     * @return array{pending: int, overdue: int, items: array<int, array<string, mixed>>}
     */
    private function computeReviewQueueMetrics(int $userId, Carbon $now): array
    {
        $posts = PlanPost::operationalActive()
            ->with(['plan:id,name,client_id', 'plan.client:id,name', 'designer:id,name'])
            ->where(function ($q) use ($userId) {
                $q->whereJsonContains('reviewer_ids', $userId)
                    ->orWhereJsonContains('reviewer_ids', (string) $userId);
            })
            ->where(function ($q) use ($userId) {
                $q->whereNull('designer_id')->orWhere('designer_id', '!=', $userId);
            })
            ->whereNotNull('delivered_at')
            ->whereRaw("COALESCE(review_status, 'قيد الانتظار') = 'قيد الانتظار'")
            ->orderByRaw('deadline IS NULL')
            ->orderBy('deadline', 'asc')
            ->get([
                'id',
                'content_plan_id',
                'designer_id',
                'post_type',
                'publishing_platform',
                'deadline',
                'delivered_at',
                'reviewers_statuses',
            ]);

        $pending = 0;
        $overdue = 0;
        $items = [];

        foreach ($posts as $post) {
            $statuses = is_array($post->reviewers_statuses) ? $post->reviewers_statuses : [];
            $userDecision = $statuses[$userId] ?? $statuses[(string) $userId] ?? null;
            if (in_array($userDecision, ['معتمد', 'مرفوض'], true)) {
                continue;
            }

            $pending++;
            $isOverdue = $post->deadline && Carbon::parse($post->deadline)->lt($now);
            if ($isOverdue) {
                $overdue++;
            }

            if (count($items) < 8) {
                $items[] = [
                    'id' => $post->id,
                    'content_plan_id' => $post->content_plan_id,
                    'title' => $this->formatPostTitle($post),
                    'client_name' => $post->plan?->client?->name ?? 'عميل',
                    'designer_name' => $post->designer?->name ?? 'المصمم',
                    'deadline' => $post->deadline?->format('Y-m-d H:i:s'),
                    'delivered_at' => $post->delivered_at?->format('Y-m-d H:i:s'),
                    'is_overdue' => $isOverdue,
                    'route' => "/plan-board/{$post->content_plan_id}?postId={$post->id}",
                ];
            }
        }

        return [
            'pending' => $pending,
            'overdue' => $overdue,
            'items' => $items,
        ];
    }

    /**
     * @return array{stats: array<string, int>, kpi: array<string, int>}
     */
    private function computeQuickTaskMetrics(int $userId, Carbon $now, Carbon $startOfMonth, Carbon $endOfMonth): array
    {
        $all = QuickTask::active()
            ->where('assigned_to', $userId)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected")
            ->selectRaw("SUM(CASE WHEN status NOT IN ('completed', 'rejected') THEN 1 ELSE 0 END) as pending")
            ->selectRaw("SUM(CASE WHEN status != 'completed' AND deadline IS NOT NULL AND deadline < ? THEN 1 ELSE 0 END) as overdue", [$now])
            ->first();

        $month = QuickTask::active()
            ->where('assigned_to', $userId)
            ->where(function ($q) use ($startOfMonth, $endOfMonth) {
                $q->whereBetween('deadline', [$startOfMonth, $endOfMonth])
                    ->orWhere(function ($sub) use ($startOfMonth, $endOfMonth) {
                        $sub->whereNull('deadline')->whereBetween('created_at', [$startOfMonth, $endOfMonth]);
                    });
            })
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->selectRaw("SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected")
            ->selectRaw("SUM(CASE WHEN status != 'completed' AND deadline IS NOT NULL AND deadline < ? THEN 1 ELSE 0 END) as overdue", [$now])
            ->first();

        $monthTotal = (int) ($month->total ?? 0);
        $monthCompleted = (int) ($month->completed ?? 0);

        return [
            'stats' => [
                'total' => (int) ($all->total ?? 0),
                'completed' => (int) ($all->completed ?? 0),
                'pending' => (int) ($all->pending ?? 0),
                'overdue' => (int) ($all->overdue ?? 0),
                'rejected' => (int) ($all->rejected ?? 0),
            ],
            'kpi' => [
                'completion_rate' => $this->percentage($monthCompleted, $monthTotal),
                'total_this_month' => $monthTotal,
                'completed_this_month' => $monthCompleted,
                'rejected_this_month' => (int) ($month->rejected ?? 0),
                'overdue_this_month' => (int) ($month->overdue ?? 0),
            ],
        ];
    }

    private function countParticipantPlans(int $userId): int
    {
        return ContentPlan::active()
            ->where(function ($outer) use ($userId) {
                $outer->whereHas('users', fn ($q) => $q->where('users.id', $userId))
                    ->orWhereHas('posts', function ($q) use ($userId) {
                        $q->where('designer_id', $userId)
                            ->orWhereJsonContains('reviewer_ids', $userId)
                            ->orWhereJsonContains('reviewer_ids', (string) $userId);
                    });
            })
            ->count();
    }

    /**
     * Collect all overdue and rejected action items across projects, plans, and quick tasks
     * so shortcomings are surfaced separately from upcoming work.
     *
     * @return array{total_count: int, rejected_count: int, overdue_count: int, items: array<int, array<string, mixed>>}
     */
    private function buildShortcomingsSummary(int $userId, Carbon $now): array
    {
        $allItems = [];

        $overdueTasks = Task::whereProjectActive()
            ->with('project:id,name')
            ->where('assigned_to', $userId)
            ->where('status', '!=', 'completed')
            ->whereNotNull('due_date')
            ->where('due_date', '<', $now)
            ->get(['id', 'project_id', 'title', 'status', 'due_date']);

        foreach ($overdueTasks as $task) {
            $allItems[] = $this->formatShortcomingItem(
                'task',
                'مهمة مشروع',
                $task->id,
                (string) $task->title,
                $task->project?->name ?? 'مشروع',
                $task->due_date,
                false,
                true,
                $now,
                "/projects/{$task->project_id}"
            );
        }

        $shortcomingPosts = PlanPost::operationalActive()
            ->with(['plan:id,client_id', 'plan.client:id,name'])
            ->where('designer_id', $userId)
            ->where(function ($q) use ($now) {
                $q->where('review_status', 'مرفوض')
                    ->orWhere('manager_review_status', 'مرفوض')
                    ->orWhere(function ($sub) use ($now) {
                        $sub->whereNull('delivered_at')
                            ->whereNotNull('deadline')
                            ->where('deadline', '<', $now);
                    });
            })
            ->get([
                'id',
                'content_plan_id',
                'post_type',
                'publishing_platform',
                'deadline',
                'delivered_at',
                'review_status',
                'manager_review_status',
            ]);

        foreach ($shortcomingPosts as $post) {
            $isRejected = $post->review_status === 'مرفوض' || $post->manager_review_status === 'مرفوض';
            $isOverdue = $post->deadline !== null && Carbon::parse($post->deadline)->lt($now);

            $allItems[] = $this->formatShortcomingItem(
                'post',
                'منشور خطة',
                $post->id,
                $this->formatPostTitle($post),
                $post->plan?->client?->name ?? 'عميل',
                $post->deadline,
                $isRejected,
                $isOverdue,
                $now,
                "/plan-board/{$post->content_plan_id}?postId={$post->id}"
            );
        }

        $shortcomingQuick = QuickTask::active()
            ->with('creator:id,name')
            ->where('assigned_to', $userId)
            ->where('status', '!=', 'completed')
            ->where(function ($q) use ($now) {
                $q->where('status', 'rejected')
                    ->orWhere(function ($sub) use ($now) {
                        $sub->whereNotNull('deadline')->where('deadline', '<', $now);
                    });
            })
            ->get(['id', 'created_by', 'title', 'status', 'deadline']);

        foreach ($shortcomingQuick as $qt) {
            $isRejected = $qt->status === 'rejected';
            $isOverdue = $qt->deadline !== null && Carbon::parse($qt->deadline)->lt($now);
            $title = trim((string) ($qt->title ?? '')) ?: 'توجيه صوتي سريع';

            $allItems[] = $this->formatShortcomingItem(
                'quick_task',
                'مهمة سريعة',
                $qt->id,
                $title,
                $qt->creator?->name ? "بواسطة {$qt->creator->name}" : 'المدير',
                $qt->deadline,
                $isRejected,
                $isOverdue,
                $now,
                '/quick-tasks'
            );
        }

        usort($allItems, function (array $a, array $b) {
            if ($a['sort_priority'] !== $b['sort_priority']) {
                return $a['sort_priority'] <=> $b['sort_priority'];
            }
            return strcmp((string) ($a['deadline'] ?? '9999-12-31'), (string) ($b['deadline'] ?? '9999-12-31'));
        });

        $rejectedCount = count(array_filter($allItems, static fn (array $item) => $item['is_rejected']));
        $overdueCount = count(array_filter($allItems, static fn (array $item) => $item['is_overdue']));

        return [
            'total_count' => count($allItems),
            'rejected_count' => $rejectedCount,
            'overdue_count' => $overdueCount,
            'items' => array_slice($allItems, 0, 10),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatShortcomingItem(
        string $sourceType,
        string $sourceLabel,
        int $id,
        string $title,
        string $contextName,
        mixed $deadline,
        bool $isRejected,
        bool $isOverdue,
        Carbon $now,
        string $route
    ): array {
        $deadlineCarbon = $deadline ? Carbon::parse($deadline) : null;
        $overdueHours = ($isOverdue && $deadlineCarbon)
            ? max(1, (int) $deadlineCarbon->diffInHours($now))
            : 0;

        $reasonCode = match (true) {
            $isRejected && $isOverdue => 'rejected_and_overdue',
            $isRejected => 'rejected',
            default => 'overdue',
        };

        $reasonLabel = match ($reasonCode) {
            'rejected_and_overdue' => 'مرفوض ومتأخر عن الموعد',
            'rejected' => 'مرفوض ويحتاج تعديل',
            default => 'متأخر عن الموعد',
        };

        $sortPriority = match ($reasonCode) {
            'rejected_and_overdue' => 0,
            'rejected' => 1,
            default => 2,
        };

        return [
            'uid' => "{$sourceType}-{$id}",
            'source_type' => $sourceType,
            'source_label' => $sourceLabel,
            'id' => $id,
            'title' => $title,
            'context_name' => $contextName,
            'deadline' => $deadlineCarbon?->format('Y-m-d H:i:s'),
            'is_rejected' => $isRejected,
            'is_overdue' => $isOverdue,
            'overdue_hours' => $overdueHours,
            'reason_code' => $reasonCode,
            'reason_label' => $reasonLabel,
            'sort_priority' => $sortPriority,
            'route' => $route,
        ];
    }

    private function getUpcomingTasks(int $userId, Carbon $now)
    {
        return Task::whereProjectActive()
            ->select(['id', 'project_id', 'title', 'status', 'due_date', 'created_at'])
            ->with('project:id,name')
            ->where('assigned_to', $userId)
            ->where('status', '!=', 'completed')
            ->whereNotNull('due_date')
            ->where('due_date', '>=', $now)
            ->orderBy('due_date', 'asc')
            ->take(5)
            ->get()
            ->each(fn ($task) => $task->project?->makeHidden('progress'));
    }

    private function getUpcomingPosts(int $userId, Carbon $now)
    {
        return PlanPost::operationalActive()
            ->select(['id', 'content_plan_id', 'post_type', 'publishing_platform', 'detailed_idea', 'deadline', 'created_at'])
            ->with(['plan:id,client_id', 'plan.client:id,name'])
            ->where('designer_id', $userId)
            ->whereNull('delivered_at')
            ->whereRaw("COALESCE(review_status, '') != 'مرفوض'")
            ->whereRaw("COALESCE(manager_review_status, '') != 'مرفوض'")
            ->whereNotNull('deadline')
            ->where('deadline', '>=', $now)
            ->orderBy('deadline', 'asc')
            ->take(5)
            ->get()
            ->each(fn ($post) => $post->plan?->client?->makeHidden('logo_url'));
    }

    private function getUpcomingQuickTasks(int $userId, Carbon $now)
    {
        return QuickTask::active()
            ->select(['id', 'created_by', 'title', 'status', 'deadline', 'created_at'])
            ->with('creator:id,name')
            ->where('assigned_to', $userId)
            ->whereNotIn('status', ['completed', 'rejected'])
            ->whereNotNull('deadline')
            ->where('deadline', '>=', $now)
            ->orderBy('deadline', 'asc')
            ->take(5)
            ->get();
    }

    private function formatPostTitle(PlanPost $post): string
    {
        $raw = $post->publishing_platform;
        if (is_string($raw)) {
            $trimmed = trim($raw);
            $decoded = str_starts_with($trimmed, '[') ? json_decode($trimmed, true) : null;
            $raw = is_array($decoded) ? $decoded : $trimmed;
        }

        $platforms = is_array($raw)
            ? implode('، ', array_filter(array_map(static fn ($item) => trim((string) $item), $raw)))
            : trim((string) ($raw ?? ''));

        $type = trim((string) ($post->post_type ?: 'منشور'));

        return $platforms !== '' ? "{$type} — {$platforms}" : $type;
    }

    private function percentage(int $part, int $total): int
    {
        return $total > 0 ? (int) round(($part / $total) * 100) : 0;
    }
}
