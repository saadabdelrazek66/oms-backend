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

        if ($user->role->value !== 'manager' && !$project->users->contains($user->id)) {
            return response()->json(['message' => 'غير مصرح لك برؤية مهام هذا المشروع'], 403);
        }

        $tasks = $project->tasks()->with(['assignee', 'creator'])->orderBy('created_at', 'desc')->get();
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
        $task->load(['assignee', 'creator', 'project.users']);

        if ($task->is_urgent && $task->assigned_to && $task->due_date) {
            try {
                $urgentDate = \Carbon\Carbon::parse($task->due_date);
                $taskTitle = $task->title ?? "مهمة مشروع #{$task->id}";
                app(\App\Services\WorkloadCascadingService::class)->autoCascadeWorkload((int) $task->assigned_to, $urgentDate, $task, $taskTitle);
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
                        $body = "تم إسناد مهمة جديدة لك: \"{$task->title}\" في مشروع {$projectName}.";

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
            'data' => $task,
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
        if ($request->has('due_date') && !$request->has('is_displaced')) {
            $validated['is_displaced'] = false;
            $validated['original_due_date'] = null;
            $validated['displaced_reason'] = null;
        }

        $wasUrgent = (bool) $task->getOriginal('is_urgent');
        $wasCompleted = $task->getOriginal('status') === 'completed';
        $oldAssignedTo = $task->getOriginal('assigned_to');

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

        $task->update($validated);

        $isUrgentNow = (bool) $task->is_urgent;
        $isCompletedNow = $task->status === 'completed';
        $newAssignedTo = $task->assigned_to;
        $taskTitle = $task->title ?? "مهمة مشروع #{$task->id}";

        // تفعيل الطوارئ لمهمة جديدة أو غير عاجلة
        if (!$wasUrgent && $isUrgentNow && !$isCompletedNow) {
            if ($newAssignedTo && $task->due_date) {
                try {
                    $urgentDate = \Carbon\Carbon::parse($task->due_date);
                    app(\App\Services\WorkloadCascadingService::class)->autoCascadeWorkload((int) $newAssignedTo, $urgentDate, $task, $taskTitle);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoCascadeWorkload for task {$task->id}: " . $e->getMessage());
                }
            }
        }
        // إلغاء صفة العاجل أو إكمال المهمة العاجلة بنجاح
        elseif (($wasUrgent && !$isUrgentNow) || ($isUrgentNow && !$wasCompleted && $isCompletedNow)) {
            $userToRollback = $newAssignedTo ?: $oldAssignedTo;
            if ($userToRollback) {
                try {
                    app(\App\Services\WorkloadCascadingService::class)->autoRollbackWorkload((int) $userToRollback, $task, $taskTitle);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoRollbackWorkload for task {$task->id}: " . $e->getMessage());
                }
            }
        }
        $task->load(['assignee', 'creator', 'project.users']);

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
            'data' => $task->load(['assignee', 'creator']),
            'whatsapp_link' => $whatsappLink,
        ]);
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
        $dueDateFormatted = $task->due_date ? (string)$task->due_date : 'غير محدد';
        $projectName = $task->project?->name ?? 'المشروع';
        $statusText = match ($task->status) {
            'todo' => 'قيد الانتظار',
            'in_progress' => 'قيد التنفيذ',
            'in_review' => 'قيد المراجعة',
            'completed' => 'مكتملة',
            'blocked' => 'متوقفة',
            default => (string)$task->status ?: 'غير محددة'
        };

        return [
            // المفاتيح الأصلية
            'task_title' => $task->title,
            'project_name' => $projectName,
            'status' => $statusText,
            'due_date' => $dueDateFormatted,
            // أسماء بديلة لتوافق كامل مع أي قالب يعدله المدير
            'deadline' => $dueDateFormatted,
            'assignee_name' => $assigneeName,
            'employee_name' => $assigneeName,
            'user_name' => $assigneeName,
            'creator_name' => $creatorName,
            'manager_name' => $creatorName,
            'link' => url("/projects/{$task->project_id}"),
        ];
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

        $task->delete();

        if ($isUrgent && $assignedTo) {
            try {
                app(\App\Services\WorkloadCascadingService::class)->autoRollbackWorkload((int) $assignedTo, $task, $taskTitle);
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

        return response()->json([
            'message' => 'تم استرجاع موعد المهمة الأصلي بنجاح ↩️',
            'data' => $task,
        ]);
    }
}
