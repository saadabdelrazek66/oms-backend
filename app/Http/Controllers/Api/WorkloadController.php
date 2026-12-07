<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\WorkloadCascadingService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class WorkloadController extends Controller
{
    protected WorkloadCascadingService $workloadService;

    public function __construct(WorkloadCascadingService $workloadService)
    {
        $this->workloadService = $workloadService;
    }

    protected function canManageTeamWorkload($user): bool
    {
        return $user && ($user->isManager() || $user->hasPermission('workload.manage'));
    }

    protected function resolveTaskOwnerId($item, string $taskType): int
    {
        if (!$item) {
            return 0;
        }
        return match ($taskType) {
            'plan_post' => (int) ($item->designer_id ?? 0),
            'task', 'quick_task' => (int) ($item->assigned_to ?? 0),
            default => 0,
        };
    }

    /**
     * التحقق من وجود المهمة وملكيتها للموظف المستهدف وصلاحية المستخدم
     */
    protected function authorizeTaskWorkloadAccess(Request $request, string $taskType, int $taskId, int $targetUserId)
    {
        $currentUser = auth()->user();
        $canManage = $this->canManageTeamWorkload($currentUser);

        if (!$canManage && $request->filled('user_id') && (int) $request->input('user_id') !== (int) $currentUser->id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بإدارة ساعات موظف آخر.',
            ], 403);
        }

        $item = $this->workloadService->findTaskItem($taskType, $taskId);
        if (!$item) {
            return response()->json([
                'success' => false,
                'message' => 'المهمة المطلوبة غير موجودة.',
            ], 404);
        }

        $taskOwnerId = $this->resolveTaskOwnerId($item, $taskType);
        if ($taskOwnerId <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'لا يمكن ترحيل ساعات مهمة غير مسندة لموظف محدد.',
            ], 422);
        }

        if (!$canManage && $taskOwnerId !== (int) $currentUser->id) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بتعديل ساعات مهمة مسندة لموظف آخر.',
            ], 403);
        }

        if ($taskOwnerId !== $targetUserId) {
            return response()->json([
                'success' => false,
                'message' => 'المهمة المحددة غير مسندة للموظف المختار.',
            ], 422);
        }

        return null;
    }

    /**
     * جلب سعة العمل اليومية لموظف محدد
     */
    public function getDailyCapacity(Request $request)
    {
        $request->validate([
            'user_id' => 'nullable|exists:users,id',
            'date' => 'nullable|date',
        ]);

        $currentUser = auth()->user();
        $targetUserId = $request->input('user_id');

        if (!$targetUserId || !$this->canManageTeamWorkload($currentUser)) {
            $targetUserId = $currentUser->id;
        }

        $date = $request->input('date') ? Carbon::parse($request->input('date')) : Carbon::today();

        $schedule = $this->workloadService->getEmployeeDaySchedule((int) $targetUserId, $date->toDateString());

        return response()->json([
            'success' => true,
            'data' => $schedule,
        ]);
    }

    /**
     * استرجاع بيانات لوحة اليوم التفاعلية (الشريط الزمني الأفقي)
     */
    public function getTodayBoard(Request $request)
    {
        $request->validate([
            'user_id' => 'nullable|exists:users,id',
            'date' => 'nullable|date',
        ]);

        $currentUser = auth()->user();
        $canManage = $this->canManageTeamWorkload($currentUser);
        $targetUserId = $request->input('user_id');

        // إذا لم يكن مديراً أو يملك صلاحية الإدارة، يتم إجباره على رؤية مهامه هو فقط
        if (!$canManage || !$targetUserId) {
            $targetUserId = $currentUser->id;
        }

        $dateString = $request->input('date') ? Carbon::parse($request->input('date'))->toDateString() : Carbon::today()->toDateString();

        $data = $this->workloadService->getTodayTimelineBoard((int) $targetUserId, $dateString, $canManage);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * جلب سعة أسبوع عمل كامل (السبت إلى الخميس)
     */
    public function getWeekCapacity(Request $request)
    {
        $request->validate([
            'user_id' => 'nullable|exists:users,id',
            'start_date' => 'nullable|date',
        ]);

        $currentUser = auth()->user();
        $targetUserId = $request->input('user_id');

        if (!$targetUserId || !$this->canManageTeamWorkload($currentUser)) {
            $targetUserId = $currentUser->id;
        }

        $targetUser = \App\Models\User::with('departments:id,name,weekend_days')->find($targetUserId);
        $start = $request->input('start_date') ? Carbon::parse($request->input('start_date')) : Carbon::today();
        
        $targetDates = [];
        $curr = $start->copy();
        $effectiveSchedule = $targetUser ? $targetUser->getEffectiveSchedule() : ['working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday']];
        $targetWorkingDaysCount = max(1, count($effectiveSchedule['working_days'] ?? []));

        $safety = 0;
        while (count($targetDates) < $targetWorkingDaysCount && $safety < 14) {
            $safety++;
            $isWorking = $targetUser ? $targetUser->isWorkingDay($curr) : !$curr->isFriday();
            if ($isWorking) {
                $targetDates[] = $curr->toDateString();
            }
            $curr->addDay();
        }

        $days = $this->workloadService->getEmployeeMultiDaySchedules((int) $targetUserId, $targetDates, $targetUser);

        return response()->json([
            'success' => true,
            'data' => $days,
        ]);
    }

    /**
     * تشغيل معالج الترحيل المتتالي يدوياً أو بعد إدراج عاجل
     */
    public function triggerAutoCascade(Request $request)
    {
        $currentUser = auth()->user();
        if (!$this->canManageTeamWorkload($currentUser)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بتشغيل معالج الترحيل التلقائي.',
            ], 403);
        }

        $request->validate([
            'user_id' => 'required|exists:users,id',
            'date' => 'required|date',
            'urgent_id' => 'required|integer',
            'urgent_type' => 'required|in:plan_post,task,quick_task',
            'urgent_title' => 'required|string',
        ]);

        $userId = (int) $request->input('user_id');
        $startDate = Carbon::parse($request->input('date'));
        $urgentId = (int) $request->input('urgent_id');
        $urgentTitle = $request->input('urgent_title');
        $urgentType = $request->input('urgent_type');

        if ($authError = $this->authorizeTaskWorkloadAccess($request, $urgentType, $urgentId, $userId)) {
            return $authError;
        }

        $result = $this->workloadService->autoCascadeWorkload($userId, $startDate, $urgentId, $urgentTitle, $urgentType);
        $displaced = isset($result['displaced_items']) ? $result['displaced_items'] : (is_array($result) ? $result : []);
        $warning = $result['warning'] ?? null;

        return response()->json([
            'success' => true,
            'message' => $warning ? $warning : (count($displaced) > 0 
                ? 'تمت إعادة ضبط المواعيد والترحيل المتتالي بنجاح لضمان عدم تجاوز سعة العمل اليومية.'
                : 'جدول اليوم متزن ولا يتطلب أي إزاحة.'),
            'warning' => $warning,
            'displaced_count' => count($displaced),
            'displaced_items' => $displaced,
        ]);
    }

    /**
     * تشغيل معالج الإرجاع الذكي للمهام المرحّلة عند انتهاء أو إلغاء حالة الطوارئ
     */
    public function triggerAutoRollback(Request $request)
    {
        $currentUser = auth()->user();
        if (!$this->canManageTeamWorkload($currentUser)) {
            return response()->json([
                'success' => false,
                'message' => 'غير مصرح لك بتشغيل معالج الإرجاع التلقائي.',
            ], 403);
        }

        $request->validate([
            'user_id' => 'required|exists:users,id',
            'urgent_id' => 'nullable|integer',
            'urgent_title' => 'nullable|string',
            'urgent_type' => 'nullable|in:plan_post,task,quick_task',
        ]);

        $userId = (int) $request->input('user_id');
        $urgentId = $request->input('urgent_id');
        $urgentTitle = $request->input('urgent_title') ?? '';
        $urgentType = $request->input('urgent_type');

        if ($urgentId && $urgentType) {
            if ($authError = $this->authorizeTaskWorkloadAccess($request, $urgentType, (int) $urgentId, $userId)) {
                return $authError;
            }
        }

        $result = $this->workloadService->autoRollbackWorkload($userId, $urgentId, $urgentTitle, $urgentType);
        $rolledBack = $result['rolled_back_items'] ?? [];

        return response()->json([
            'success' => true,
            'message' => count($rolledBack) > 0
                ? 'تم بنجاح إرجاع ' . count($rolledBack) . ' من المهام المرحّلة إلى مواعيدها الأصلية بعد زوال حالة الطوارئ.'
                : 'لا توجد مهام مرحلة بحاجة للإرجاع أو أن السعة لا تسمح حالياً.',
            'rolled_back_count' => count($rolledBack),
            'rolled_back_items' => $rolledBack,
        ]);
    }

    /**
     * تشفيت عدد محدد من الساعات من مهمة معينة يدويًا
     */
    public function shiftHours(Request $request)
    {
        $request->validate([
            'task_type' => 'required|in:plan_post,task,quick_task',
            'task_id' => 'required|integer',
            'hours' => 'required|numeric|min:0.25|max:24',
            'from_date' => 'required|date',
            'to_date' => 'required|date',
            'user_id' => 'nullable|exists:users,id',
            'reason' => 'nullable|string|max:255',
        ]);

        $currentUser = auth()->user();
        $targetUserId = $request->input('user_id');
        if (!$targetUserId || !$this->canManageTeamWorkload($currentUser)) {
            $targetUserId = $currentUser->id;
        }

        $taskType = $request->input('task_type');
        $taskId = (int) $request->input('task_id');
        $targetUserId = (int) $targetUserId;

        if ($authError = $this->authorizeTaskWorkloadAccess($request, $taskType, $taskId, $targetUserId)) {
            return $authError;
        }

        try {
            $result = $this->workloadService->shiftTaskHours(
                $targetUserId,
                $taskType,
                $taskId,
                (float) $request->input('hours'),
                $request->input('from_date'),
                $request->input('to_date'),
                $request->input('reason')
            );

            return response()->json([
                'success' => true,
                'message' => "تم بنجاح تشفيت {$result['shifted_hours']} ساعة إلى تاريخ {$result['to_date']} ⏱️",
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * استرجاع الساعات المشفتة لمهمة معينة (من تاريخ هدف واحد أو كل الساعات المشفتة من تاريخ مصدر)
     */
    public function restoreShiftedHours(Request $request)
    {
        $request->validate([
            'task_type' => 'required|in:plan_post,task,quick_task',
            'task_id' => 'required|integer',
            'target_date' => 'required_without:from_date|nullable|date',
            'from_date' => 'nullable|date',
            'restore_all' => 'nullable|boolean',
            'user_id' => 'nullable|exists:users,id',
        ]);

        $currentUser = auth()->user();
        $targetUserId = $request->input('user_id');
        if (!$targetUserId || !$this->canManageTeamWorkload($currentUser)) {
            $targetUserId = $currentUser->id;
        }

        $taskType = $request->input('task_type');
        $taskId = (int) $request->input('task_id');
        $targetUserId = (int) $targetUserId;

        if ($authError = $this->authorizeTaskWorkloadAccess($request, $taskType, $taskId, $targetUserId)) {
            return $authError;
        }

        try {
            $restoreAll = (bool) $request->boolean('restore_all');
            $fromDate = $request->input('from_date');

            if (($restoreAll && $fromDate) || (!$request->filled('target_date') && $fromDate)) {
                $result = $this->workloadService->restoreAllShiftedHoursFromDate(
                    $targetUserId,
                    $taskType,
                    $taskId,
                    $fromDate
                );
            } else {
                $result = $this->workloadService->restoreShiftedHours(
                    $targetUserId,
                    $taskType,
                    $taskId,
                    $request->input('target_date')
                );
            }

            return response()->json([
                'success' => true,
                'message' => "تم بنجاح استرجاع الساعات المشفتة ({$result['restored_hours']} ساعة) ↩️",
                'data' => $result,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
