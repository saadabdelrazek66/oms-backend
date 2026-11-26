<?php

namespace App\Modules\Archive\Services;

use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\Project;
use App\Modules\Archive\Models\ArchiveFolder;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class AutoArchiveService
{
    public function __construct(
        private ArchiveLifecycleService $lifecycleService
    ) {}

    /**
     * Evaluate and optionally archive eligible expired/completed items across the 4 modules.
     */
    public function run(bool $dryRun = false, bool $force = false, ?int $triggeredByUserId = null): array
    {
        $settings = SettingService::getAll();
        $enabled = (bool) ($settings['auto_archive_enabled'] ?? true);
        $requireCompleted = (bool) ($settings['auto_archive_require_completed'] ?? true);

        if (!$enabled && !$force) {
            return [
                'enabled' => false,
                'skipped' => true,
                'dry_run' => $dryRun,
                'require_completed' => $requireCompleted,
                'counts' => [
                    'projects' => 0,
                    'content_plans' => 0,
                    'plan_posts' => 0,
                    'quick_tasks' => 0,
                ],
                'cleaned_allocations' => 0,
                'total' => 0,
                'samples' => [],
            ];
        }

        ArchiveFolder::ensureSystemFolders();
        $rootFolders = ArchiveFolder::where('is_system', true)
            ->whereNull('parent_id')
            ->pluck('id', 'module_key')
            ->all();

        $moduleConfigs = [
            'projects' => [
                'days' => max(0, (int) ($settings['auto_archive_projects_days'] ?? 14)),
                'reason' => 'أرشفة تلقائية: انتهاء المهلة الزمنية للمشروع',
                'query' => fn (Carbon $cutoff) => $this->eligibleProjectsQuery($cutoff, $requireCompleted),
                'title' => fn (Project $p) => $p->name,
            ],
            'content_plans' => [
                'days' => max(0, (int) ($settings['auto_archive_plans_days'] ?? 14)),
                'reason' => 'أرشفة تلقائية: انتهاء فترة خطة المحتوى',
                'query' => fn (Carbon $cutoff) => $this->eligibleContentPlansQuery($cutoff, $requireCompleted),
                'title' => fn (ContentPlan $p) => $p->name ?: "خطة #{$p->id}",
            ],
            'plan_posts' => [
                'days' => max(0, (int) ($settings['auto_archive_posts_days'] ?? 14)),
                'reason' => 'أرشفة تلقائية: مرور مهلة تاريخ نشر المنشور',
                'query' => fn (Carbon $cutoff) => $this->eligiblePlanPostsQuery($cutoff, $requireCompleted),
                'title' => fn (PlanPost $p) => $p->objective ?: ($p->post_type ? "{$p->post_type} #{$p->id}" : "منشور #{$p->id}"),
            ],
            'quick_tasks' => [
                'days' => max(0, (int) ($settings['auto_archive_quick_tasks_days'] ?? 7)),
                'reason' => 'أرشفة تلقائية: انتهاء مهلة المهمة السريعة',
                'query' => fn (Carbon $cutoff) => $this->eligibleQuickTasksQuery($cutoff, $requireCompleted),
                'title' => fn (QuickTask $q) => $q->title ?: "مهمة سريعة #{$q->id}",
            ],
        ];

        $counts = [];
        $samples = [];
        $cleanedAllocations = 0;
        $total = 0;

        foreach ($moduleConfigs as $moduleKey => $config) {
            $cutoff = $this->resolveCutoff($config['days']);
            /** @var Builder $query */
            $query = ($config['query'])($cutoff);
            $items = $query->get();

            $counts[$moduleKey] = $items->count();
            $total += $items->count();

            $samples[$moduleKey] = $items->take(5)->map(fn (Model $item) => [
                'id' => $item->id,
                'title' => ($config['title'])($item),
            ])->values()->all();

            if ($dryRun || $items->isEmpty()) {
                continue;
            }

            $folderId = $rootFolders[$moduleKey] ?? null;
            $reason = $config['reason'] . " (بعد {$config['days']} يوم)";

            foreach ($items as $item) {
                $res = $this->lifecycleService->archive(
                    $item,
                    $triggeredByUserId,
                    $reason,
                    $folderId,
                    true
                );
                $cleanedAllocations += (int) ($res['cleaned_allocations'] ?? 0);
            }
        }

        if (!$dryRun && $total > 0) {
            Log::info('AutoArchiveService executed', [
                'counts' => $counts,
                'total' => $total,
                'cleaned_allocations' => $cleanedAllocations,
                'require_completed' => $requireCompleted,
            ]);

            if ($triggeredByUserId || auth()->check()) {
                activity('Archive')
                    ->causedBy($triggeredByUserId ? \App\Models\User::find($triggeredByUserId) : auth()->user())
                    ->log("تنفيذ الأرشفة التلقائية: تم أرشفة {$total} عنصر (مشاريع: {$counts['projects']}، خطط: {$counts['content_plans']}، منشورات: {$counts['plan_posts']}، مهام سريعة: {$counts['quick_tasks']}).");
            } else {
                activity('Archive')
                    ->log("الأرشفة التلقائية المجدولة: تم أرشفة {$total} عنصر (مشاريع: {$counts['projects']}، خطط: {$counts['content_plans']}، منشورات: {$counts['plan_posts']}، مهام سريعة: {$counts['quick_tasks']}).");
            }
        }

        return [
            'enabled' => $enabled,
            'skipped' => false,
            'dry_run' => $dryRun,
            'require_completed' => $requireCompleted,
            'counts' => $counts,
            'cleaned_allocations' => $cleanedAllocations,
            'total' => $total,
            'samples' => $samples,
        ];
    }

    private function resolveCutoff(int $days): Carbon
    {
        // Even with 0 days, stop at yesterday's end so active work scheduled for today is never archived mid-day.
        return $days === 0
            ? Carbon::today()->subDay()->endOfDay()
            : Carbon::today()->subDays($days)->endOfDay();
    }

    private function eligibleProjectsQuery(Carbon $cutoff, bool $requireCompleted): Builder
    {
        $cutoffDate = $cutoff->toDateString();
        $cutoffDt = $cutoff->toDateTimeString();

        $query = Project::active();

        if ($requireCompleted) {
            $query->where('status', 'مكتمل')
                ->where(function (Builder $q) use ($cutoffDate, $cutoffDt) {
                    $q->where(fn (Builder $sq) => $sq->whereNotNull('end_date')->whereDate('end_date', '<=', $cutoffDate))
                      ->orWhere(fn (Builder $sq) => $sq->whereNull('end_date')->where('updated_at', '<=', $cutoffDt));
                });
        } else {
            $query->where(function (Builder $q) use ($cutoffDate, $cutoffDt) {
                $q->whereNotNull('end_date')->whereDate('end_date', '<=', $cutoffDate)
                  ->orWhere(fn (Builder $sq) => $sq->whereNull('end_date')->where('status', 'مكتمل')->where('updated_at', '<=', $cutoffDt));
            });
        }

        return $query;
    }

    private function eligibleContentPlansQuery(Carbon $cutoff, bool $requireCompleted): Builder
    {
        $cutoffDate = $cutoff->toDateString();
        $cutoffDt = $cutoff->toDateTimeString();

        $query = ContentPlan::active();

        if ($requireCompleted) {
            $query->where(function (Builder $q) {
                $q->where('status', 'completed')
                  ->orWhereNotNull('actual_delivery_date')
                  ->orWhereNotNull('client_approved_at');
            });
        }

        $query->where(function (Builder $q) use ($cutoffDate, $cutoffDt) {
            $q->where(fn (Builder $sq) => $sq->whereNotNull('end_date')->whereDate('end_date', '<=', $cutoffDate))
              ->orWhere(fn (Builder $sq) => $sq->whereNull('end_date')->where('planned_delivery_date', '<=', $cutoffDt));
        });

        if ($requireCompleted) {
            // Ensure completed timestamp has also passed the threshold when end_date was earlier than actual delivery
            $query->where(fn (Builder $q) => $q->whereNull('actual_delivery_date')->orWhere('actual_delivery_date', '<=', $cutoffDt));
        }

        return $query;
    }

    private function eligiblePlanPostsQuery(Carbon $cutoff, bool $requireCompleted): Builder
    {
        $cutoffDate = $cutoff->toDateString();
        $cutoffDt = $cutoff->toDateTimeString();

        // operationalActive() skips posts already hidden because their parent ContentPlan was archived.
        $query = PlanPost::operationalActive();

        if ($requireCompleted) {
            $query->where(function (Builder $q) {
                $q->where('actual_publish_status', 'تم النشر')
                  ->orWhereNotNull('final_delivered_at')
                  ->orWhere(function (Builder $sq) {
                      $sq->where('manager_review_status', 'معتمد')
                         ->whereNotNull('delivered_at');
                  });
            });
            $query->where(fn (Builder $q) => $q->whereNull('final_delivered_at')->orWhere('final_delivered_at', '<=', $cutoffDt));
        }

        $query->where(function (Builder $q) use ($cutoffDate, $cutoffDt) {
            $q->where(fn (Builder $sq) => $sq->whereNotNull('target_date')->whereDate('target_date', '<=', $cutoffDate))
              ->orWhere(fn (Builder $sq) => $sq->whereNull('target_date')->whereNotNull('deadline')->where('deadline', '<=', $cutoffDt));
        });

        return $query;
    }

    private function eligibleQuickTasksQuery(Carbon $cutoff, bool $requireCompleted): Builder
    {
        $cutoffDate = $cutoff->toDateString();
        $cutoffDt = $cutoff->toDateTimeString();

        $query = QuickTask::active();

        if ($requireCompleted) {
            $query->where('status', 'completed')
                ->where('updated_at', '<=', $cutoffDt)
                ->where(fn (Builder $q) => $q->whereNull('deadline')->orWhereDate('deadline', '<=', $cutoffDate));
        } else {
            $query->whereDate('deadline', '<=', $cutoffDate);
        }

        return $query;
    }
}
