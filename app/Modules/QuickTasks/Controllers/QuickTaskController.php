<?php

namespace App\Modules\QuickTasks\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Modules\QuickTasks\Requests\StoreQuickTaskRequest;
use App\Modules\QuickTasks\Requests\ReviewQuickTaskRequest;
use App\Modules\QuickTasks\Services\QuickTaskService;
use App\Modules\QuickTasks\Resources\QuickTaskResource;
use App\Modules\QuickTasks\Resources\FeedbackLogResource;
use App\Modules\QuickTasks\Requests\UpdateQuickTaskRequest;

use App\Traits\ApiResponseTrait;
use Illuminate\Http\Request;

class QuickTaskController extends Controller
{
    use ApiResponseTrait;

    protected $quickTaskService;

    public function __construct(QuickTaskService $quickTaskService)
    {
        $this->quickTaskService = $quickTaskService;
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $role = is_object($user->role) ? $user->role->value : $user->role;
        $isManager = $role === 'manager' || $user->job_title === 'Account Manager';

        $query = QuickTask::active()->with(['creator', 'assignee', 'feedbackLogs.reviewer']);

        if (!$isManager) {
            $query->where(function($q) use ($user) {
                $q->where('assigned_to', $user->id)
                  ->orWhere('created_by', $user->id);
            });
        }

        $tasks = $query->latest()->paginate(50);

        $qtCollection = $tasks->getCollection();
        $qtIds = $qtCollection->pluck('id')->all();
        $todayStr = \Carbon\Carbon::today()->toDateString();
        $allocsByTask = !empty($qtIds)
            ? \App\Models\TaskWorkloadAllocation::where('allocatable_type', 'quick_task')
                ->whereIn('allocatable_id', $qtIds)
                ->get()
                ->groupBy('allocatable_id')
            : collect();

        $qtCollection->transform(function ($qt) use ($allocsByTask, $todayStr) {
            $totalEst = (float) ($qt->estimated_hours ?? 1.0);
            $baseDate = $qt->deadline ? $qt->deadline->format('Y-m-d') : $todayStr;
            $ownerId = (int) ($qt->assigned_to ?? 0);

            $taskAllocs = $allocsByTask->get($qt->id, collect())
                ->where('user_id', $ownerId)
                ->sortBy('work_date');

            $isCompleted = strtolower((string) $qt->status) === 'completed';

            if ($isCompleted) {
                $qt->shifted_hours_to_future = 0.0;
                $qt->is_partially_shifted = false;
                $qt->shifted_to_dates = [];
                $qt->shift_source_date = $baseDate;
                $qt->available_shift_hours = 0.0;
                return $qt;
            }

            $futureAllocs = $taskAllocs->filter(
                fn ($a) => $a->work_date && \Carbon\Carbon::parse($a->work_date)->toDateString() > $todayStr
            );
            $futureHours = (float) $futureAllocs->sum('allocated_hours');

            $baseAlloc = $taskAllocs->first(
                fn ($a) => $a->work_date && \Carbon\Carbon::parse($a->work_date)->toDateString() === $baseDate
            );
            if ($baseAlloc) {
                $baseHours = (float) $baseAlloc->allocated_hours;
            } else {
                $otherSum = (float) $taskAllocs
                    ->filter(fn ($a) => $a->work_date && \Carbon\Carbon::parse($a->work_date)->toDateString() !== $baseDate)
                    ->sum('allocated_hours');
                $baseHours = max(0.0, round($totalEst - $otherSum, 2));
            }

            if ($baseHours > 0) {
                $sourceDate = $baseDate;
                $availableHours = $baseHours;
            } else {
                $nextActive = $taskAllocs->first(fn ($a) => (float) $a->allocated_hours > 0);
                $sourceDate = $nextActive && $nextActive->work_date
                    ? \Carbon\Carbon::parse($nextActive->work_date)->toDateString()
                    : $baseDate;
                $availableHours = $nextActive ? (float) $nextActive->allocated_hours : 0.0;
            }

            $qt->shifted_hours_to_future = round($futureHours, 2);
            $qt->is_partially_shifted = $futureHours > 0;
            $qt->shift_source_date = $sourceDate;
            $qt->available_shift_hours = round($availableHours, 2);
            $qt->shifted_to_dates = $taskAllocs
                ->where('is_shifted', true)
                ->map(fn ($a) => [
                    'date' => $a->work_date ? \Carbon\Carbon::parse($a->work_date)->toDateString() : null,
                    'hours' => round((float) $a->allocated_hours, 2),
                ])
                ->values()
                ->all();

            return $qt;
        });

        return $this->successResponse(
            QuickTaskResource::collection($tasks)->response()->getData(true),
            'تم جلب المهام بنجاح'
        );
    }

