<?php

namespace App\Services;

use App\Models\PlanPost;
use App\Models\Task;
use App\Models\User;
use App\Models\PlanItemEstimate;
use App\Models\TaskWorkloadAllocation;
use App\Modules\QuickTasks\Models\QuickTask;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class WorkloadCascadingService
{
    /**
     * السقف الافتراضي لساعات العمل (8 ساعات)
     */
    const MAX_DAILY_HOURS = 8.0;

    /**
     * الحصول على سعة ساعات العمل اليومية المعتمدة للموظف
     */
    public function getUserDailyCapacity($userOrId = null): float
    {
        if ($userOrId instanceof User) {
            return $userOrId->getDailyCapacity();
        }

        if (is_numeric($userOrId)) {
            $user = User::find($userOrId);
            if ($user) {
                return $user->getDailyCapacity();
            }
        }

        try {
            return (float) app(\App\Services\SettingService::class)->get('default_daily_hours', 8.0);
        } catch (\Throwable $e) {
            return self::MAX_DAILY_HOURS;
        }
    }

    /**
     * تحديد يوم العمل التالي للموظف (مع استبعاد أيام الإجازة الأسبوعية المحددة له)
     */
    public function getNextWorkingDay(Carbon $date, $userOrId = null): Carbon
    {
        $user = null;
        if ($userOrId instanceof User) {
            $user = $userOrId;
        } elseif (is_numeric($userOrId)) {
            $user = User::find($userOrId);
        }

        if ($user) {
            return $user->getNextWorkingDay($date);
        }

        $next = $date->copy()->addDay()->startOfDay();
        $safety = 0;
        try {
            $weekendDays = app(\App\Services\SettingService::class)->get('weekend_days', ['friday']);
        } catch (\Throwable $e) {
            $weekendDays = ['friday'];
        }
        $weekendDaysLower = array_map('strtolower', (array) $weekendDays);

        while (in_array(strtolower($next->format('l')), $weekendDaysLower) && $safety < 14) {
            $next->addDay();
            $safety++;
        }

        return $next;
    }

    /**
     * حساب الساعات التقديرية لمنشور الخطة بناءً على جدول التقديرات أو نوع المنشور
     */
    public function getPostEstimatedHours(PlanPost $post): float
    {
        if ($post->estimated_hours && $post->estimated_hours > 0) {
            return (float) $post->estimated_hours;
        }

        if (!empty($post->post_type)) {
            $trimmedType = trim($post->post_type);
            $estimate = PlanItemEstimate::whereRaw('LOWER(TRIM(name)) = ?', [strtolower($trimmedType)])->first()
                ?? PlanItemEstimate::where('name', 'like', '%' . $trimmedType . '%')->first();
            if ($estimate && $estimate->estimated_hours > 0) {
                return (float) $estimate->estimated_hours;
            }

            $typeLower = strtolower($trimmedType);

            if (str_contains($typeLower, 'video') || str_contains($typeLower, 'reels') || str_contains($typeLower, 'shorts') || str_contains($post->post_type, 'فيديو')) {
                return 4.0;
            }

            if (str_contains($typeLower, 'carousel') || str_contains($post->post_type, 'كاروسيل')) {
                return 2.5;
            }

            if (str_contains($typeLower, 'motion') || str_contains($post->post_type, 'موشن')) {
                return 5.0;
            }

            if (str_contains($typeLower, 'story') || str_contains($post->post_type, 'ستوري')) {
                return 1.0;
            }

            if (str_contains($typeLower, 'static') || str_contains($typeLower, 'design') || str_contains($post->post_type, 'تصميم') || str_contains($post->post_type, 'بوست')) {
                return 2.0;
            }
        }

        return 2.0;
    }

    /**
     * حساب الساعات التقديرية لمهمة المشروع
     */
    public function getTaskEstimatedHours(Task $task): float
    {
        if ($task->estimated_hours && $task->estimated_hours > 0) {
            return (float) $task->estimated_hours;
        }

        return 2.0;
    }

    /**
     * حساب الساعات التقديرية للمهمة السريعة
     */
    public function getQuickTaskEstimatedHours(QuickTask $quickTask): float
    {
        if ($quickTask->estimated_hours && $quickTask->estimated_hours > 0) {
            return (float) $quickTask->estimated_hours;
        }

        return 1.0;
    }

    /**
     * حساب الساعات التقديرية لأي عنصر عام
     */
    public function getItemEstimatedHours($item, string $type): float
    {
        if ($type === 'plan_post' || $item instanceof PlanPost) {
            return $this->getPostEstimatedHours($item);
        }
        if ($type === 'task' || $item instanceof Task) {
            return $this->getTaskEstimatedHours($item);
        }
        if ($type === 'quick_task' || $item instanceof QuickTask) {
            return $this->getQuickTaskEstimatedHours($item);
        }
        return 2.0;
    }

    /**
     * فحص ما إذا كانت المهمة مكتملة بالفعل لمنع تشفيتها (مشاريع، بوستات، مهام سريعة)
     */
    public function isItemCompleted($item, string $type): bool
    {
        if (!$item) return false;

        if ($type === 'plan_post' || $item instanceof PlanPost) {
            // إذا كان المنشور مرفوضاً من القسم أو المدير، فهو غير مكتمل ويحتاج تعديل
            if ($item->manager_review_status === 'مرفوض' || $item->review_status === 'مرفوض') {
                return false;
            }
            if (!empty($item->final_delivered_at) || !empty($item->delivered_at)) {
                return true;
            }
            $status = strtolower($item->status ?? '');
            $publishStatus = strtolower($item->actual_publish_status ?? '');
            return in_array($status, ['completed', 'published', 'مكتمل', 'تم النشر']) ||
                   in_array($publishStatus, ['published', 'تم النشر']) ||
                   $item->manager_review_status === 'معتمد';
        }

        if ($type === 'task' || $item instanceof Task) {
            $status = strtolower($item->status ?? '');
            return in_array($status, ['completed', 'مكتمل', 'done']);
        }

        if ($type === 'quick_task' || $item instanceof QuickTask) {
            $status = strtolower($item->status ?? '');
            return in_array($status, ['completed', 'مكتمل', 'done']);
        }

        return false;
    }

    /**
     * جلب سجل المهمة بناءً على نوعها ومعرفها
     */
    public function findTaskItem(string $type, int $id)
    {
        switch ($type) {
            case 'plan_post':
                return PlanPost::with(['plan.client'])->find($id);
            case 'task':
                return Task::with('project')->find($id);
            case 'quick_task':
                return QuickTask::with(['creator', 'assignee'])->find($id);
            default:
                return null;
        }
    }

    /**
     * عنوان المهمة المناسب للعرض
     */
    public function getItemTitle($item, string $type): string
    {
        if ($type === 'plan_post' || $item instanceof PlanPost) {
            $clientName = $item->plan?->client?->name ?? '';
            $prefix = $item->post_type ? "منشور {$item->post_type}" : "منشور خطة #{$item->id}";
            return $clientName ? "{$prefix} ({$clientName})" : $prefix;
        }
        if ($type === 'task' || $item instanceof Task) {
            return $item->title ?? "مهمة مشروع #{$item->id}";
        }
        if ($type === 'quick_task' || $item instanceof QuickTask) {
            return $item->title ?? "مهمة سريعة #{$item->id}";
        }
        return "مهمة #{$item->id}";
    }

    /**
     * جلب جدول أعمال الموظف ليوم محدد وحساب إجمالي الساعات بناءً على نظام الساعات والتشفيت الجزئي
     */
    public function getEmployeeDaySchedule(int $userId, string $dateString): array
    {
        $targetDate = Carbon::parse($dateString)->toDateString();

        // 1. جلب التخصيصات المسجلة صراحة لهذا اليوم في جدول task_workload_allocations
        $dayAllocations = TaskWorkloadAllocation::where('user_id', $userId)
            ->whereDate('work_date', $targetDate)
            ->get()
            ->keyBy(fn($a) => "{$a->allocatable_type}_{$a->allocatable_id}");

        // 2. جلب منشورات الخطط غير المسلمة أو المرفوضة المطلوب تعديلها
        $planPosts = PlanPost::operationalActive()
            ->with(['plan.client'])
            ->where('designer_id', $userId)
            ->whereNull('final_delivered_at')
            ->where(function ($q) {
                $q->whereNull('delivered_at')
                  ->orWhere('manager_review_status', 'مرفوض');
            })
            ->where(function ($q) {
                $q->whereNull('actual_publish_status')
                  ->orWhere('actual_publish_status', '!=', 'تم النشر');
            })
            ->where(function ($q) use ($targetDate) {
                $q->whereDate('deadline', $targetDate)
                  ->orWhere(function ($sub) use ($targetDate) {
                      $sub->whereNull('deadline')
                          ->whereDate('target_date', $targetDate);
                  });
            })
            ->get();

        // 3. جلب مهام المشاريع العامة
        $tasks = Task::whereProjectActive()
            ->with('project')
            ->where('assigned_to', $userId)
            ->where('status', '!=', 'completed')
            ->whereDate('due_date', $targetDate)
            ->get();

        // 4. جلب المهام السريعة
        $quickTasks = QuickTask::active()
            ->with(['creator', 'assignee'])
            ->where('assigned_to', $userId)
            ->where('status', '!=', 'completed')
            ->whereDate('deadline', $targetDate)
            ->get();

        // 5. دمج المهام التي لديها تخصيص صريح في هذا اليوم حتى لو كان تاريخها الأصلي مختلفاً (ساعات مرحلة إلى اليوم)
        foreach ($dayAllocations as $alloc) {
            $type = $alloc->allocatable_type;
            $id = (int) $alloc->allocatable_id;

            if ($type === 'plan_post' && !$planPosts->contains('id', $id)) {
                $post = PlanPost::operationalActive()->with(['plan.client'])->find($id);
                if ($post && !$post->final_delivered_at) {
                    $planPosts->push($post);
                }
            } elseif ($type === 'task' && !$tasks->contains('id', $id)) {
                $task = Task::whereProjectActive()->with('project')->find($id);
                if ($task && $task->status !== 'completed') {
                    $tasks->push($task);
                }
            } elseif ($type === 'quick_task' && !$quickTasks->contains('id', $id)) {
                $qt = QuickTask::active()->with(['creator', 'assignee'])->find($id);
                if ($qt && $qt->status !== 'completed') {
                    $quickTasks->push($qt);
                }
            }
        }

        // 6. تجميع كافة التخصيصات للعناصر المرشحة في استعلام واحد (منع N+1)
        $allocsByItem = $this->batchLoadItemAllocations($userId, $planPosts, $tasks, $quickTasks);

        // 7. ربط بيانات الساعات اليومية والمرحلة لكل عنصر وحساب إجمالي الساعات
        $totalHours = 0.0;

        $attachWorkloadMetadata = function ($item, string $type) use ($targetDate, $dayAllocations, $allocsByItem, &$totalHours) {
            $totalEst = $this->getItemEstimatedHours($item, $type);
            $allocKey = "{$type}_{$item->id}";
            $alloc = $dayAllocations->get($allocKey);
            $itemAllocs = $allocsByItem->get($allocKey, collect());

            if ($alloc) {
                $todayHours = (float) $alloc->allocated_hours;
                $isShifted = (bool) $alloc->is_shifted;
                $shiftedFrom = $alloc->shifted_from_date ? Carbon::parse($alloc->shifted_from_date)->toDateString() : null;
                $shiftReason = $alloc->shift_reason;
            } else {
                $otherAllocSum = (float) $itemAllocs
                    ->filter(fn ($a) => Carbon::parse($a->work_date)->toDateString() !== $targetDate)
                    ->sum('allocated_hours');

                $todayHours = max(0.0, round($totalEst - $otherAllocSum, 2));
                $isShifted = (bool) $item->is_displaced;
                $shiftedFrom = null;
                $shiftReason = $item->displaced_reason;
            }

            $shiftedToFuture = (float) $itemAllocs
                ->filter(fn ($a) => Carbon::parse($a->work_date)->toDateString() > $targetDate)
                ->sum('allocated_hours');

            $item->allocated_hours_today = round($todayHours, 2);
            $item->total_estimated_hours = round($totalEst, 2);
            $item->shifted_hours_to_future = round($shiftedToFuture, 2);
            $item->is_partially_shifted = ($shiftedToFuture > 0);
            $item->is_shifted_to_today = ($shiftedFrom !== null);
            $item->shifted_from_date = $shiftedFrom;
            $item->shift_reason = $shiftReason;
            $item->task_type = $type;
            $item->is_completed = $this->isItemCompleted($item, $type);

            $totalHours += $todayHours;
            return $item;
        };

        // تصفية العناصر التي ليس لها ساعات اليوم (إذا تم تشفيتها بالكامل إلى يوم آخر)
        $processedPosts = $planPosts->map(fn($p) => $attachWorkloadMetadata($p, 'plan_post'))->filter(fn($p) => $p->allocated_hours_today > 0)->values();
        $processedTasks = $tasks->map(fn($t) => $attachWorkloadMetadata($t, 'task'))->filter(fn($t) => $t->allocated_hours_today > 0)->values();
        $processedQuickTasks = $quickTasks->map(fn($q) => $attachWorkloadMetadata($q, 'quick_task'))->filter(fn($q) => $q->allocated_hours_today > 0)->values();

        $roundedTotal = round($totalHours, 2);
        $user = User::find($userId);
        $userCapacity = $this->getUserDailyCapacity($user);
        $isWorkingDay = $user ? $user->isWorkingDay($targetDate) : true;

        return [
            'date' => $targetDate,
            'user_id' => $userId,
            'is_working_day' => $isWorkingDay,
            'max_daily_capacity' => $userCapacity,
            'total_hours' => $roundedTotal,
            'remaining_hours' => max(0.0, round($userCapacity - $roundedTotal, 2)),
            'is_overloaded' => ($roundedTotal > ($userCapacity * ((float) app(\App\Services\SettingService::class)->get('overload_threshold_percentage', 100) / 100.0))),
            'overload_hours' => max(0.0, round($roundedTotal - $userCapacity, 2)),
            'plan_posts' => $processedPosts,
            'tasks' => $processedTasks,
            'quick_tasks' => $processedQuickTasks,
        ];
    }

    /**
     * جلب جداول عدة أيام لموظف محدد في حزمة استعلامات مجمّعة (منع استعلامات متكررة لكل يوم)
     *
     * @param  array<int, string>  $dates
     * @return array<int, array<string, mixed>>
     */
    public function getEmployeeMultiDaySchedules(int $userId, array $dates, ?User $user = null): array
    {
        $normalizedDates = array_values(array_unique(array_map(
            fn ($d) => Carbon::parse($d)->toDateString(),
            $dates
        )));
        if (empty($normalizedDates)) {
            return [];
        }

        $minDate = min($normalizedDates);
        $maxDate = max($normalizedDates);
        $user = $user ?: User::with('departments:id,name,weekend_days')->find($userId);
        $userCapacity = $this->getUserDailyCapacity($user);
        $overloadThresholdPct = (float) app(\App\Services\SettingService::class)->get('overload_threshold_percentage', 100);
        $estimates = PlanItemEstimate::all(['name', 'estimated_hours']);

        $windowAllocs = TaskWorkloadAllocation::where('user_id', $userId)
            ->whereDate('work_date', '>=', $minDate)
            ->whereDate('work_date', '<=', $maxDate)
            ->get();

        $planPosts = PlanPost::operationalActive()
            ->with(['plan.client'])
            ->where('designer_id', $userId)
            ->whereNull('final_delivered_at')
            ->where(function ($q) {
                $q->whereNull('delivered_at')
                  ->orWhere('manager_review_status', 'مرفوض');
            })
            ->where(function ($q) {
                $q->whereNull('actual_publish_status')
                  ->orWhere('actual_publish_status', '!=', 'تم النشر');
            })
            ->where(function ($q) use ($minDate, $maxDate) {
                $q->where(fn ($s) => $s->whereNotNull('deadline')->whereDate('deadline', '>=', $minDate)->whereDate('deadline', '<=', $maxDate))
                  ->orWhere(fn ($s) => $s->whereNull('deadline')->whereNotNull('target_date')->whereDate('target_date', '>=', $minDate)->whereDate('target_date', '<=', $maxDate));
            })
            ->get();

        $tasks = Task::whereProjectActive()
            ->with('project')
            ->where('assigned_to', $userId)
            ->where('status', '!=', 'completed')
            ->whereDate('due_date', '>=', $minDate)
            ->whereDate('due_date', '<=', $maxDate)
            ->get();

        $quickTasks = QuickTask::active()
            ->with(['creator', 'assignee'])
            ->where('assigned_to', $userId)
            ->where('status', '!=', 'completed')
            ->whereDate('deadline', '>=', $minDate)
            ->whereDate('deadline', '<=', $maxDate)
            ->get();

        $missingPostIds = $windowAllocs->where('allocatable_type', 'plan_post')->pluck('allocatable_id')->diff($planPosts->pluck('id'))->values()->all();
        $missingTaskIds = $windowAllocs->where('allocatable_type', 'task')->pluck('allocatable_id')->diff($tasks->pluck('id'))->values()->all();
        $missingQtIds = $windowAllocs->where('allocatable_type', 'quick_task')->pluck('allocatable_id')->diff($quickTasks->pluck('id'))->values()->all();

        if (!empty($missingPostIds)) {
            $extraPosts = PlanPost::operationalActive()->with(['plan.client'])->whereIn('id', $missingPostIds)->whereNull('final_delivered_at')->get();
            $planPosts = $planPosts->concat($extraPosts);
        }
        if (!empty($missingTaskIds)) {
            $extraTasks = Task::whereProjectActive()->with('project')->whereIn('id', $missingTaskIds)->where('status', '!=', 'completed')->get();
            $tasks = $tasks->concat($extraTasks);
        }
        if (!empty($missingQtIds)) {
            $extraQts = QuickTask::active()->with(['creator', 'assignee'])->whereIn('id', $missingQtIds)->where('status', '!=', 'completed')->get();
            $quickTasks = $quickTasks->concat($extraQts);
        }

        $allocsByItem = $this->batchLoadItemAllocations($userId, $planPosts, $tasks, $quickTasks);
        $windowAllocsByDate = $windowAllocs->groupBy(fn ($a) => Carbon::parse($a->work_date)->toDateString());

        $postsById = $planPosts->keyBy('id');
        $tasksById = $tasks->keyBy('id');
        $qtsById = $quickTasks->keyBy('id');

        $postsByDate = $planPosts->groupBy(fn ($p) => $p->deadline ? Carbon::parse($p->deadline)->toDateString() : ($p->target_date ? Carbon::parse($p->target_date)->toDateString() : ''));
        $tasksByDate = $tasks->groupBy(fn ($t) => $t->due_date ? Carbon::parse($t->due_date)->toDateString() : '');
        $qtsByDate = $quickTasks->groupBy(fn ($q) => $q->deadline ? Carbon::parse($q->deadline)->toDateString() : '');

        $schedules = [];
        foreach ($normalizedDates as $targetDate) {
            $dayAllocs = ($windowAllocsByDate->get($targetDate) ?? collect())
                ->keyBy(fn ($a) => "{$a->allocatable_type}_{$a->allocatable_id}");

            $dayPosts = ($postsByDate->get($targetDate) ?? collect())->values();
            $dayTasks = ($tasksByDate->get($targetDate) ?? collect())->values();
            $dayQts = ($qtsByDate->get($targetDate) ?? collect())->values();

            foreach ($dayAllocs as $alloc) {
                $id = (int) $alloc->allocatable_id;
                if ($alloc->allocatable_type === 'plan_post' && !$dayPosts->contains('id', $id) && $postsById->has($id)) {
                    $dayPosts->push($postsById->get($id));
                } elseif ($alloc->allocatable_type === 'task' && !$dayTasks->contains('id', $id) && $tasksById->has($id)) {
                    $dayTasks->push($tasksById->get($id));
                } elseif ($alloc->allocatable_type === 'quick_task' && !$dayQts->contains('id', $id) && $qtsById->has($id)) {
                    $dayQts->push($qtsById->get($id));
                }
            }

            $totalHours = 0.0;
            $attachForDay = function ($item, string $type) use ($targetDate, $dayAllocs, $allocsByItem, $estimates, &$totalHours) {
                $cloned = clone $item;
                $totalEst = $type === 'plan_post'
                    ? $this->resolvePostEstimatedHoursFast($cloned, $estimates)
                    : $this->getItemEstimatedHours($cloned, $type);
                $allocKey = "{$type}_{$cloned->id}";
                $alloc = $dayAllocs->get($allocKey);
                $itemAllocs = $allocsByItem->get($allocKey, collect());

                if ($alloc) {
                    $todayHours = (float) $alloc->allocated_hours;
                    $shiftedFrom = $alloc->shifted_from_date ? Carbon::parse($alloc->shifted_from_date)->toDateString() : null;
                    $shiftReason = $alloc->shift_reason;
                } else {
                    $otherAllocSum = (float) $itemAllocs
                        ->filter(fn ($a) => Carbon::parse($a->work_date)->toDateString() !== $targetDate)
                        ->sum('allocated_hours');
                    $todayHours = max(0.0, round($totalEst - $otherAllocSum, 2));
                    $shiftedFrom = null;
                    $shiftReason = $cloned->displaced_reason;
                }

                $shiftedToFuture = (float) $itemAllocs
                    ->filter(fn ($a) => Carbon::parse($a->work_date)->toDateString() > $targetDate)
                    ->sum('allocated_hours');

                $cloned->allocated_hours_today = round($todayHours, 2);
                $cloned->total_estimated_hours = round($totalEst, 2);
                $cloned->shifted_hours_to_future = round($shiftedToFuture, 2);
                $cloned->is_partially_shifted = ($shiftedToFuture > 0);
                $cloned->is_shifted_to_today = ($shiftedFrom !== null);
                $cloned->shifted_from_date = $shiftedFrom;
                $cloned->shift_reason = $shiftReason;
                $cloned->task_type = $type;
                $cloned->is_completed = $this->isItemCompleted($cloned, $type);

                $totalHours += $todayHours;
                return $cloned;
            };

            $processedPosts = $dayPosts->map(fn ($p) => $attachForDay($p, 'plan_post'))->filter(fn ($p) => $p->allocated_hours_today > 0)->values();
            $processedTasks = $dayTasks->map(fn ($t) => $attachForDay($t, 'task'))->filter(fn ($t) => $t->allocated_hours_today > 0)->values();
            $processedQts = $dayQts->map(fn ($q) => $attachForDay($q, 'quick_task'))->filter(fn ($q) => $q->allocated_hours_today > 0)->values();

            $roundedTotal = round($totalHours, 2);
            $schedules[] = [
                'date' => $targetDate,
                'user_id' => $userId,
                'is_working_day' => $user ? $user->isWorkingDay($targetDate) : true,
                'max_daily_capacity' => $userCapacity,
                'total_hours' => $roundedTotal,
                'remaining_hours' => max(0.0, round($userCapacity - $roundedTotal, 2)),
                'is_overloaded' => ($roundedTotal > ($userCapacity * ($overloadThresholdPct / 100.0))),
                'overload_hours' => max(0.0, round($roundedTotal - $userCapacity, 2)),
                'plan_posts' => $processedPosts,
                'tasks' => $processedTasks,
                'quick_tasks' => $processedQts,
            ];
        }

        return $schedules;
    }

    /**
     * تشفيت عدد محدد من الساعات من مهمة معينة إلى يوم عمل آخر
     */
    public function shiftTaskHours(
        int $userId,
        string $taskType,
        int $taskId,
        float $hoursToShift,
        string $fromDate,
        string $toDate,
        ?string $reason = null,
        string $shiftSource = 'manual',
        ?string $cascadeSourceType = null,
        ?int $cascadeSourceId = null
    ): array {
        return DB::transaction(function () use ($userId, $taskType, $taskId, $hoursToShift, $fromDate, $toDate, $reason, $shiftSource, $cascadeSourceType, $cascadeSourceId) {
            $targetUser = User::where('id', $userId)->lockForUpdate()->first();

            $fromDateCarbon = Carbon::parse($fromDate)->toDateString();
            $toDateCarbon = Carbon::parse($toDate)->toDateString();

            if ($fromDateCarbon === $toDateCarbon) {
                throw new \InvalidArgumentException("لا يمكن ترحيل الساعات إلى نفس التاريخ.");
            }

            if ($shiftSource === 'manual') {
                if ($toDateCarbon < Carbon::today()->toDateString()) {
                    throw new \InvalidArgumentException("لا يمكن ترحيل الساعات إلى تاريخ في الماضي.");
                }
                if ($targetUser && !$targetUser->isWorkingDay($toDateCarbon)) {
                    throw new \InvalidArgumentException("لا يمكن ترحيل الساعات إلى يوم عطلة أسبوعية للموظف.");
                }
            }

            $item = $this->findTaskItem($taskType, $taskId);
            if (!$item) {
                throw new \InvalidArgumentException("المهمة المطلوبة غير موجودة");
            }

            // منع تشفيت أي مهمة مكتملة بالفعل مهما كان مصدرها
            if ($this->isItemCompleted($item, $taskType)) {
                throw new \InvalidArgumentException("لا يمكن تشفيت مهمة مكتملة بالفعل.");
            }

            // قفل أمان: عدم تجاوز تاريخ النشر المخطط أو تاريخ انتهاء المشروع عند الترحيل
            if ($taskType === 'plan_post' && !empty($item->target_date)) {
                $publishDateStr = Carbon::parse($item->target_date)->toDateString();
                if ($toDateCarbon > $publishDateStr) {
                    throw new \InvalidArgumentException("لا يمكن ترحيل ساعات المنشور لما بعد تاريخ النشر المخطط ({$publishDateStr}).");
                }
            } elseif ($taskType === 'task' && $item->project && !empty($item->project->end_date)) {
                $projectEndStr = Carbon::parse($item->project->end_date)->toDateString();
                if ($toDateCarbon > $projectEndStr) {
                    throw new \InvalidArgumentException("لا يمكن ترحيل ساعات المهمة لما بعد تاريخ انتهاء المشروع ({$projectEndStr}).");
                }
            }

            $totalEstimatedHours = $this->getItemEstimatedHours($item, $taskType);

            // حساب الساعات المتاحة حالياً في اليوم المصدر لنفس الموظف
            $sourceAlloc = TaskWorkloadAllocation::where('user_id', $userId)
                ->where('allocatable_type', $taskType)
                ->where('allocatable_id', $taskId)
                ->whereDate('work_date', $fromDateCarbon)
                ->first();

            if ($sourceAlloc) {
                $currentSourceHours = (float) $sourceAlloc->allocated_hours;
            } else {
                $otherAllocSum = (float) TaskWorkloadAllocation::where('user_id', $userId)
                    ->where('allocatable_type', $taskType)
                    ->where('allocatable_id', $taskId)
                    ->sum('allocated_hours');
                $currentSourceHours = max(0.0, round($totalEstimatedHours - $otherAllocSum, 2));
            }

            if ($currentSourceHours <= 0) {
                throw new \InvalidArgumentException("لا توجد ساعات عمل مجدولة لهذه المهمة في تاريخ {$fromDateCarbon}");
            }

            if ($hoursToShift > $currentSourceHours) {
                $hoursToShift = $currentSourceHours;
            }

            if ($hoursToShift <= 0) {
                throw new \InvalidArgumentException("عدد الساعات المراد تشفيتها يجب أن يكون أكبر من الصفر");
            }

            // الحفاظ على التاريخ الجذري الأصلي في حالات الترحيل المتتالي (الدومينو)
            $effectiveOriginDate = ($sourceAlloc && $sourceAlloc->is_shifted && $sourceAlloc->shifted_from_date)
                ? Carbon::parse($sourceAlloc->shifted_from_date)->toDateString()
                : $fromDateCarbon;

            $effectiveCascadeType = $cascadeSourceType ?? ($sourceAlloc?->cascade_source_type);
            $effectiveCascadeId = $cascadeSourceId ?? ($sourceAlloc?->cascade_source_id);

            $remainingSourceHours = round($currentSourceHours - $hoursToShift, 2);

            // تحديث اليوم المصدر
            if ($sourceAlloc) {
                if ($remainingSourceHours > 0) {
                    $sourceAlloc->allocated_hours = $remainingSourceHours;
                    $sourceAlloc->save();
                } else {
                    $sourceAlloc->delete();
                }
            } else {
                if ($remainingSourceHours > 0) {
                    TaskWorkloadAllocation::create([
                        'user_id' => $userId,
                        'allocatable_type' => $taskType,
                        'allocatable_id' => $taskId,
                        'work_date' => $fromDateCarbon,
                        'allocated_hours' => $remainingSourceHours,
                        'is_shifted' => false,
                        'shift_source' => 'manual',
                        'shifted_from_date' => null,
                        'shift_reason' => null,
                    ]);
                }
            }

            // تحديث اليوم المستهدف
            $targetAlloc = TaskWorkloadAllocation::where('user_id', $userId)
                ->where('allocatable_type', $taskType)
                ->where('allocatable_id', $taskId)
                ->whereDate('work_date', $toDateCarbon)
                ->first();

            if ($targetAlloc) {
                $targetAlloc->allocated_hours = round($targetAlloc->allocated_hours + $hoursToShift, 2);
                $targetAlloc->is_shifted = true;
                if (empty($targetAlloc->shifted_from_date)) {
                    $targetAlloc->shifted_from_date = $effectiveOriginDate;
                }
                $targetAlloc->shift_source = $shiftSource;
                if ($effectiveCascadeType && $effectiveCascadeId) {
                    $targetAlloc->cascade_source_type = $effectiveCascadeType;
                    $targetAlloc->cascade_source_id = $effectiveCascadeId;
                }
                if ($reason) $targetAlloc->shift_reason = $reason;
                $targetAlloc->save();
            } else {
                TaskWorkloadAllocation::create([
                    'user_id' => $userId,
                    'allocatable_type' => $taskType,
                    'allocatable_id' => $taskId,
                    'work_date' => $toDateCarbon,
                    'allocated_hours' => round($hoursToShift, 2),
                    'is_shifted' => true,
                    'shift_source' => $shiftSource,
                    'shifted_from_date' => $effectiveOriginDate,
                    'shift_reason' => $reason ?: "تم ترحيل {$hoursToShift} ساعة من تاريخ {$fromDateCarbon}",
                    'cascade_source_type' => $effectiveCascadeType,
                    'cascade_source_id' => $effectiveCascadeId,
                ]);
            }

            // تحديث حالة الترحيل في السجل الأصلي
            $item->is_displaced = true;
            if (empty($item->displaced_reason)) {
                $item->displaced_reason = $reason ?: "تم ترحيل {$hoursToShift} ساعة إلى تاريخ {$toDateCarbon}";
            }
            $item->save();

            return [
                'task_type' => $taskType,
                'task_id' => $taskId,
                'shifted_hours' => $hoursToShift,
                'remaining_source_hours' => $remainingSourceHours,
                'from_date' => $fromDateCarbon,
                'to_date' => $toDateCarbon,
                'item_title' => $this->getItemTitle($item, $taskType),
            ];
        });
    }

    /**
     * استرجاع الساعات المشفتة وإعادتها لتاريخها الأصلي
     */
    public function restoreShiftedHours(int $userId, string $taskType, int $taskId, string $targetDate): array
    {
        return DB::transaction(function () use ($userId, $taskType, $taskId, $targetDate) {
            User::where('id', $userId)->lockForUpdate()->first();

            $dateCarbon = Carbon::parse($targetDate)->toDateString();

            $targetAlloc = TaskWorkloadAllocation::where('user_id', $userId)
                ->where('allocatable_type', $taskType)
                ->where('allocatable_id', $taskId)
                ->whereDate('work_date', $dateCarbon)
                ->where('is_shifted', true)
                ->first();

            if (!$targetAlloc) {
                throw new \InvalidArgumentException("لا توجد ساعات مشفتة لهذه المهمة في هذا التاريخ");
            }

            $hoursToRestore = (float) $targetAlloc->allocated_hours;
            $originDate = $targetAlloc->shifted_from_date ? Carbon::parse($targetAlloc->shifted_from_date)->toDateString() : null;

            if ($originDate) {
                $sourceAlloc = TaskWorkloadAllocation::where('user_id', $userId)
                    ->where('allocatable_type', $taskType)
                    ->where('allocatable_id', $taskId)
                    ->whereDate('work_date', $originDate)
                    ->first();

                if ($sourceAlloc) {
                    $sourceAlloc->allocated_hours = round($sourceAlloc->allocated_hours + $hoursToRestore, 2);
                    $sourceAlloc->save();
                } else {
                    TaskWorkloadAllocation::create([
                        'user_id' => $userId,
                        'allocatable_type' => $taskType,
                        'allocatable_id' => $taskId,
                        'work_date' => $originDate,
                        'allocated_hours' => $hoursToRestore,
                        'is_shifted' => false,
                        'shift_source' => 'manual',
                    ]);
                }
            }

            $targetAlloc->delete();

            // فحص هل ما زال هناك أي سجلات مشفتة أخرى لهذه المهمة لنفس الموظف
            $hasAnyOtherShift = TaskWorkloadAllocation::where('user_id', $userId)
                ->where('allocatable_type', $taskType)
                ->where('allocatable_id', $taskId)
                ->where('is_shifted', true)
                ->exists();

            $item = $this->findTaskItem($taskType, $taskId);
            if (!$hasAnyOtherShift && $item) {
                $item->is_displaced = false;
                $item->displaced_reason = null;
                $item->save();
            }

            return [
                'task_type' => $taskType,
                'task_id' => $taskId,
                'restored_hours' => $hoursToRestore,
                'restored_to_date' => $originDate,
                'item_title' => $item ? $this->getItemTitle($item, $taskType) : '',
            ];
        });
    }

    /**
     * استرجاع كافة الساعات المشفتة من تاريخ مصدر محدد إلى مواعيدها الأصلية دفعة واحدة
     */
    public function restoreAllShiftedHoursFromDate(int $userId, string $taskType, int $taskId, string $fromDate): array
    {
        return DB::transaction(function () use ($userId, $taskType, $taskId, $fromDate) {
            User::where('id', $userId)->lockForUpdate()->first();

            $fromDateStr = Carbon::parse($fromDate)->toDateString();

            $shiftedAllocs = TaskWorkloadAllocation::where('user_id', $userId)
                ->where('allocatable_type', $taskType)
                ->where('allocatable_id', $taskId)
                ->where('is_shifted', true)
                ->where(function ($q) use ($fromDateStr) {
                    $q->whereDate('shifted_from_date', $fromDateStr)
                      ->orWhereDate('work_date', '>', $fromDateStr);
                })
                ->orderBy('work_date')
                ->get();

            if ($shiftedAllocs->isEmpty()) {
                throw new \InvalidArgumentException('لا توجد ساعات مشفتة من هذا التاريخ لإرجاعها.');
            }

            $totalRestored = 0.0;
            $restoredDates = [];

            foreach ($shiftedAllocs as $alloc) {
                $hours = round((float) $alloc->allocated_hours, 2);
                $originDate = $alloc->shifted_from_date
                    ? Carbon::parse($alloc->shifted_from_date)->toDateString()
                    : $fromDateStr;

                $sourceAlloc = TaskWorkloadAllocation::where('user_id', $userId)
                    ->where('allocatable_type', $taskType)
                    ->where('allocatable_id', $taskId)
                    ->whereDate('work_date', $originDate)
                    ->first();

                if ($sourceAlloc) {
                    $sourceAlloc->allocated_hours = round($sourceAlloc->allocated_hours + $hours, 2);
                    $sourceAlloc->save();
                } else {
                    TaskWorkloadAllocation::create([
                        'user_id' => $userId,
                        'allocatable_type' => $taskType,
                        'allocatable_id' => $taskId,
                        'work_date' => $originDate,
                        'allocated_hours' => $hours,
                        'is_shifted' => false,
                        'shift_source' => 'manual',
                    ]);
                }

                $restoredDates[] = Carbon::parse($alloc->work_date)->toDateString();
                $totalRestored = round($totalRestored + $hours, 2);
                $alloc->delete();
            }

            $hasAnyOtherShift = TaskWorkloadAllocation::where('user_id', $userId)
                ->where('allocatable_type', $taskType)
                ->where('allocatable_id', $taskId)
                ->where('is_shifted', true)
                ->exists();

            $item = $this->findTaskItem($taskType, $taskId);
            if (!$hasAnyOtherShift && $item) {
                $item->is_displaced = false;
                $item->displaced_reason = null;
                $item->save();
            }

            return [
                'task_type' => $taskType,
                'task_id' => $taskId,
                'restored_hours' => $totalRestored,
                'restored_to_date' => $fromDateStr,
                'restored_dates' => array_values(array_unique($restoredDates)),
                'item_title' => $item ? $this->getItemTitle($item, $taskType) : '',
            ];
        });
    }

    /**
     * تنظيف جميع تخصيصات ساعات مهمة معينة (عند الحذف أو إعادة الإسناد أو تعديل الديدلاين يدوياً)
     */
    public function clearAllAllocations(string $taskType, int $taskId, ?int $userId = null): int
    {
        $query = TaskWorkloadAllocation::where('allocatable_type', $taskType)
            ->where('allocatable_id', $taskId);
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }
        return $query->delete();
    }

    /**
     * تنظيف الساعات المشفتة مستقبلاً عند اكتمال/تسليم المهمة مع الإبقاء على ساعات اليوم للإحصاء
     */
    public function cleanupCompletedTaskShiftState(string $taskType, int $taskId, ?int $userId = null): int
    {
        $today = Carbon::today()->toDateString();
        $query = TaskWorkloadAllocation::where('allocatable_type', $taskType)
            ->where('allocatable_id', $taskId)
            ->where(function ($q) use ($today) {
                $q->whereDate('work_date', '>', $today)
                  ->orWhere('is_shifted', true);
            });
        if ($userId !== null) {
            $query->where('user_id', $userId);
        }
        $deleted = $query->delete();

        $item = $this->findTaskItem($taskType, $taskId);
        if ($item && $item->is_displaced) {
            $item->is_displaced = false;
            $item->displaced_reason = null;
            $item->saveQuietly();
        }

        return $deleted;
    }

    /**
     * مواءمة التخصيصات عند تقليص الساعات المقدرة للمهمة حتى لا تتجاوز المجموع المسموح
     */
    public function reconcileEstimatedHours(string $taskType, int $taskId, int $userId, float $newTotalHours): void
    {
        $allocations = TaskWorkloadAllocation::where('user_id', $userId)
            ->where('allocatable_type', $taskType)
            ->where('allocatable_id', $taskId)
            ->orderByDesc('work_date')
            ->get();

        $currentSum = (float) $allocations->sum('allocated_hours');
        if ($currentSum <= $newTotalHours) {
            return;
        }

        $excess = round($currentSum - $newTotalHours, 2);
        foreach ($allocations as $alloc) {
            if ($excess <= 0) {
                break;
            }
            $hours = (float) $alloc->allocated_hours;
            if ($hours <= $excess) {
                $excess = round($excess - $hours, 2);
                $alloc->delete();
            } else {
                $alloc->allocated_hours = round($hours - $excess, 2);
                $alloc->save();
                $excess = 0.0;
            }
        }

        $hasShift = TaskWorkloadAllocation::where('user_id', $userId)
            ->where('allocatable_type', $taskType)
            ->where('allocatable_id', $taskId)
            ->where('is_shifted', true)
            ->exists();

        $item = $this->findTaskItem($taskType, $taskId);
        if (!$hasShift && $item && $item->is_displaced) {
            $item->is_displaced = false;
            $item->displaced_reason = null;
            $item->saveQuietly();
        }
    }

    /**
     * تنفيذ الترحيل التلقائي المتتالي القائم على الساعات (Granular Hour-Based Auto Cascade)
     */
    public function autoCascadeWorkload(int $userId, Carbon $startDate, $urgentItem, string $urgentTitle, ?string $urgentType = null): array
    {
        try {
            $cascadeEnabled = (bool) app(\App\Services\SettingService::class)->get('auto_cascade_enabled', true);
        } catch (\Throwable $e) {
            $cascadeEnabled = true;
        }

        if (!$cascadeEnabled) {
            return [
                'cascaded' => false,
                'message' => 'محرك ترحيل المهام التلقائي معطل في الإعدادات العامة.',
                'displaced_items' => []
            ];
        }

        return DB::transaction(function () use ($userId, $startDate, $urgentItem, $urgentTitle, $urgentType) {
            $user = User::where('id', $userId)->lockForUpdate()->first();
            $userCapacity = $this->getUserDailyCapacity($user);

            $displacedItems = [];
            $currentDate = $startDate->copy()->startOfDay();

            if (is_object($urgentItem)) {
                $urgentId = $urgentItem->id;
                $urgentType = ($urgentItem instanceof PlanPost) ? 'plan_post' : (($urgentItem instanceof Task) ? 'task' : 'quick_task');
            } else {
                $urgentId = $urgentItem;
                $urgentType = $urgentType ?: 'plan_post';
            }

            $maxIterations = 14;
            $iteration = 0;
            $safetyWarning = null;

            while ($iteration < $maxIterations) {
                $iteration++;
                $dateString = $currentDate->toDateString();
                $schedule = $this->getEmployeeDaySchedule($userId, $dateString);

                if ($schedule['total_hours'] <= $userCapacity) {
                    break;
                }

                $nextWorkingDay = $this->getNextWorkingDay($currentDate, $user);
                $anyDisplacedForThisDay = false;

                while ($schedule['total_hours'] > $userCapacity) {
                    $excessHours = round($schedule['total_hours'] - $userCapacity, 2);

                    $candidate = $this->selectDisplacementCandidate($schedule, $urgentId, $urgentType, $currentDate, $nextWorkingDay);
                    if (!$candidate) {
                        break;
                    }

                    $candidateItem = $candidate['item'];
                    $candidateType = $candidate['type'];
                    $candidateHoursToday = (float) $candidateItem->allocated_hours_today;

                    if ($candidateHoursToday <= 0) {
                        break;
                    }

                    // اقتطاع وتشفيت الساعات الزائدة بالضبط دون هدر ساعات اليوم
                    $hoursToShift = min($excessHours, $candidateHoursToday);

                    $shiftResult = $this->shiftTaskHours(
                        $userId,
                        $candidateType,
                        $candidateItem->id,
                        $hoursToShift,
                        $dateString,
                        $nextWorkingDay->toDateString(),
                        "تم ترحيل {$hoursToShift} ساعة تلقائياً لإفساح المجال للمهمة الطارئة: {$urgentTitle}",
                        'auto',
                        $urgentType,
                        (int) $urgentId
                    );

                    $displacedItems[] = [
                        'type' => $candidateType,
                        'id' => $candidateItem->id,
                        'title' => $shiftResult['item_title'],
                        'old_date' => $dateString,
                        'new_date' => $nextWorkingDay->toDateString(),
                        'hours' => $hoursToShift,
                    ];
                    $anyDisplacedForThisDay = true;

                    // إعادة فحص جدول اليوم بعد تشفيت هذه الساعات
                    $schedule = $this->getEmployeeDaySchedule($userId, $dateString);
                }

                if ($schedule['total_hours'] > $userCapacity && !$anyDisplacedForThisDay) {
                    $safetyWarning = "⚠️ تنبيه أمان: جدول يوم ({$dateString}) يتجاوز سعة الموظف ({$userCapacity} ساعات عمل)، وتعذر الترحيل لأن كافة المهام المتبقية طارئة أو مقيدة بمواعيد نشر حرجة!";
                    break;
                }

                if (!$anyDisplacedForThisDay) {
                    break;
                }

                // الانتقال لليوم التالي لفحص ما إذا كانت الساعات المنقولة إليه سببت تجاوزاً (تأثير الدومينو)
                $currentDate = $nextWorkingDay;
            }

            return [
                'displaced_items' => $displacedItems,
                'warning' => $safetyWarning,
            ];
        });
    }

    /**
     * تنفيذ الإرجاع الذكي للمهام المرحّلة عند زوال حالة الطوارئ بالساعات
     */
    public function autoRollbackWorkload(int $userId, $urgentItem = null, string $urgentTitle = '', ?string $urgentType = null): array
    {
        return DB::transaction(function () use ($userId, $urgentItem, $urgentTitle, $urgentType) {
            $user = User::where('id', $userId)->lockForUpdate()->first();
            $userCapacity = $this->getUserDailyCapacity($user);

            if (is_object($urgentItem)) {
                $resolvedUrgentId = (int) $urgentItem->id;
                $resolvedUrgentType = ($urgentItem instanceof PlanPost) ? 'plan_post' : (($urgentItem instanceof Task) ? 'task' : 'quick_task');
            } else {
                $resolvedUrgentId = $urgentItem ? (int) $urgentItem : null;
                $resolvedUrgentType = $urgentType;
            }

            $rolledBackItems = [];
            $allocQuery = TaskWorkloadAllocation::where('user_id', $userId)
                ->where('is_shifted', true)
                ->where('shift_source', 'auto')
                ->whereNotNull('shifted_from_date');

            if ($resolvedUrgentId && $resolvedUrgentType) {
                $allocQuery->where(function ($q) use ($resolvedUrgentType, $resolvedUrgentId) {
                    $q->where(function ($match) use ($resolvedUrgentType, $resolvedUrgentId) {
                        $match->where('cascade_source_type', $resolvedUrgentType)
                              ->where('cascade_source_id', $resolvedUrgentId);
                    })->orWhereNull('cascade_source_id');
                });
            }

            $displacedAllocations = $allocQuery->orderBy('work_date', 'asc')->get();
            $todayStr = Carbon::today()->toDateString();

            foreach ($displacedAllocations as $alloc) {
                $originDate = $alloc->shifted_from_date ? Carbon::parse($alloc->shifted_from_date)->toDateString() : null;
                if (!$originDate || $originDate < $todayStr) {
                    continue;
                }

                $originSchedule = $this->getEmployeeDaySchedule($userId, $originDate);
                $neededHours = (float) $alloc->allocated_hours;

                // فحص توفر السعة في اليوم الأصلي دون تجاوز سعة الموظف اليومية
                if (($originSchedule['total_hours'] + $neededHours) <= $userCapacity) {
                    $res = $this->restoreShiftedHours($userId, $alloc->allocatable_type, $alloc->allocatable_id, $alloc->work_date);
                    $rolledBackItems[] = [
                        'type' => $alloc->allocatable_type,
                        'id' => $alloc->allocatable_id,
                        'title' => $res['item_title'],
                        'from_date' => $alloc->work_date,
                        'to_date' => $originDate,
                        'hours' => $neededHours,
                    ];
                }
            }

            return [
                'rolled_back_items' => $rolledBackItems,
            ];
        });
    }

    /**
     * اختيار العنصر المرشح للإزاحة من اليوم المزدحم
     */
    protected function selectDisplacementCandidate(array $schedule, $urgentId, string $urgentType, Carbon $currentDate, Carbon $nextWorkingDay): ?array
    {
        $candidates = collect();

        // 1. تصفية مهام المشاريع العامة
        foreach ($schedule['tasks'] as $t) {
            if ($t->is_urgent) continue;
            if ($urgentType === 'task' && (int)$t->id === (int)$urgentId) continue;

            if ($t->project && $t->project->end_date) {
                $projectEnd = Carbon::parse($t->project->end_date)->endOfDay();
                if ($nextWorkingDay->startOfDay()->gt($projectEnd)) {
                    continue;
                }
            }

            $priority = $t->priority ?? 'medium';
            $score = ($priority === 'low') ? 10 : (($priority === 'medium') ? 50 : 80);

            $candidates->push([
                'item' => $t,
                'type' => 'task',
                'score' => $score,
            ]);
        }

        // 2. تصفية المهام السريعة
        foreach ($schedule['quick_tasks'] as $q) {
            if ($q->is_urgent) continue;
            if ($urgentType === 'quick_task' && (int)$q->id === (int)$urgentId) continue;

            $candidates->push([
                'item' => $q,
                'type' => 'quick_task',
                'score' => 20, // أولوية ترحيل عالية للمهام السريعة قبل بوستات النشر الرسمية
            ]);
        }

        // 3. تصفية منشورات الخطط
        foreach ($schedule['plan_posts'] as $p) {
            if ($p->is_urgent) continue;
            if ($urgentType === 'plan_post' && (int)$p->id === (int)$urgentId) continue;

            // قفل أمان موعد النشر
            if ($p->target_date) {
                $publishDate = Carbon::parse($p->target_date)->startOfDay();
                if ($nextWorkingDay->startOfDay()->gte($publishDate)) {
                    continue;
                }
            }

            $score = 40; // بوستات النشر
            $candidates->push([
                'item' => $p,
                'type' => 'plan_post',
                'score' => $score,
            ]);
        }

        if ($candidates->isEmpty()) {
            return null;
        }

        // الأقل في Score يرحل أولاً
        return $candidates->sortBy('score')->first();
    }

    /**
     * استخراج بيانات لوحة اليوم (الشريط الزمني الأفقي الاستعراضي)
     */
    public function getTodayTimelineBoard(int $userId, string $dateString, bool $isManager = false): array
    {
        $targetDate = Carbon::parse($dateString)->toDateString();
        $targetCarbon = Carbon::parse($dateString);

        // أيام وأشهر عربية لضمان العرض السليم
        $arabicDays = ['Sunday' => 'الأحد', 'Monday' => 'الإثنين', 'Tuesday' => 'الثلاثاء', 'Wednesday' => 'الأربعاء', 'Thursday' => 'الخميس', 'Friday' => 'الجمعة', 'Saturday' => 'السبت'];
        $arabicMonths = [1 => 'يناير', 2 => 'فبراير', 3 => 'مارس', 4 => 'أبريل', 5 => 'مايو', 6 => 'يونيو', 7 => 'يوليو', 8 => 'أغسطس', 9 => 'سبتمبر', 10 => 'أكتوبر', 11 => 'نوفمبر', 12 => 'ديسمبر'];
        $dayName = $arabicDays[$targetCarbon->format('l')] ?? $targetCarbon->format('l');
        $monthName = $arabicMonths[(int)$targetCarbon->format('n')] ?? $targetCarbon->format('F');
        $dateFormatted = "{$dayName}، {$targetCarbon->format('j')} {$monthName} {$targetCarbon->format('Y')}";

        $user = User::with('departments:id,name,weekend_days')->find($userId);

        // جلب الإجازات المعتمدة في تاريخ اليوم لإبرازها في لوحة اليوم
        $activeLeavesByUser = collect();
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('leave_requests')) {
                $activeLeavesByUser = \App\Modules\Leaves\Models\LeaveRequest::query()
                    ->with('leaveType:id,name,color')
                    ->where('status', \App\Modules\Leaves\Enums\LeaveRequestStatus::APPROVED->value)
                    ->whereDate('start_date', '<=', $targetDate)
                    ->whereDate('end_date', '>=', $targetDate)
                    ->get()
                    ->keyBy('user_id');
            }
        } catch (\Throwable $e) {
            $activeLeavesByUser = collect();
        }

        $overloadThresholdPct = (float) app(\App\Services\SettingService::class)->get('overload_threshold_percentage', 100);

        // قائمة الموظفين للمدير للتنقل والفلترة السريعة مع مؤشرات الحِمل اليومي
        $employeesList = [];
        if ($isManager) {
            $employees = User::unarchived()->with('departments:id,name,weekend_days')
                ->where('role', 'employee')
                ->orderBy('name')
                ->get(['id', 'name', 'job_title', 'role', 'daily_work_hours', 'working_days', 'work_start_day', 'work_end_day']);

            if ($user && !$employees->contains('id', $user->id)) {
                $employees->prepend($user);
            }

            $empDayLoads = $this->computeUsersDayLoads($employees, $targetDate, $overloadThresholdPct);

            foreach ($employees as $emp) {
                $load = $empDayLoads[$emp->id] ?? [
                    'total_hours_today' => 0.0,
                    'max_daily_capacity' => $this->getUserDailyCapacity($emp),
                    'free_capacity_hours' => $this->getUserDailyCapacity($emp),
                    'capacity_percentage' => 0,
                    'is_overloaded' => false,
                    'is_working_day' => $emp->isWorkingDay($targetDate),
                ];

                $employeesList[] = [
                    'id' => $emp->id,
                    'name' => $emp->name,
                    'job_title' => $emp->job_title ?? 'عضو فريق',
                    'role' => is_object($emp->role) ? $emp->role->value : $emp->role,
                    'is_selected' => ($emp->id === $userId),
                    'is_on_leave' => $activeLeavesByUser->has($emp->id),
                    'is_working_day' => $load['is_working_day'],
                    'total_hours_today' => $load['total_hours_today'],
                    'max_daily_capacity' => $load['max_daily_capacity'],
                    'free_capacity_hours' => $load['free_capacity_hours'],
                    'capacity_percentage' => $load['capacity_percentage'],
                    'is_overloaded' => $load['is_overloaded'],
                ];
            }
        }

        // 1. جلب التخصيصات اليومية
        $dayAllocations = TaskWorkloadAllocation::where('user_id', $userId)
            ->whereDate('work_date', $targetDate)
            ->get()
            ->keyBy(fn($a) => "{$a->allocatable_type}_{$a->allocatable_id}");

        // 2. جلب بوستات الخطط
        $planPosts = PlanPost::operationalActive()
            ->with(['plan.client'])
            ->where('designer_id', $userId)
            ->where(function ($q) use ($targetDate) {
                $q->whereDate('deadline', $targetDate)
                  ->orWhere(function ($sub) use ($targetDate) {
                      $sub->whereNull('deadline')->whereDate('target_date', $targetDate);
                  });
            })
            ->get();

        // 3. جلب مهام المشاريع
        $tasks = Task::whereProjectActive()
            ->with('project')
            ->where('assigned_to', $userId)
            ->whereDate('due_date', $targetDate)
            ->get();

        // 4. جلب المهام السريعة
        $quickTasks = QuickTask::active()
            ->with(['creator', 'assignee'])
            ->where('assigned_to', $userId)
            ->whereDate('deadline', $targetDate)
            ->get();

        // 5. دمج المهام التي لديها تخصيص صريح مسجل لليوم
        foreach ($dayAllocations as $alloc) {
            $type = $alloc->allocatable_type;
            $id = (int) $alloc->allocatable_id;
            if ($type === 'plan_post' && !$planPosts->contains('id', $id)) {
                $p = PlanPost::operationalActive()->with(['plan.client'])->find($id);
                if ($p) $planPosts->push($p);
            } elseif ($type === 'task' && !$tasks->contains('id', $id)) {
                $t = Task::whereProjectActive()->with('project')->find($id);
                if ($t) $tasks->push($t);
            } elseif ($type === 'quick_task' && !$quickTasks->contains('id', $id)) {
                $q = QuickTask::active()->with(['creator', 'assignee'])->find($id);
                if ($q) $quickTasks->push($q);
            }
        }

        // تجميع كافة التخصيصات للعناصر المرشحة في استعلام واحد (منع N+1)
        $allocsByItem = $this->batchLoadItemAllocations($userId, $planPosts, $tasks, $quickTasks);

        $rawItems = collect();
        $shiftsAlerts = [];
        $countedShiftedKeys = [];
        $totalHours = 0.0;
        $completedHours = 0.0;
        $shiftedInHours = 0.0;
        $shiftedOutHours = 0.0;
        $sourceOrder = 0;

        $collector = function ($item, string $type) use (
            $targetDate, $dayAllocations, $allocsByItem, &$rawItems, &$shiftsAlerts, &$countedShiftedKeys,
            &$totalHours, &$completedHours, &$shiftedInHours, &$shiftedOutHours, &$sourceOrder
        ) {
            $totalEst = $this->getItemEstimatedHours($item, $type);
            $allocKey = "{$type}_{$item->id}";
            $alloc = $dayAllocations->get($allocKey);
            $itemAllocs = $allocsByItem->get($allocKey, collect());

            if ($alloc) {
                $todayHours = round((float) $alloc->allocated_hours, 2);
                $shiftedFrom = $alloc->shifted_from_date ? Carbon::parse($alloc->shifted_from_date)->toDateString() : null;
                $shiftReason = $alloc->shift_reason;
            } else {
                $otherAllocSum = (float) $itemAllocs
                    ->filter(fn ($a) => Carbon::parse($a->work_date)->toDateString() !== $targetDate)
                    ->sum('allocated_hours');
                $todayHours = max(0.0, round($totalEst - $otherAllocSum, 2));
                $shiftedFrom = null;
                $shiftReason = $item->displaced_reason;
            }

            $futureAllocs = $itemAllocs
                ->filter(fn ($a) => Carbon::parse($a->work_date)->toDateString() > $targetDate)
                ->sortBy('work_date')
                ->values();

            $shiftedToFuture = round((float) $futureAllocs->sum('allocated_hours'), 2);
            $primaryFutureAlloc = $futureAllocs->first();
            $primaryFutureDate = $primaryFutureAlloc ? Carbon::parse($primaryFutureAlloc->work_date)->toDateString() : null;
            $shiftedTargets = $futureAllocs->map(fn ($a) => [
                'date' => Carbon::parse($a->work_date)->toDateString(),
                'hours' => round((float) $a->allocated_hours, 2),
            ])->values()->all();

            // إذا لم يكن لها ساعات اليوم ولم يكن هناك تشفيت للمستقبل، نتخطاها
            if ($todayHours <= 0 && $shiftedToFuture <= 0) {
                return;
            }

            $isPartiallyShifted = ($shiftedToFuture > 0);
            $isShiftedToToday = ($shiftedFrom !== null);
            $itemTitle = $this->getItemTitle($item, $type);

            // تتبع وتسجيل تنبيهات التشفيت لليوم
            if ($isShiftedToToday && $todayHours > 0) {
                $shiftedInHours += $todayHours;
                $countedShiftedKeys[$allocKey] = true;
                $shiftsAlerts[] = [
                    'id' => "shift_in_{$type}_{$item->id}",
                    'type' => 'shifted_in',
                    'task_type' => $type,
                    'task_id' => $item->id,
                    'title' => $itemTitle,
                    'hours' => $todayHours,
                    'from_date' => $shiftedFrom,
                    'to_date' => $targetDate,
                    'target_date' => $targetDate,
                    'reason' => $shiftReason ?: 'تم ترحيل ساعات المهمة إلى جدول أعمال اليوم',
                ];
            }

            if ($isPartiallyShifted) {
                $shiftedOutHours += $shiftedToFuture;
                $countedShiftedKeys[$allocKey] = true;
                $outReason = $primaryFutureAlloc?->shift_reason ?: $shiftReason ?: 'تم تشفيت ساعات من المهمة ليوم عمل آخر';
                $shiftsAlerts[] = [
                    'id' => "shift_out_{$type}_{$item->id}",
                    'type' => 'shifted_out',
                    'task_type' => $type,
                    'task_id' => $item->id,
                    'title' => $itemTitle,
                    'hours' => $shiftedToFuture,
                    'from_date' => $targetDate,
                    'to_date' => $primaryFutureDate,
                    'target_date' => $primaryFutureDate,
                    'shifted_targets' => $shiftedTargets,
                    'is_full_shift' => ($todayHours <= 0),
                    'reason' => $outReason,
                ];
            }

            // العناصر التي تم تشفيت جميع ساعاتها للمستقبل تبقى في التنبيهات فقط ولا تشغل وقتاً وهمياً في التايم لاين اليومي
            if ($todayHours <= 0) {
                return;
            }

            $isCompleted = $this->isItemCompleted($item, $type);
            $status = $this->normalizeBoardItemStatus($item, $type, $isCompleted);

            if ($isCompleted) {
                $completedHours += $todayHours;
            }
            $totalHours += $todayHours;

            $subtitle = '';
            $clientName = '';
            if ($type === 'plan_post') {
                $clientName = $item->plan?->client?->name ?? '';
                $subtitle = $item->plan?->name ?? $item->plan?->title ?? ($clientName ? "خطة: {$clientName}" : '');
            } elseif ($type === 'task') {
                $subtitle = $item->project?->name ? "مشروع: {$item->project->name}" : '';
            } elseif ($type === 'quick_task') {
                $subtitle = $item->creator ? "بواسطة: {$item->creator->name}" : 'توجيه سريع';
            }

            $rawItems->push([
                'id' => $item->id,
                'unique_key' => $allocKey,
                'source_order' => $sourceOrder++,
                'task_type' => $type,
                'type_label' => $type === 'plan_post' ? 'منشور خطة' : ($type === 'task' ? 'مهمة مشروع' : 'مهمة سريعة'),
                'title' => $item->title ?? $itemTitle,
                'subtitle' => $subtitle,
                'client_name' => $clientName,
                'status' => $status,
                'is_completed' => $isCompleted,
                'allocated_hours_today' => $todayHours,
                'total_estimated_hours' => $totalEst,
                'shifted_hours_to_future' => $shiftedToFuture,
                'is_partially_shifted' => $isPartiallyShifted,
                'is_shifted_to_today' => $isShiftedToToday,
                'shifted_from_date' => $shiftedFrom,
                'shifted_to_date' => $primaryFutureDate,
                'shifted_targets' => $shiftedTargets,
                'restore_target_date' => $isShiftedToToday ? $targetDate : $primaryFutureDate,
                'shift_reason' => $shiftReason,
                'is_urgent' => (bool) ($item->is_urgent ?? false),
                'voice_record_url' => $item->voice_record_url ?? null,
                'attachment_url' => $item->attachment_url ?? null,
                'description' => $item->description ?? $item->content_text ?? null,
                'post_type' => $item->post_type ?? null,
                'deadline' => $item->deadline ?? $item->due_date ?? null,
                'publish_date' => ($type === 'plan_post' && $item->target_date) ? Carbon::parse($item->target_date)->toDateString() : null,
                'project_end_date' => ($type === 'task' && $item->project?->end_date) ? Carbon::parse($item->project->end_date)->toDateString() : null,
                'content_plan_id' => $type === 'plan_post' ? ($item->content_plan_id ?? $item->plan_id ?? $item->plan?->id) : null,
                'project_id' => $type === 'task' ? ($item->project_id ?? $item->project?->id) : null,
            ]);
        };

        foreach ($planPosts as $p) $collector($p, 'plan_post');
        foreach ($tasks as $t) $collector($t, 'task');
        foreach ($quickTasks as $q) $collector($q, 'quick_task');

        $shiftedTasksCount = count($countedShiftedKeys);

        // ترتيب الشريط الزمني: المنجز أولاً من بداية الدوام ليظل الوقت الجاري دقيقاً، ثم العاجل فالمرفوض فالجاري فالمنتظر
        $sortedItems = $rawItems->sort(function ($a, $b) {
            if ($a['is_completed'] !== $b['is_completed']) {
                return $a['is_completed'] ? -1 : 1;
            }
            if ($a['is_urgent'] !== $b['is_urgent']) {
                return $a['is_urgent'] ? -1 : 1;
            }
            $aRejected = ($a['status'] === 'rejected');
            $bRejected = ($b['status'] === 'rejected');
            if ($aRejected !== $bRejected) {
                return $aRejected ? -1 : 1;
            }
            $aInProg = ($a['status'] === 'in_progress');
            $bInProg = ($b['status'] === 'in_progress');
            if ($aInProg !== $bInProg) {
                return $aInProg ? -1 : 1;
            }
            return $a['source_order'] <=> $b['source_order'];
        })->values();

        // حساب التقسيم الزمني التقديري لساعات اليوم (Roadmap Timeline) بناءً على وقت بدء دوام الموظف
        $startTimeStr = ($user && $user->work_start_time) ? substr($user->work_start_time, 0, 5) : '09:00';
        $startWork = Carbon::parse($targetDate . ' ' . $startTimeStr . ':00');
        $runningClock = $startWork->copy();
        $now = Carbon::now();
        $isToday = ($targetDate === $now->toDateString());

        $timelineItems = [];
        foreach ($sortedItems as $index => $itemData) {
            $durationMins = max(15, (int) round($itemData['allocated_hours_today'] * 60));
            $slotStart = $runningClock->copy();
            $slotEnd = $runningClock->copy()->addMinutes($durationMins);
            $runningClock->addMinutes($durationMins);

            $isCurrent = ($isToday && !$itemData['is_completed'] && $now->greaterThanOrEqualTo($slotStart) && $now->lessThan($slotEnd));

            $formatArabicTime = function (Carbon $c) {
                $hour = $c->format('g');
                $min = $c->format('i');
                $period = $c->format('A') === 'AM' ? 'ص' : 'م';
                return "{$hour}:{$min} {$period}";
            };

            unset($itemData['source_order']);
            $itemData['order_index'] = $index + 1;
            $itemData['start_time'] = $slotStart->format('H:i');
            $itemData['end_time'] = $slotEnd->format('H:i');
            $itemData['start_time_label'] = $formatArabicTime($slotStart);
            $itemData['end_time_label'] = $formatArabicTime($slotEnd);
            $itemData['time_slot_label'] = "{$formatArabicTime($slotStart)} - {$formatArabicTime($slotEnd)}";
            $itemData['duration_label'] = "{$itemData['allocated_hours_today']} س";
            $itemData['is_current_slot'] = $isCurrent;

            $timelineItems[] = $itemData;
        }

        $roundedTotal = round($totalHours, 2);
        $roundedCompleted = round($completedHours, 2);
        $remainingHours = max(0.0, round($roundedTotal - $roundedCompleted, 2));

        $userCapacity = $this->getUserDailyCapacity($user);
        $freeCapacityHours = max(0.0, round($userCapacity - $roundedTotal, 2));
        $capacityPercentage = $userCapacity > 0 ? (int) round(($roundedTotal / $userCapacity) * 100) : 0;
        $nextWorkingDay = $this->getNextWorkingDay($targetCarbon, $user)->toDateString();
        $isWorkingDayToday = $user ? $user->isWorkingDay($targetDate) : true;
        $effectiveSchedule = $user ? $user->getEffectiveSchedule() : ['working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday']];
        $activeLeave = $user ? $activeLeavesByUser->get($user->id) : null;
        $overdueCarryover = $isToday
            ? $this->buildOverdueCarryover($userId, $targetDate)
            : ['count' => 0, 'total_hours' => 0.0, 'items' => []];

        ['week_strip' => $weekStrip, 'shift_target_days' => $shiftTargetDays] = $user
            ? $this->buildWeekStripAndShiftTargets($user, $targetCarbon, $overloadThresholdPct, $arabicDays, $arabicMonths, $roundedTotal)
            : ['week_strip' => [], 'shift_target_days' => []];

        if ($isManager) {
            foreach ($employeesList as &$empRow) {
                if ((int) $empRow['id'] === $userId) {
                    $empRow['total_hours_today'] = $roundedTotal;
                    $empRow['max_daily_capacity'] = $userCapacity;
                    $empRow['free_capacity_hours'] = $freeCapacityHours;
                    $empRow['capacity_percentage'] = $capacityPercentage;
                    $empRow['is_overloaded'] = ($roundedTotal > ($userCapacity * ($overloadThresholdPct / 100.0)));
                    $empRow['is_working_day'] = $isWorkingDayToday;
                    break;
                }
            }
            unset($empRow);
        }

        return [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->name,
                'job_title' => $user->job_title ?? 'عضو فريق',
                'role' => is_object($user->role) ? $user->role->value : $user->role,
                'phone' => $user->phone ?? null,
                'work_start_day' => $user->work_start_day ?? 'saturday',
                'work_end_day' => $user->work_end_day ?? 'thursday',
                'working_days' => $effectiveSchedule['working_days'],
                'work_start_time' => $user->work_start_time ? substr($user->work_start_time, 0, 5) : '09:00',
                'work_end_time' => $user->work_end_time ? substr($user->work_end_time, 0, 5) : '17:00',
                'daily_work_hours' => $userCapacity,
            ] : null,
            'active_leave' => $activeLeave ? [
                'id' => $activeLeave->id,
                'request_number' => $activeLeave->request_number,
                'leave_type_name' => $activeLeave->leaveType?->name ?? 'إجازة معتمدة',
                'leave_type_color' => $activeLeave->leaveType?->color ?? '#38bdf8',
                'start_date' => $activeLeave->start_date?->format('Y-m-d'),
                'end_date' => $activeLeave->end_date?->format('Y-m-d'),
                'is_half_day' => (bool) $activeLeave->is_half_day,
                'half_day_period_label' => $activeLeave->half_day_period?->labelAr(),
            ] : null,
            'employees_list' => $employeesList,
            'is_manager' => $isManager,
            'date' => $targetDate,
            'date_formatted' => $dateFormatted,
            'stats' => [
                'total_hours_today' => $roundedTotal,
                'completed_hours' => $roundedCompleted,
                'remaining_hours' => $remainingHours,
                'free_capacity_hours' => $freeCapacityHours,
                'max_daily_capacity' => $userCapacity,
                'capacity_percentage' => $capacityPercentage,
                'overload_hours' => max(0.0, round($roundedTotal - $userCapacity, 2)),
                'is_overloaded' => ($roundedTotal > ($userCapacity * ($overloadThresholdPct / 100.0))),
                'is_working_day_today' => $isWorkingDayToday,
                'is_on_leave_today' => (bool) $activeLeave,
                'next_working_day' => $nextWorkingDay,
                'total_tasks_count' => count($timelineItems),
                'completed_tasks_count' => count(array_filter($timelineItems, fn($t) => $t['is_completed'])),
                'in_progress_tasks_count' => count(array_filter($timelineItems, fn($t) => $t['status'] === 'in_progress')),
                'pending_tasks_count' => count(array_filter($timelineItems, fn($t) => $t['status'] === 'pending')),
                'rejected_tasks_count' => count(array_filter($timelineItems, fn($t) => $t['status'] === 'rejected')),
                'shifted_tasks_count' => $shiftedTasksCount,
                'shifted_in_hours' => round($shiftedInHours, 2),
                'shifted_out_hours' => round($shiftedOutHours, 2),
            ],
            'shifts_alerts' => $shiftsAlerts,
            'overdue_carryover' => $overdueCarryover,
            'week_strip' => $weekStrip,
            'shift_target_days' => $shiftTargetDays,
            'timeline_items' => $timelineItems,
        ];
    }

    /**
     * تجميع كل تخصيصات الساعات لمجموعات العناصر باستعلام واحد لمنع N+1
     */
    protected function batchLoadItemAllocations(int $userId, $planPosts, $tasks, $quickTasks)
    {
        $postIds = $planPosts->pluck('id')->filter()->unique()->values()->all();
        $taskIds = $tasks->pluck('id')->filter()->unique()->values()->all();
        $quickTaskIds = $quickTasks->pluck('id')->filter()->unique()->values()->all();

        if (empty($postIds) && empty($taskIds) && empty($quickTaskIds)) {
            return collect();
        }

        return TaskWorkloadAllocation::where('user_id', $userId)
            ->where(function ($q) use ($postIds, $taskIds, $quickTaskIds) {
                if (!empty($postIds)) {
                    $q->orWhere(fn ($sub) => $sub->where('allocatable_type', 'plan_post')->whereIn('allocatable_id', $postIds));
                }
                if (!empty($taskIds)) {
                    $q->orWhere(fn ($sub) => $sub->where('allocatable_type', 'task')->whereIn('allocatable_id', $taskIds));
                }
                if (!empty($quickTaskIds)) {
                    $q->orWhere(fn ($sub) => $sub->where('allocatable_type', 'quick_task')->whereIn('allocatable_id', $quickTaskIds));
                }
            })
            ->orderBy('work_date')
            ->get()
            ->groupBy(fn ($a) => "{$a->allocatable_type}_{$a->allocatable_id}");
    }

    /**
     * توحيد تسمية حالة المهمة بين العربية والإنجليزية لعناصر لوحة اليوم
     */
    protected function normalizeBoardItemStatus($item, string $type, bool $isCompleted): string
    {
        $raw = mb_strtolower(trim((string) ($item->status ?? 'pending')));

        if ($type === 'plan_post' && ($item->manager_review_status === 'مرفوض' || $item->review_status === 'مرفوض')) {
            return 'rejected';
        }
        if (in_array($raw, ['rejected', 'مرفوض', 'مرفوضة'], true)) {
            return 'rejected';
        }
        if ($isCompleted) {
            return 'completed';
        }
        if (in_array($raw, ['in_progress', 'جاري التنفيذ', 'قيد التنفيذ'], true)) {
            return 'in_progress';
        }
        if (in_array($raw, ['under_review', 'تحت المراجعة', 'قيد المراجعة', 'بانتظار المراجعة'], true)) {
            return 'under_review';
        }

        return 'pending';
    }

    /**
     * حصر المهام والمنشورات المتأخرة غير المجدولة بعد في اليوم الحالي أو المستقبل
     */
    protected function buildOverdueCarryover(int $userId, string $todayStr): array
    {
        $overduePosts = PlanPost::operationalActive()
            ->with(['plan.client'])
            ->where('designer_id', $userId)
            ->whereNull('final_delivered_at')
            ->where(function ($q) {
                $q->whereNull('delivered_at')
                  ->orWhere('manager_review_status', 'مرفوض')
                  ->orWhere('review_status', 'مرفوض');
            })
            ->where(function ($q) {
                $q->whereNull('actual_publish_status')
                  ->orWhere('actual_publish_status', '!=', 'تم النشر');
            })
            ->where(function ($q) use ($todayStr) {
                $q->where(fn ($sub) => $sub->whereNotNull('deadline')->whereDate('deadline', '<', $todayStr))
                  ->orWhere(fn ($sub) => $sub->whereNull('deadline')->whereNotNull('target_date')->whereDate('target_date', '<', $todayStr));
            })
            ->get();

        $overdueTasks = Task::whereProjectActive()
            ->with('project')
            ->where('assigned_to', $userId)
            ->where('status', '!=', 'completed')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', $todayStr)
            ->get();

        $overdueQuickTasks = QuickTask::active()
            ->with(['creator'])
            ->where('assigned_to', $userId)
            ->where('status', '!=', 'completed')
            ->whereNotNull('deadline')
            ->whereDate('deadline', '<', $todayStr)
            ->get();

        $allocsByItem = $this->batchLoadItemAllocations($userId, $overduePosts, $overdueTasks, $overdueQuickTasks);
        $todayCarbon = Carbon::parse($todayStr)->startOfDay();
        $items = collect();

        $collectOverdue = function ($item, string $type) use ($todayStr, $todayCarbon, $allocsByItem, &$items) {
            $totalEst = $this->getItemEstimatedHours($item, $type);
            $allocKey = "{$type}_{$item->id}";
            $scheduledFromTodayHours = (float) $allocsByItem->get($allocKey, collect())
                ->filter(fn ($a) => Carbon::parse($a->work_date)->toDateString() >= $todayStr)
                ->sum('allocated_hours');

            $remainingOverdueHours = max(0.0, round($totalEst - $scheduledFromTodayHours, 2));
            if ($remainingOverdueHours <= 0) {
                return;
            }

            $originDate = null;
            if ($type === 'plan_post') {
                $originDate = $item->deadline
                    ? Carbon::parse($item->deadline)->toDateString()
                    : ($item->target_date ? Carbon::parse($item->target_date)->toDateString() : $todayStr);
            } elseif ($type === 'task') {
                $originDate = Carbon::parse($item->due_date)->toDateString();
            } else {
                $originDate = Carbon::parse($item->deadline)->toDateString();
            }

            $daysOverdue = max(1, (int) Carbon::parse($originDate)->startOfDay()->diffInDays($todayCarbon));

            $subtitle = '';
            $route = '/today-board';
            if ($type === 'plan_post') {
                $clientName = $item->plan?->client?->name ?? '';
                $subtitle = $item->plan?->name ?? $item->plan?->title ?? ($clientName ? "خطة: {$clientName}" : '');
                $route = $item->content_plan_id ? "/plan-board/{$item->content_plan_id}?postId={$item->id}" : '/my-tasks';
            } elseif ($type === 'task') {
                $subtitle = $item->project?->name ? "مشروع: {$item->project->name}" : '';
                $route = $item->project_id ? "/projects/{$item->project_id}?task_id={$item->id}" : '/projects';
            } else {
                $subtitle = $item->creator ? "بواسطة: {$item->creator->name}" : 'مهمة سريعة';
                $route = "/quick-tasks?task_id={$item->id}";
            }

            $items->push([
                'id' => $item->id,
                'unique_key' => $allocKey,
                'task_type' => $type,
                'type_label' => $type === 'plan_post' ? 'منشور خطة' : ($type === 'task' ? 'مهمة مشروع' : 'مهمة سريعة'),
                'title' => $item->title ?? $this->getItemTitle($item, $type),
                'subtitle' => $subtitle,
                'status' => $this->normalizeBoardItemStatus($item, $type, false),
                'is_urgent' => (bool) ($item->is_urgent ?? false),
                'overdue_hours' => $remainingOverdueHours,
                'total_estimated_hours' => round($totalEst, 2),
                'origin_date' => $originDate,
                'days_overdue' => $daysOverdue,
                'content_plan_id' => $type === 'plan_post' ? ($item->content_plan_id ?? $item->plan?->id) : null,
                'project_id' => $type === 'task' ? ($item->project_id ?? $item->project?->id) : null,
                'route' => $route,
            ]);
        };

        foreach ($overduePosts as $p) $collectOverdue($p, 'plan_post');
        foreach ($overdueTasks as $t) $collectOverdue($t, 'task');
        foreach ($overdueQuickTasks as $q) $collectOverdue($q, 'quick_task');

        $sorted = $items->sort(function ($a, $b) {
            if ($a['is_urgent'] !== $b['is_urgent']) {
                return $a['is_urgent'] ? -1 : 1;
            }
            if (($a['status'] === 'rejected') !== ($b['status'] === 'rejected')) {
                return $a['status'] === 'rejected' ? -1 : 1;
            }
            return $b['days_overdue'] <=> $a['days_overdue'];
        })->values();

        return [
            'count' => $sorted->count(),
            'total_hours' => round((float) $sorted->sum('overdue_hours'), 2),
            'items' => $sorted->take(20)->all(),
        ];
    }

    /**
     * حساب الساعات المقدرة لمنشور خطة باستخدام قائمة تقديرات محملة مسبقاً
     */
    public function resolvePostEstimatedHoursFast(PlanPost $post, $estimates = null): float
    {
        $estimates = $estimates ?? PlanItemEstimate::all(['name', 'estimated_hours']);
        if ($post->estimated_hours && $post->estimated_hours > 0) {
            return (float) $post->estimated_hours;
        }

        if (!empty($post->post_type)) {
            $trimmedType = trim((string) $post->post_type);
            $lowerType = strtolower($trimmedType);

            $exact = $estimates->first(fn ($e) => strtolower(trim((string) $e->name)) === $lowerType);
            if ($exact && $exact->estimated_hours > 0) {
                return (float) $exact->estimated_hours;
            }

            $partial = $estimates->first(fn ($e) => str_contains(strtolower((string) $e->name), $lowerType));
            if ($partial && $partial->estimated_hours > 0) {
                return (float) $partial->estimated_hours;
            }

            if (str_contains($lowerType, 'video') || str_contains($lowerType, 'reels') || str_contains($lowerType, 'shorts') || str_contains($post->post_type, 'فيديو')) {
                return 4.0;
            }
            if (str_contains($lowerType, 'carousel') || str_contains($post->post_type, 'كاروسيل')) {
                return 2.5;
            }
            if (str_contains($lowerType, 'motion') || str_contains($post->post_type, 'موشن')) {
                return 5.0;
            }
            if (str_contains($lowerType, 'story') || str_contains($post->post_type, 'ستوري')) {
                return 1.0;
            }
        }

        return 2.0;
    }

    /**
     * حساب ملخص الحِمل اليومي لقائمة موظفين في تاريخ محدد باستعلامات مجمّعة (بدون N+1)
     */
    protected function computeUsersDayLoads($users, string $targetDate, float $overloadThresholdPct): array
    {
        $userIds = $users->pluck('id')->filter()->unique()->values()->all();
        if (empty($userIds)) {
            return [];
        }

        $estimates = PlanItemEstimate::all(['name', 'estimated_hours']);

        $dayAllocs = TaskWorkloadAllocation::whereIn('user_id', $userIds)
            ->whereDate('work_date', $targetDate)
            ->get();

        $dayAllocsByUserKey = $dayAllocs->groupBy(fn ($a) => "{$a->user_id}_{$a->allocatable_type}_{$a->allocatable_id}");

        $posts = PlanPost::operationalActive()
            ->whereIn('designer_id', $userIds)
            ->where(function ($q) use ($targetDate) {
                $q->whereDate('deadline', $targetDate)
                  ->orWhere(fn ($sub) => $sub->whereNull('deadline')->whereDate('target_date', $targetDate));
            })
            ->get(['id', 'designer_id', 'estimated_hours', 'post_type']);

        $tasks = Task::whereProjectActive()
            ->whereIn('assigned_to', $userIds)
            ->whereDate('due_date', $targetDate)
            ->get(['id', 'assigned_to', 'estimated_hours']);

        $quickTasks = QuickTask::active()
            ->whereIn('assigned_to', $userIds)
            ->whereDate('deadline', $targetDate)
            ->get(['id', 'assigned_to', 'estimated_hours']);

        // جلب أي عناصر لها تخصيص صريح في اليوم (shifted_in) وليست ضمن نتائج التاريخ الأصلي
        $postIds = $posts->pluck('id')->all();
        $taskIds = $tasks->pluck('id')->all();
        $quickTaskIds = $quickTasks->pluck('id')->all();

        $missingPostIds = $dayAllocs->where('allocatable_type', 'plan_post')->pluck('allocatable_id')->diff($postIds)->values()->all();
        $missingTaskIds = $dayAllocs->where('allocatable_type', 'task')->pluck('allocatable_id')->diff($taskIds)->values()->all();
        $missingQtIds = $dayAllocs->where('allocatable_type', 'quick_task')->pluck('allocatable_id')->diff($quickTaskIds)->values()->all();

        if (!empty($missingPostIds)) {
            $posts = $posts->concat(PlanPost::operationalActive()->whereIn('id', $missingPostIds)->get(['id', 'designer_id', 'estimated_hours', 'post_type']));
        }
        if (!empty($missingTaskIds)) {
            $tasks = $tasks->concat(Task::whereProjectActive()->whereIn('id', $missingTaskIds)->get(['id', 'assigned_to', 'estimated_hours']));
        }
        if (!empty($missingQtIds)) {
            $quickTasks = $quickTasks->concat(QuickTask::active()->whereIn('id', $missingQtIds)->get(['id', 'assigned_to', 'estimated_hours']));
        }

        $activePostIds = $posts->pluck('id')->flip();
        $activeTaskIds = $tasks->pluck('id')->flip();
        $activeQtIds = $quickTasks->pluck('id')->flip();

        $otherAllocs = TaskWorkloadAllocation::whereIn('user_id', $userIds)
            ->whereDate('work_date', '!=', $targetDate)
            ->where(function ($q) use ($activePostIds, $activeTaskIds, $activeQtIds) {
                if ($activePostIds->isNotEmpty()) {
                    $q->orWhere(fn ($s) => $s->where('allocatable_type', 'plan_post')->whereIn('allocatable_id', $activePostIds->keys()->all()));
                }
                if ($activeTaskIds->isNotEmpty()) {
                    $q->orWhere(fn ($s) => $s->where('allocatable_type', 'task')->whereIn('allocatable_id', $activeTaskIds->keys()->all()));
                }
                if ($activeQtIds->isNotEmpty()) {
                    $q->orWhere(fn ($s) => $s->where('allocatable_type', 'quick_task')->whereIn('allocatable_id', $activeQtIds->keys()->all()));
                }
            })
            ->get()
            ->groupBy(fn ($a) => "{$a->user_id}_{$a->allocatable_type}_{$a->allocatable_id}");

        $hoursByUser = array_fill_keys($userIds, 0.0);

        $accumulateItem = function (int $uId, string $type, int $itemId, float $totalEst) use ($dayAllocsByUserKey, $otherAllocs, &$hoursByUser) {
            $key = "{$uId}_{$type}_{$itemId}";
            $allocGroup = $dayAllocsByUserKey->get($key);
            if ($allocGroup && $allocGroup->isNotEmpty()) {
                $hoursByUser[$uId] += (float) $allocGroup->first()->allocated_hours;
                return;
            }
            $otherSum = (float) ($otherAllocs->get($key)?->sum('allocated_hours') ?? 0.0);
            $hoursByUser[$uId] += max(0.0, round($totalEst - $otherSum, 2));
        };

        $seenKeys = [];
        foreach ($posts as $p) {
            if ($p->designer_id && isset($hoursByUser[(int) $p->designer_id])) {
                $seenKeys["{$p->designer_id}_plan_post_{$p->id}"] = true;
                $accumulateItem((int) $p->designer_id, 'plan_post', (int) $p->id, $this->resolvePostEstimatedHoursFast($p, $estimates));
            }
        }
        foreach ($tasks as $t) {
            if ($t->assigned_to && isset($hoursByUser[(int) $t->assigned_to])) {
                $seenKeys["{$t->assigned_to}_task_{$t->id}"] = true;
                $accumulateItem((int) $t->assigned_to, 'task', (int) $t->id, $this->getTaskEstimatedHours($t));
            }
        }
        foreach ($quickTasks as $q) {
            if ($q->assigned_to && isset($hoursByUser[(int) $q->assigned_to])) {
                $seenKeys["{$q->assigned_to}_quick_task_{$q->id}"] = true;
                $accumulateItem((int) $q->assigned_to, 'quick_task', (int) $q->id, $this->getQuickTaskEstimatedHours($q));
            }
        }

        // دعم تخصيصات صريحة لنشاطات مُحالة ليوم محدد حتى لو اختلف المالك المسجل تاريخياً أو لم يُكرر
        foreach ($dayAllocs as $alloc) {
            $k = "{$alloc->user_id}_{$alloc->allocatable_type}_{$alloc->allocatable_id}";
            if (isset($seenKeys[$k])) {
                continue;
            }
            $isActive = match ($alloc->allocatable_type) {
                'plan_post' => $activePostIds->has($alloc->allocatable_id),
                'task' => $activeTaskIds->has($alloc->allocatable_id),
                'quick_task' => $activeQtIds->has($alloc->allocatable_id),
                default => false,
            };
            if ($isActive && isset($hoursByUser[(int) $alloc->user_id])) {
                $seenKeys[$k] = true;
                $hoursByUser[(int) $alloc->user_id] += (float) $alloc->allocated_hours;
            }
        }

        $result = [];
        foreach ($users as $emp) {
            $capacity = $this->getUserDailyCapacity($emp);
            $total = round($hoursByUser[$emp->id] ?? 0.0, 2);
            $result[$emp->id] = [
                'total_hours_today' => $total,
                'max_daily_capacity' => $capacity,
                'free_capacity_hours' => max(0.0, round($capacity - $total, 2)),
                'capacity_percentage' => $capacity > 0 ? (int) round(($total / $capacity) * 100) : 0,
                'is_overloaded' => ($total > ($capacity * ($overloadThresholdPct / 100.0))),
                'is_working_day' => $emp->isWorkingDay($targetDate),
            ];
        }

        return $result;
    }

    /**
     * بناء شريط سعة الأسبوع وأيام الترحيل المرشحة للموظف باستخدام استعلامات مجمعة
     */
    protected function buildWeekStripAndShiftTargets(
        User $user,
        Carbon $targetCarbon,
        float $overloadThresholdPct,
        array $arabicDays,
        array $arabicMonths,
        float $selectedDayTotalHours
    ): array {
        $targetDate = $targetCarbon->toDateString();
        $todayStr = Carbon::today()->toDateString();

        $weekStripDates = [];
        for ($offset = -1; $offset <= 5; $offset++) {
            $weekStripDates[] = $targetCarbon->copy()->addDays($offset)->toDateString();
        }

        $shiftCandidateDates = [];
        for ($offset = 0; $offset <= 14; $offset++) {
            $cand = Carbon::today()->addDays($offset);
            $candStr = $cand->toDateString();
            if ($candStr === $targetDate) {
                continue;
            }
            if ($user->isWorkingDay($cand)) {
                $shiftCandidateDates[] = $candStr;
                if (count($shiftCandidateDates) >= 7) {
                    break;
                }
            }
        }

        $allDates = array_values(array_unique(array_merge($weekStripDates, $shiftCandidateDates)));
        $loadsByDate = $this->computeUserDatesLoads($user, $allDates, $overloadThresholdPct);
        $loadsByDate[$targetDate]['total_hours'] = $selectedDayTotalHours;
        $userCapacity = $this->getUserDailyCapacity($user);
        $loadsByDate[$targetDate]['free_capacity_hours'] = max(0.0, round($userCapacity - $selectedDayTotalHours, 2));
        $loadsByDate[$targetDate]['capacity_percentage'] = $userCapacity > 0 ? (int) round(($selectedDayTotalHours / $userCapacity) * 100) : 0;
        $loadsByDate[$targetDate]['is_overloaded'] = ($selectedDayTotalHours > ($userCapacity * ($overloadThresholdPct / 100.0)));

        $weekStrip = [];
        foreach ($weekStripDates as $d) {
            $c = Carbon::parse($d);
            $load = $loadsByDate[$d];
            $weekStrip[] = [
                'date' => $d,
                'day_name_ar' => $arabicDays[$c->format('l')] ?? $c->format('l'),
                'day_number' => (int) $c->format('j'),
                'month_name_ar' => $arabicMonths[(int) $c->format('n')] ?? $c->format('F'),
                'is_working_day' => $load['is_working_day'],
                'is_on_leave' => $load['is_on_leave'],
                'is_selected' => ($d === $targetDate),
                'is_today' => ($d === $todayStr),
                'is_past' => ($d < $todayStr),
                'total_hours' => $load['total_hours'],
                'max_daily_capacity' => $userCapacity,
                'free_capacity_hours' => $load['free_capacity_hours'],
                'capacity_percentage' => $load['capacity_percentage'],
                'is_overloaded' => $load['is_overloaded'],
            ];
        }

        $shiftTargetDays = [];
        foreach ($shiftCandidateDates as $d) {
            $c = Carbon::parse($d);
            $load = $loadsByDate[$d];
            $dayAr = $arabicDays[$c->format('l')] ?? $c->format('l');
            $monthAr = $arabicMonths[(int) $c->format('n')] ?? $c->format('F');
            $shiftTargetDays[] = [
                'date' => $d,
                'day_name_ar' => $dayAr,
                'label_ar' => "{$dayAr} {$c->format('j')} {$monthAr}",
                'is_on_leave' => $load['is_on_leave'],
                'total_hours' => $load['total_hours'],
                'max_daily_capacity' => $userCapacity,
                'free_capacity_hours' => $load['free_capacity_hours'],
                'capacity_percentage' => $load['capacity_percentage'],
                'is_overloaded' => $load['is_overloaded'],
            ];
        }

        return [
            'week_strip' => $weekStrip,
            'shift_target_days' => $shiftTargetDays,
        ];
    }

    /**
     * حساب سعة وحِمل موظف واحد عبر مصفوفة تواريخ باستعلامات مجمّعة
     */
    protected function computeUserDatesLoads(User $user, array $dates, float $overloadThresholdPct): array
    {
        $minDate = min($dates);
        $maxDate = max($dates);
        $dateSet = array_flip($dates);
        $userId = (int) $user->id;
        $userCapacity = $this->getUserDailyCapacity($user);
        $estimates = PlanItemEstimate::all(['name', 'estimated_hours']);

        // الإجازات المعتمدة المتقاطعة مع النطاق الزمني
        $leaves = collect();
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('leave_requests')) {
                $leaves = \App\Modules\Leaves\Models\LeaveRequest::query()
                    ->where('user_id', $userId)
                    ->where('status', \App\Modules\Leaves\Enums\LeaveRequestStatus::APPROVED->value)
                    ->whereDate('start_date', '<=', $maxDate)
                    ->whereDate('end_date', '>=', $minDate)
                    ->get(['start_date', 'end_date']);
            }
        } catch (\Throwable $e) {
            $leaves = collect();
        }

        $windowAllocs = TaskWorkloadAllocation::where('user_id', $userId)
            ->whereDate('work_date', '>=', $minDate)
            ->whereDate('work_date', '<=', $maxDate)
            ->get();

        $posts = PlanPost::operationalActive()
            ->where('designer_id', $userId)
            ->where(function ($q) use ($minDate, $maxDate) {
                $q->where(fn ($s) => $s->whereNotNull('deadline')->whereDate('deadline', '>=', $minDate)->whereDate('deadline', '<=', $maxDate))
                  ->orWhere(fn ($s) => $s->whereNull('deadline')->whereNotNull('target_date')->whereDate('target_date', '>=', $minDate)->whereDate('target_date', '<=', $maxDate));
            })
            ->get(['id', 'deadline', 'target_date', 'estimated_hours', 'post_type']);

        $tasks = Task::whereProjectActive()
            ->where('assigned_to', $userId)
            ->whereNotNull('due_date')
            ->whereDate('due_date', '>=', $minDate)
            ->whereDate('due_date', '<=', $maxDate)
            ->get(['id', 'due_date', 'estimated_hours']);

        $quickTasks = QuickTask::active()
            ->where('assigned_to', $userId)
            ->whereNotNull('deadline')
            ->whereDate('deadline', '>=', $minDate)
            ->whereDate('deadline', '<=', $maxDate)
            ->get(['id', 'deadline', 'estimated_hours']);

        $missingPostIds = $windowAllocs->where('allocatable_type', 'plan_post')->pluck('allocatable_id')->diff($posts->pluck('id'))->values()->all();
        $missingTaskIds = $windowAllocs->where('allocatable_type', 'task')->pluck('allocatable_id')->diff($tasks->pluck('id'))->values()->all();
        $missingQtIds = $windowAllocs->where('allocatable_type', 'quick_task')->pluck('allocatable_id')->diff($quickTasks->pluck('id'))->values()->all();

        if (!empty($missingPostIds)) {
            $posts = $posts->concat(PlanPost::operationalActive()->whereIn('id', $missingPostIds)->get(['id', 'deadline', 'target_date', 'estimated_hours', 'post_type']));
        }
        if (!empty($missingTaskIds)) {
            $tasks = $tasks->concat(Task::whereProjectActive()->whereIn('id', $missingTaskIds)->get(['id', 'due_date', 'estimated_hours']));
        }
        if (!empty($missingQtIds)) {
            $quickTasks = $quickTasks->concat(QuickTask::active()->whereIn('id', $missingQtIds)->get(['id', 'deadline', 'estimated_hours']));
        }

        $allItemAllocs = $this->batchLoadItemAllocations($userId, $posts, $tasks, $quickTasks);
        $windowAllocsByDate = $windowAllocs->groupBy(fn ($a) => Carbon::parse($a->work_date)->toDateString());

        $activePostSet = $posts->pluck('id')->flip();
        $activeTaskSet = $tasks->pluck('id')->flip();
        $activeQtSet = $quickTasks->pluck('id')->flip();

        $hoursByDate = array_fill_keys($dates, 0.0);
        $countedItemDate = [];

        $addNaturalItem = function (string $type, int $id, string $dateStr, float $totalEst) use ($dateSet, $allItemAllocs, &$hoursByDate, &$countedItemDate) {
            if (!isset($dateSet[$dateStr])) {
                return;
            }
            $key = "{$type}_{$id}";
            $itemAllocs = $allItemAllocs->get($key, collect());
            $explicitForDate = $itemAllocs->first(fn ($a) => Carbon::parse($a->work_date)->toDateString() === $dateStr);

            if ($explicitForDate) {
                $hoursByDate[$dateStr] += (float) $explicitForDate->allocated_hours;
            } else {
                $otherSum = (float) $itemAllocs
                    ->filter(fn ($a) => Carbon::parse($a->work_date)->toDateString() !== $dateStr)
                    ->sum('allocated_hours');
                $hoursByDate[$dateStr] += max(0.0, round($totalEst - $otherSum, 2));
            }
            $countedItemDate["{$dateStr}_{$key}"] = true;
        };

        foreach ($posts as $p) {
            $d = $p->deadline ? Carbon::parse($p->deadline)->toDateString() : ($p->target_date ? Carbon::parse($p->target_date)->toDateString() : null);
            if ($d) {
                $addNaturalItem('plan_post', (int) $p->id, $d, $this->resolvePostEstimatedHoursFast($p, $estimates));
            }
        }
        foreach ($tasks as $t) {
            if ($t->due_date) {
                $addNaturalItem('task', (int) $t->id, Carbon::parse($t->due_date)->toDateString(), $this->getTaskEstimatedHours($t));
            }
        }
        foreach ($quickTasks as $q) {
            if ($q->deadline) {
                $addNaturalItem('quick_task', (int) $q->id, Carbon::parse($q->deadline)->toDateString(), $this->getQuickTaskEstimatedHours($q));
            }
        }

        // إضافة الساعات المرحّلة صراحةً لأي تاريخ داخل النطاق
        foreach ($windowAllocsByDate as $d => $allocList) {
            if (!isset($dateSet[$d])) {
                continue;
            }
            foreach ($allocList as $alloc) {
                $itemKey = "{$alloc->allocatable_type}_{$alloc->allocatable_id}";
                if (isset($countedItemDate["{$d}_{$itemKey}"])) {
                    continue;
                }
                $isActive = match ($alloc->allocatable_type) {
                    'plan_post' => $activePostSet->has($alloc->allocatable_id),
                    'task' => $activeTaskSet->has($alloc->allocatable_id),
                    'quick_task' => $activeQtSet->has($alloc->allocatable_id),
                    default => false,
                };
                if ($isActive) {
                    $countedItemDate["{$d}_{$itemKey}"] = true;
                    $hoursByDate[$d] += (float) $alloc->allocated_hours;
                }
            }
        }

        $result = [];
        foreach ($dates as $d) {
            $total = round($hoursByDate[$d] ?? 0.0, 2);
            $isOnLeave = $leaves->contains(function ($lv) use ($d) {
                $s = $lv->start_date ? Carbon::parse($lv->start_date)->toDateString() : '';
                $e = $lv->end_date ? Carbon::parse($lv->end_date)->toDateString() : '';
                return $s !== '' && $e !== '' && $d >= $s && $d <= $e;
            });

            $result[$d] = [
                'total_hours' => $total,
                'free_capacity_hours' => max(0.0, round($userCapacity - $total, 2)),
                'capacity_percentage' => $userCapacity > 0 ? (int) round(($total / $userCapacity) * 100) : 0,
                'is_overloaded' => ($total > ($userCapacity * ($overloadThresholdPct / 100.0))),
                'is_working_day' => $user->isWorkingDay($d),
                'is_on_leave' => $isOnLeave,
            ];
        }

        return $result;
    }
}
