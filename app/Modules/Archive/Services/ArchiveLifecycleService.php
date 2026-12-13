<?php

namespace App\Modules\Archive\Services;

use App\Models\Client;
use App\Models\ClientCredential;
use App\Models\ContentPlan;
use App\Models\Department;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\Archive\Models\ArchiveFolder;
use App\Modules\Pricing\Models\PricingService;
use App\Modules\Pricing\Models\Quotation;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Modules\Subscriptions\Models\Subscription;
use App\Services\CatalogCache;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ArchiveLifecycleService
{
    public const MODEL_MODULE_MAP = [
        Project::class => 'projects',
        ContentPlan::class => 'content_plans',
        PlanPost::class => 'plan_posts',
        QuickTask::class => 'quick_tasks',
        Client::class => 'clients',
        ClientCredential::class => 'client_credentials',
        Quotation::class => 'quotations',
        PricingService::class => 'pricing_services',
        Subscription::class => 'subscriptions',
        Department::class => 'departments',
        User::class => 'users',
    ];

    /**
     * Resolve the module_key for a given archivable model instance or class name.
     */
    public function resolveModuleKey(Model|string $model): ?string
    {
        $class = is_string($model) ? $model : get_class($model);

        return self::MODEL_MODULE_MAP[$class] ?? null;
    }

    /**
     * Archive an operational model, assign its folder (defaulting to system root folder),
     * and purge any future workload allocations (> today) without touching historical logs.
     */
    public function archive(
        Model $model,
        ?int $userId = null,
        ?string $reason = null,
        ?int $folderId = null,
        bool $isAuto = false
    ): array {
        if (!method_exists($model, 'markArchived')) {
            throw new \InvalidArgumentException('Model is not archivable: ' . get_class($model));
        }

        $result = DB::transaction(function () use ($model, $userId, $reason, $folderId, $isAuto) {
            $resolvedFolderId = $folderId;
            if ($resolvedFolderId === null) {
                $moduleKey = $this->resolveModuleKey($model);
                if ($moduleKey) {
                    ArchiveFolder::ensureSystemFolders();
                    $resolvedFolderId = ArchiveFolder::where('module_key', $moduleKey)
                        ->where('is_system', true)
                        ->whereNull('parent_id')
                        ->value('id');
                }
            }

            $saved = $model->markArchived($userId, $reason, $resolvedFolderId, $isAuto);
            $cleanedAllocations = $this->clearFutureWorkloadAllocations($model);

            if ($model instanceof User) {
                // إبطال كافة جلسات وتوكنات الدخول الخاصة بالمستخدم المؤرشف فوراً
                $model->tokens()->delete();
            }

            return [
                'archived' => $saved,
                'folder_id' => $resolvedFolderId,
                'cleaned_allocations' => $cleanedAllocations,
            ];
        });

        $this->invalidateModelCaches($model);

        return $result;
    }

    /**
     * Restore an archived model back to its operational module.
     */
    public function restore(Model $model): bool
    {
        if (!method_exists($model, 'restoreFromArchive')) {
            throw new \InvalidArgumentException('Model is not archivable: ' . get_class($model));
        }

        $restored = DB::transaction(fn () => $model->restoreFromArchive());
        if ($restored) {
            $this->invalidateModelCaches($model);
        }

        return $restored;
    }

    /**
     * Remove strictly future workload allocations (work_date > today) for an archived entity.
     * Past and today's historical logs/allocations remain untouched for reporting & payroll.
     */
    public function clearFutureWorkloadAllocations(Model $model): int
    {
        $today = Carbon::today()->toDateString();

        if ($model instanceof User) {
            return TaskWorkloadAllocation::where('user_id', $model->id)
                ->whereDate('work_date', '>', $today)
                ->delete();
        }

        $targets = $this->resolveAllocatableTargets($model);
        if (empty($targets['ids']) || empty($targets['type'])) {
            return 0;
        }

        $type = $targets['type'];
        $ids = $targets['ids'];

        $deletedCount = TaskWorkloadAllocation::where('allocatable_type', $type)
            ->whereIn('allocatable_id', $ids)
            ->whereDate('work_date', '>', $today)
            ->delete();

        if ($deletedCount > 0) {
            $this->reconcileDisplacedFlags($type, $ids);
        }

        return $deletedCount;
    }

    private function resolveAllocatableTargets(Model $model): array
    {
        if ($model instanceof PlanPost) {
            return ['type' => 'plan_post', 'ids' => [$model->id]];
        }

        if ($model instanceof QuickTask) {
            return ['type' => 'quick_task', 'ids' => [$model->id]];
        }

        if ($model instanceof ContentPlan) {
            $postIds = PlanPost::where('content_plan_id', $model->id)->pluck('id')->all();
            return ['type' => 'plan_post', 'ids' => $postIds];
        }

        if ($model instanceof Project) {
            $taskIds = Task::where('project_id', $model->id)->pluck('id')->all();
            return ['type' => 'task', 'ids' => $taskIds];
        }

        return ['type' => null, 'ids' => []];
    }

    private function reconcileDisplacedFlags(string $type, array $ids): void
    {
        $stillShiftedIds = TaskWorkloadAllocation::where('allocatable_type', $type)
            ->whereIn('allocatable_id', $ids)
            ->where('is_shifted', true)
            ->pluck('allocatable_id')
            ->unique()
            ->all();

        $clearIds = array_values(array_diff($ids, $stillShiftedIds));
        if (empty($clearIds)) {
            return;
        }

        $modelClass = match ($type) {
            'plan_post' => PlanPost::class,
            'task' => Task::class,
            'quick_task' => QuickTask::class,
            default => null,
        };

        if ($modelClass) {
            $modelClass::whereIn('id', $clearIds)
                ->where('is_displaced', true)
                ->update([
                    'is_displaced' => false,
                    'displaced_reason' => null,
                ]);
        }
    }

    private function invalidateModelCaches(Model $model): void
    {
        if ($model instanceof Client) {
            CatalogCache::bump(CatalogCache::DOMAIN_CLIENTS_OPTIONS);
            CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        } elseif ($model instanceof User || $model instanceof Department) {
            CatalogCache::bump(CatalogCache::DOMAIN_USERS_OPTIONS);
            CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        } elseif ($model instanceof PricingService) {
            Cache::forget((string) config('pricing.cache.options_key', 'pricing_service_options_v1'));
        } elseif ($model instanceof ContentPlan || $model instanceof PlanPost) {
            CatalogCache::bump(CatalogCache::DOMAIN_CONTENT_PLANS_OPTIONS);
            CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        } elseif ($model instanceof Project) {
            CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        }
    }
}
