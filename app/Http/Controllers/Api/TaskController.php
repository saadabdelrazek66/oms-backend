<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Enums\WorkType;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskRequest;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class TaskController extends Controller
{
    public function index(Project $project)
    {
        $user = auth()->user();

        if ($user->role->value !== 'manager' && !$project->users()->where('users.id', $user->id)->exists()) {
            return response()->json(['message' => 'غير مصرح لك برؤية مهام هذا المشروع'], 403);
        }

        $tasks = $project->tasks()->with(['assignee:id,name', 'creator:id,name'])->orderBy('created_at', 'desc')->get();

        $taskIds = $tasks->pluck('id')->all();
        $todayStr = Carbon::today()->toDateString();
        $allocsByTask = !empty($taskIds)
            ? \App\Models\TaskWorkloadAllocation::where('allocatable_type', 'task')
                ->whereIn('allocatable_id', $taskIds)
                ->get(['id', 'allocatable_id', 'user_id', 'work_date', 'allocated_hours'])
                ->groupBy('allocatable_id')
            : collect();

        $tasks->each(function ($task) use ($allocsByTask, $todayStr) {
            $taskAllocs = $allocsByTask->get($task->id, collect())
                ->where('user_id', (int) ($task->assigned_to ?? 0));
            $futureHours = ($task->status === 'completed')
                ? 0.0
                : (float) $taskAllocs
                    ->filter(fn ($a) => $a->work_date && Carbon::parse($a->work_date)->toDateString() > $todayStr)
                    ->sum('allocated_hours');
            $task->shifted_hours_to_future = round($futureHours, 2);
            $task->is_partially_shifted = $futureHours > 0;
        });

        return response()->json(['data' => $tasks]);
    }

    /**
     * دالة مساعدة مركزية للتحقق من أن تاريخ المهمة يقع ضمن إطار المشروع
     */
    private function validateTaskDates(Project $project, ?string $dueDate)
    {
        if (!$dueDate) return; // إذا لم يتم تحديد ديدلاين للمهمة، نتخطى الفحص

        // إذا كان المشروع نفسه ليس له تواريخ، نتخطى الفحص
        if (!$project->start_date || !$project->end_date) return;

        $taskDate = Carbon::parse($dueDate)->endOfDay();
        $projectStart = Carbon::parse($project->start_date)->startOfDay();
        $projectEnd = Carbon::parse($project->end_date)->endOfDay();

        if ($taskDate->lessThan($projectStart)) {
            throw ValidationException::withMessages([
                'due_date' => ["تاريخ استحقاق المهمة لا يمكن أن يكون قبل تاريخ بداية المشروع ({$project->start_date})."]
            ]);
        }

        if ($taskDate->greaterThan($projectEnd)) {
            throw ValidationException::withMessages([
                'due_date' => ["تاريخ استحقاق المهمة لا يمكن أن يتجاوز تاريخ انتهاء المشروع ({$project->end_date})."]
            ]);
        }
    }

    public function store(StoreTaskRequest $request, Project $project)
    {
        $validated = $request->validated();

        // --- 🔴 قوة التحقق (Time Boundaries Logic) 🔴 ---
        $this->validateTaskDates($project, $validated['due_date'] ?? null);

        $user = auth()->user();

        $validated['project_id'] = $project->id;
        $validated['created_by'] = $user->id;

        if ($user->role->value !== 'manager') {
            $validated['assigned_to'] = $user->id;
        }

        // استنتاج تكلفة المهمة تلقائياً لموظفي نظام التاسك إذا لم تحدد يدوياً
        if (!empty($validated['assigned_to']) && empty($validated['task_cost'])) {
            $assignedUser = User::find($validated['assigned_to']);
            $isPerTask = $assignedUser && (($assignedUser->work_type instanceof WorkType)
                ? $assignedUser->work_type === WorkType::PER_TASK
                : $assignedUser->work_type === 'per_task');
            if ($isPerTask && $assignedUser->default_task_rate) {
                $validated['task_cost'] = $assignedUser->default_task_rate;
            }
        }

        $task = Task::create($validated);
        $task->load(['assignee:id,name,phone', 'creator:id,name', 'project:id,name', 'project.users:id,name,phone,role']);

        $displacedItems = [];
        $cascadeWarning = null;
        if ($task->is_urgent && $task->assigned_to && $task->due_date) {
            try {
                $urgentDate = \Carbon\Carbon::parse($task->due_date);
                $taskTitle = $task->title ?? "مهمة مشروع #{$task->id}";
                $cascadeResult = app(\App\Services\WorkloadCascadingService::class)->autoCascadeWorkload((int) $task->assigned_to, $urgentDate, $task, $taskTitle);
                $displacedItems = $cascadeResult['displaced_items'] ?? [];
                $cascadeWarning = $cascadeResult['warning'] ?? null;
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("Error in autoCascadeWorkload for task {$task->id}: " . $e->getMessage());
            }
        }

        $whatsappLink = null;

        if ($user->role->value === 'manager') {
            $tplService = app(\App\Services\NotificationTemplateService::class);
            $tplKey = 'project_task_assigned';

            // المدير يبلغ الموظف عند إنشاء مهمة مسندة إليه
            if ($task->assignee?->phone && $tplService->isEnabled($tplKey)) {
                $templateData = $this->getProjectTaskTemplateData($task, $user->name, $task->assignee->name);
                $rendered = $tplService->render($tplKey, $templateData, true);

                if (!empty($rendered)) {
                    $whatsappLink = $this->generateWhatsAppLink(
                        $task->assignee->phone,
                        $rendered
                    );
                }
            }

            // 🔔 إشعار داخلي للموظف المسند إليه المهمة
            if ($task->assigned_to && (int)$task->assigned_to !== (int)$user->id) {
                try {
                    $assignee = $task->assignee ?: User::find($task->assigned_to);
                    if ($assignee) {
                        $templateData = $this->getProjectTaskTemplateData($task, $user->name, $assignee->name);
                        $title = $tplService->renderTitle($tplKey, $templateData) ?? 'مهمة مشروع جديدة 📌';
                        $projectName = $task->project?->name ?? 'المشروع';
                        $body = $tplService->render($tplKey, $templateData, false)
                            ?? "تم إسناد مهمة جديدة لك: \"{$task->title}\" في مشروع {$projectName}.";

                        \Illuminate\Support\Facades\Notification::send($assignee, new \App\Modules\Notifications\Notifications\SystemNotification([
                            'title' => $title,
                            'body' => $body,
                            'url' => "/projects/{$task->project_id}",
                            'icon' => 'clipboard-check',
                            'type' => 'project_task_assigned'
                        ]));
                    }
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning("Project Task System Notification error: " . $e->getMessage());
                }
            }
        } else {
            // الموظف يبلغ المدير عند إنشاء مهمة من جانبه.
            $whatsappLink = $this->employeeNotificationLink($task, 'تم إنشاء مهمة جديدة');
        }

        return response()->json([
            'message' => 'تم إنشاء المهمة بنجاح',
            'data' => $this->prepareTaskResponse($task),
            'displaced_items' => $displacedItems,
            'cascade_warning' => $cascadeWarning,
            'whatsapp_link' => $whatsappLink,
        ], 201);
    }

    public function update(UpdateTaskRequest $request, Task $task)
    {
        $validated = $request->validated();

        // --- 🔴 قوة التحقق (Time Boundaries Logic) 🔴 ---
        // نمرر المشروع الخاص بالمهمة الحالية للفحص
        if (array_key_exists('due_date', $validated)) {
            $this->validateTaskDates($task->project, $validated['due_date']);
        }

        $user = auth()->user();

        if ($user->role->value !== 'manager') {
            unset($validated['assigned_to']);
        }

        // 🛡️ إذا قام المستخدم بتعديل موعد الاستحقاق يدوياً، تلغى صفة الترحيل حتى لا يُلغى تعديله لاحقاً
        $manualDueDateUpdated = $request->has('due_date') && !$request->has('is_displaced');
        if ($manualDueDateUpdated) {
            $validated['is_displaced'] = false;
            $validated['original_due_date'] = null;
            $validated['displaced_reason'] = null;
        }

        $wasUrgent = (bool) $task->getOriginal('is_urgent');
        $wasCompleted = $task->getOriginal('status') === 'completed';
        $oldAssignedTo = $task->getOriginal('assigned_to');
        $oldDueDate = $task->getOriginal('due_date');

        // استنتاج تكلفة المهمة تلقائياً لموظفي نظام التاسك عند تغيير المسؤول إن لم تكن محددة
        $targetAssignee = $validated['assigned_to'] ?? $task->assigned_to;
        if ($targetAssignee && empty($validated['task_cost']) && $task->task_cost === null) {
            $assignedUser = User::find($targetAssignee);
            $isPerTask = $assignedUser && (($assignedUser->work_type instanceof WorkType)
                ? $assignedUser->work_type === WorkType::PER_TASK
                : $assignedUser->work_type === 'per_task');
            if ($isPerTask && $assignedUser->default_task_rate) {
                $validated['task_cost'] = $assignedUser->default_task_rate;
            }
        }

        $task->fill($validated);
        $hoursChanged = $task->isDirty('estimated_hours');
        $task->save();

        $isUrgentNow = (bool) $task->is_urgent;
        $isCompletedNow = $task->status === 'completed';
        $newAssignedTo = $task->assigned_to;
        $assigneeChanged = ($oldAssignedTo != $newAssignedTo);
        $dueDateChanged = ($oldDueDate != $task->due_date);
        $taskTitle = $task->title ?? "مهمة مشروع #{$task->id}";

        $workloadService = app(\App\Services\WorkloadCascadingService::class);

        if ($manualDueDateUpdated) {
            $workloadService->clearAllAllocations('task', $task->id);
        }
        if ($assigneeChanged && $oldAssignedTo) {
            $workloadService->clearAllAllocations('task', $task->id, (int) $oldAssignedTo);
            if ($task->is_displaced && !$manualDueDateUpdated) {
                $task->is_displaced = false;
                $task->displaced_reason = null;
                $task->saveQuietly();
            }
        }
        if ($hoursChanged && $newAssignedTo) {
            $workloadService->reconcileEstimatedHours('task', $task->id, (int) $newAssignedTo, $workloadService->getTaskEstimatedHours($task));
        }
        if ($isCompletedNow) {
            $workloadService->cleanupCompletedTaskShiftState('task', $task->id);
        }

        $displacedItems = [];
        $rolledBackItems = [];
        $cascadeWarning = null;

        // أ) تفعيل الطوارئ لمهمة غير عاجلة سابقاً
        if (!$wasUrgent && $isUrgentNow && !$isCompletedNow) {
            if ($newAssignedTo && $task->due_date) {
                try {
                    $urgentDate = \Carbon\Carbon::parse($task->due_date);
                    $cascadeResult = $workloadService->autoCascadeWorkload((int) $newAssignedTo, $urgentDate, $task, $taskTitle);
                    $displacedItems = $cascadeResult['displaced_items'] ?? [];
                    $cascadeWarning = $cascadeResult['warning'] ?? null;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoCascadeWorkload for task {$task->id}: " . $e->getMessage());
                }
            }
        }
        // ب) إلغاء صفة العاجل أو إكمال المهمة العاجلة بنجاح
        elseif (($wasUrgent && !$isUrgentNow) || ($isUrgentNow && !$wasCompleted && $isCompletedNow)) {
            $userToRollback = $newAssignedTo ?: $oldAssignedTo;
            if ($userToRollback) {
                try {
                    $rollbackResult = $workloadService->autoRollbackWorkload((int) $userToRollback, $task, $taskTitle);
                    $rolledBackItems = $rollbackResult['rolled_back_items'] ?? [];
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoRollbackWorkload for task {$task->id}: " . $e->getMessage());
                }
            }
        }
        // جـ) مهمة عاجلة بالفعل وتغير المسؤول أو تاريخ الاستحقاق
        elseif ($wasUrgent && $isUrgentNow && !$isCompletedNow && ($assigneeChanged || $dueDateChanged)) {
            if ($assigneeChanged && $oldAssignedTo) {
                try {
                    $rollbackResult = $workloadService->autoRollbackWorkload((int) $oldAssignedTo, $task, $taskTitle);
                    $rolledBackItems = array_merge($rolledBackItems, $rollbackResult['rolled_back_items'] ?? []);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoRollbackWorkload on assignee change for task {$task->id}: " . $e->getMessage());
                }
            } elseif ($dueDateChanged && $newAssignedTo) {
                try {
                    $rollbackResult = $workloadService->autoRollbackWorkload((int) $newAssignedTo, $task, $taskTitle);
                    $rolledBackItems = array_merge($rolledBackItems, $rollbackResult['rolled_back_items'] ?? []);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoRollbackWorkload on due_date change for task {$task->id}: " . $e->getMessage());
                }
            }

            if ($newAssignedTo && $task->due_date) {
                try {
                    $urgentDate = \Carbon\Carbon::parse($task->due_date);
                    $cascadeResult = $workloadService->autoCascadeWorkload((int) $newAssignedTo, $urgentDate, $task, $taskTitle);
                    $displacedItems = array_merge($displacedItems, $cascadeResult['displaced_items'] ?? []);
                    $cascadeWarning = $cascadeResult['warning'] ?? null;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoCascadeWorkload on urgent task update {$task->id}: " . $e->getMessage());
                }
            }
        }
        $task->load(['assignee:id,name,phone', 'creator:id,name', 'project:id,name', 'project.users:id,name,phone,role']);

        $whatsappLink = null;

        if ($user->role->value !== 'manager') {
            // أي تعديل من الموظف يرسل إشعارًا للمدير، وليس فقط in_review.
            $whatsappLink = $this->employeeNotificationLink($task, 'تم تحديث المهمة من الموظف');
        } else {
            // المدير قام بتحديث المهمة أو إعادة إسنادها
            if ($oldAssignedTo !== $newAssignedTo && $task->assignee?->phone) {
                $tplService = app(\App\Services\NotificationTemplateService::class);
                $tplKey = 'project_task_assigned';

                if ($tplService->isEnabled($tplKey)) {
                    $templateData = $this->getProjectTaskTemplateData($task, $user->name, $task->assignee->name);
                    $rendered = $tplService->render($tplKey, $templateData, true);

                    if (!empty($rendered)) {
                        $whatsappLink = $this->generateWhatsAppLink(
                            $task->assignee->phone,
                            $rendered
                        );
                    }
                }
            }
        }

        return response()->json([
            'message' => 'تم تحديث المهمة',
            'data' => $this->prepareTaskResponse($task),
            'displaced_items' => $displacedItems,
            'cascade_warning' => $cascadeWarning,
            'rolled_back_items' => $rolledBackItems,
            'whatsapp_link' => $whatsappLink,
        ]);
    }

    private function prepareTaskResponse(Task $task): Task
    {
        $task->unsetRelation('project');
        if ($task->relationLoaded('assignee') && $task->assignee) {
            $task->assignee->makeHidden(['phone']);
        }

        return $task;
    }

    private function employeeNotificationLink(Task $task, string $eventTitle): ?string
    {
        $manager = $this->resolveTaskManager($task);

        if (!$manager?->phone) {
            return null;
        }

        $tplService = app(\App\Services\NotificationTemplateService::class);
        $tplKey = 'project_task_updated';

        if (!$tplService->isEnabled($tplKey)) {
            return null;
        }

        $templateData = $this->getProjectTaskTemplateData($task, $manager->name, auth()->user()?->name);
        $rendered = $tplService->render($tplKey, $templateData, true);

        if (empty($rendered)) {
            return null;
        }

        return $this->generateWhatsAppLink($manager->phone, $rendered);
    }

    /**
     * تجهيز بيانات واستبدالات قالب إشعارات مهام المشاريع
     */
    private function getProjectTaskTemplateData(Task $task, ?string $managerName = null, ?string $employeeName = null): array
    {
        $task->loadMissing(['project', 'assignee', 'creator']);

        $assigneeName = $employeeName ?? $task->assignee?->name ?? 'الزميل';
        $creatorName = $managerName ?? $task->creator?->name ?? auth()->user()?->name ?? 'المدير';
        $completedAt = $task->status === 'completed' ? ($task->completed_at ?? $task->updated_at ?? now()) : null;
        $timeData = app(\App\Services\NotificationDeadlineFormatter::class)->forDeadline($task->due_date, [
            'source_type' => 'task',
            'source_id' => $task->id,
            'user' => $task->assignee,
            'original_deadline' => $task->original_due_date,
            'is_displaced' => (bool)$task->is_displaced,
            'displaced_reason' => $task->displaced_reason,
            'completed_at' => $completedAt,
        ]);

        $projectName = $task->project?->name ?? 'المشروع';
        $statusText = match ($task->status) {
            'todo' => 'قيد الانتظار',
            'in_progress' => 'قيد التنفيذ',
            'in_review' => 'قيد المراجعة',
            'completed' => 'مكتملة',
            'blocked' => 'متوقفة',
            default => (string)$task->status ?: 'غير محددة'
        };

        return array_merge([
            // المفاتيح الأصلية
            'task_title' => $task->title,
            'project_name' => $projectName,
            'status' => $statusText,
            'due_date' => $timeData['deadline'],
            // أسماء بديلة لتوافق كامل مع أي قالب يعدله المدير
            'deadline' => $timeData['deadline'],
            'time_remaining' => $timeData['time_remaining'],
            'deadline_status' => $timeData['deadline_status'],
            'shift_note' => $timeData['shift_note'],
            'sent_at' => $timeData['sent_at'],
            'assignee_name' => $assigneeName,
            'employee_name' => $assigneeName,
            'user_name' => $assigneeName,
            'creator_name' => $creatorName,
            'manager_name' => $creatorName,
            'link' => url("/projects/{$task->project_id}"),
        ]);
    }

    private function resolveTaskManager(Task $task)
    {
        // في المهام التي أنشأها المدير يكون creator هو المدير.
        if ($task->creator && $task->creator->role?->value === 'manager') {
            return $task->creator;
        }

        // وإلا نبحث عن مدير ضمن أعضاء المشروع.
        return $task->project?->users?->first(
            fn ($member) => $member->role?->value === 'manager'
        );
    }

    private function generateWhatsAppLink(?string $phone, string $message): ?string
    {
        if (!$phone || empty(trim($message))) {
            return null;
        }

        // تنظيف وتنسيق الرقم الدولي
        $cleanPhone = preg_replace('/\D+/', '', $phone);
        if (str_starts_with($cleanPhone, '00')) {
            $cleanPhone = substr($cleanPhone, 2);
        }
        if (str_starts_with($cleanPhone, '01') && strlen($cleanPhone) === 11) {
            $cleanPhone = '2' . $cleanPhone;
        } elseif (str_starts_with($cleanPhone, '1') && strlen($cleanPhone) === 10) {
            $cleanPhone = '20' . $cleanPhone;
        } elseif (str_starts_with($cleanPhone, '05') && strlen($cleanPhone) === 10) {
            $cleanPhone = '966' . substr($cleanPhone, 1);
        } elseif (str_starts_with($cleanPhone, '0')) {
            $cleanPhone = ltrim($cleanPhone, '0');
        }

        // rawurlencode يحافظ على المسافات والرموز التعبيرية بصورة متوافقة مع wa.me
        return "https://wa.me/{$cleanPhone}?text=" . rawurlencode($message);
    }

    public function destroy(Task $task)
    {
        $user = auth()->user();
        if ($user->role->value !== 'manager' && $task->created_by !== $user->id) {
            return response()->json(['message' => 'لا تملك صلاحية حذف هذه المهمة'], 403);
        }

        $isUrgent = (bool) $task->is_urgent;
        $assignedTo = $task->assigned_to;
        $taskTitle = $task->title ?? "مهمة مشروع #{$task->id}";

        $workloadService = app(\App\Services\WorkloadCascadingService::class);
        $workloadService->clearAllAllocations('task', $task->id);

        $task->delete();

        if ($isUrgent && $assignedTo) {
            try {
                $workloadService->autoRollbackWorkload((int) $assignedTo, $task, $taskTitle);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::error("Error in autoRollbackWorkload on delete for task {$task->id}: " . $e->getMessage());
            }
        }

        return response()->json(['message' => 'تم حذف المهمة']);
    }

    /**
     * استرجاع الموعد الأصلي للمهمة المرحّلة يدوياً
     */
    public function restoreDueDate(Task $task)
    {
        $user = auth()->user();
        if (!$user || (!$user->isManager() && !$user->hasPermission('workload.manage'))) {
            return response()->json([
                'message' => 'غير مصرح لك باسترجاع موعد المهمة.',
            ], 403);
        }

        if (!$task->is_displaced || !$task->original_due_date) {
            return response()->json([
                'message' => 'هذه المهمة ليست مرحلة أو لا تملك موعداً أصلياً مسجلاً.',
            ], 422);
        }

        $task->due_date = $task->original_due_date;
        $task->original_due_date = null;
        $task->is_displaced = false;
        $task->displaced_reason = null;
        $task->saveQuietly();

        app(\App\Services\WorkloadCascadingService::class)->clearAllAllocations('task', $task->id);

        return response()->json([
            'message' => 'تم استرجاع موعد المهمة الأصلي بنجاح ↩️',
            'data' => $task,
        ]);
    }
}