    public function store(StoreQuickTaskRequest $request)
    {
        $task = $this->quickTaskService->createTask(
            $request->validated(),
            $request->file('voice_record'),
            $request->file('attachment_file'),
            $request->user()->id
        );

        return $this->successResponse(new QuickTaskResource($task), 'تم إنشاء المهمة بنجاح', 201);
    }

    public function submit(Request $request, QuickTask $quickTask)
    {
        $request->validate([
            'feedback_text' => 'nullable|string|max:5000',
            'voice_record' => 'nullable|file',
            'attachment_file' => 'nullable|file',
        ]);

        if ($request->hasFile('voice_record')) {
            \App\Modules\QuickTasks\Services\QuickTaskAttachmentSecurity::validate($request->file('voice_record'));
        }

        if ($request->hasFile('attachment_file')) {
            \App\Modules\QuickTasks\Services\QuickTaskAttachmentSecurity::validate($request->file('attachment_file'));
        }

        $task = $this->quickTaskService->submitTask(
            $quickTask,
            $request->only(['feedback_text']),
            $request->file('voice_record'),
            $request->file('attachment_file'),
            $request->user()->id
        );

        return $this->successResponse(new QuickTaskResource($task), 'تم تسليم المهمة للمراجعة');
    }

    public function review(ReviewQuickTaskRequest $request, QuickTask $quickTask)
    {
        $user = $request->user();
        $role = is_object($user->role) ? $user->role->value : $user->role;

        // الموظف المنفذ لا يملك صلاحية مراجعة أو اعتماد مهمته
        if ((int)$user->id === (int)$quickTask->assigned_to && $role !== 'manager') {
            return response()->json([
                'status' => false,
                'message' => 'غير مصرح لك باعتماد أو رفض هذه المهمة.'
            ], 403);
        }

        $this->quickTaskService->reviewTask(
            $quickTask,
            $request->validated(),
            $request->file('voice_record'),
            $request->file('attachment_file'),
            $request->user()->id
        );

        $quickTask->load(['creator', 'assignee', 'feedbackLogs.reviewer']);

        return $this->successResponse(new QuickTaskResource($quickTask), 'تم حفظ المراجعة بنجاح');
    }

    public function update(UpdateQuickTaskRequest $request, QuickTask $quickTask)
    {
        $task = $this->quickTaskService->updateTask(
            $quickTask,
            $request->validated(),
            $request->file('voice_record'),
            $request->file('attachment_file')
        );

        return $this->successResponse(new QuickTaskResource($task), 'تم تعديل المهمة بنجاح');
    }

    public function destroy(Request $request, QuickTask $quickTask)
    {
        $user = $request->user();
        $hasDeletePerm = $user->isManager() || $user->hasPermission('quick_tasks.delete');

        if (!$hasDeletePerm && (int)$user->id !== (int)$quickTask->created_by) {
            return response()->json(['status' => false, 'message' => 'غير مصرح لك بحذف هذه المهمة'], 403);
        }

        $this->quickTaskService->deleteTask($quickTask);

        return $this->successResponse(null, 'تم حذف المهمة بنجاح');
    }
}