<?php

namespace App\Modules\QuickTasks\Services;

use App\Models\User;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Modules\Notifications\Notifications\SystemNotification;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class QuickTaskService
{
    public function createTask(array $data, $voiceFile = null, $attachmentFile = null, $creatorId = null)
    {
        $voicePath = null;
        $attachmentPath = null;

        if ($voiceFile) {
            $type = QuickTaskAttachmentSecurity::classifyType($voiceFile->getClientOriginalName());
            if ($type === 'audio') {
                $voicePath = QuickTaskAttachmentSecurity::storeSafely($voiceFile, 'voice');
            } else {
                $attachmentPath = QuickTaskAttachmentSecurity::storeSafely($voiceFile, 'attachment');
            }
        }

        if ($attachmentFile) {
            $attachmentPath = QuickTaskAttachmentSecurity::storeSafely($attachmentFile, 'attachment');
        }

        $taskCost = (isset($data['task_cost']) && $data['task_cost'] !== '' && $data['task_cost'] !== null)
            ? (float)$data['task_cost']
            : null;

        if ($taskCost === null && !empty($data['assigned_to'])) {
            $assigneeUser = User::find($data['assigned_to']);
            $isPerTask = $assigneeUser && (($assigneeUser->work_type instanceof \App\Enums\WorkType)
                ? $assigneeUser->work_type === \App\Enums\WorkType::PER_TASK
                : $assigneeUser->work_type === 'per_task');
            if ($isPerTask && $assigneeUser->default_task_rate) {
                $taskCost = (float)$assigneeUser->default_task_rate;
            }
        }

        $task = QuickTask::create([
            'created_by' => $creatorId,
            'assigned_to' => $data['assigned_to'],
            'title' => $data['title'] ?? 'مهمة سريعة بدون عنوان',
            'description' => $data['description'] ?? null,
            'voice_record_path' => $voicePath,
            'attachment_path' => $attachmentPath,
            'deadline' => $data['deadline'],
            'estimated_hours' => isset($data['estimated_hours']) ? (float)$data['estimated_hours'] : 1.00,
            'is_urgent' => !empty($data['is_urgent']),
            'status' => 'pending',
            'task_cost' => $taskCost,
        ]);

        // 🔔 إشعار داخلي: إسناد مهمة سريعة جديدة للموظف
        try {
            $assignee = User::find($task->assigned_to);
            $creator = $creatorId ? User::find($creatorId) : null;
            if ($assignee && (int)$assignee->id !== (int)$creatorId) {
                $tplService = app(\App\Services\NotificationTemplateService::class);
                $tplKey = 'quick_task_created';

                if ($tplService->isEnabled($tplKey)) {
                    $templateData = $this->getQuickTaskTemplateData($task, $assignee, $creator);
                    $creatorName = $templateData['creator_name'];
                    $deadlineFormatted = $templateData['deadline'];

                    $title = $tplService->renderTitle($tplKey, $templateData) ?? 'مهمة سريعة جديدة ⚡';
                    $body = $tplService->render($tplKey, $templateData, false) ?? ("قام {$creatorName} بإسناد مهمة سريعة جديدة لك: \"{$task->title}\"" . ($deadlineFormatted ? " (الديدلاين: {$deadlineFormatted})" : ''));

                    Notification::send($assignee, new SystemNotification([
                        'title' => $title,
                        'body' => $body,
                        'url' => "/quick-tasks?task_id={$task->id}",
                        'icon' => 'clipboard-check',
                        'type' => 'quick_task_created'
                    ]));
                }
            }
        } catch (\Throwable $e) {
            Log::warning('QuickTask Notification Error (createTask): ' . $e->getMessage());
        }

        // 🔄 تشغيل الترحيل التلقائي إذا كانت المهمة عاجلة
        if (!empty($task->is_urgent) && $task->assigned_to && $task->deadline) {
            try {
                $urgentDate = \Carbon\Carbon::parse($task->deadline);
                $taskTitle = "مهمة سريعة: " . ($task->title ?? '');
                app(\App\Services\WorkloadCascadingService::class)->autoCascadeWorkload((int) $task->assigned_to, $urgentDate, $task, $taskTitle, 'quick_task');
            } catch (\Throwable $e) {
                Log::error("Error in autoCascadeWorkload for quick task {$task->id}: " . $e->getMessage());
            }
        }

        return $task;
    }

    public function reviewTask(QuickTask $task, array $data, $voiceFile = null, $attachmentFile = null, $reviewerId = null)
    {
        $voicePath = null;
        $attachmentPath = null;

        if ($voiceFile) {
            $type = QuickTaskAttachmentSecurity::classifyType($voiceFile->getClientOriginalName());
            if ($type === 'audio') {
                $voicePath = QuickTaskAttachmentSecurity::storeSafely($voiceFile, 'review_voice');
            } else {
                $attachmentPath = QuickTaskAttachmentSecurity::storeSafely($voiceFile, 'review_attachment');
            }
        }

        if ($attachmentFile) {
            $attachmentPath = QuickTaskAttachmentSecurity::storeSafely($attachmentFile, 'review_attachment');
        }

        $feedbackLog = $task->feedbackLogs()->create([
            'reviewer_id' => $reviewerId,
            'feedback_text' => $data['feedback_text'] ?? null,
            'voice_record_path' => $voicePath,
            'attachment_path' => $attachmentPath,
            'status_changed_to' => $data['status_changed_to'],
        ]);

        $wasCompleted = $task->status === 'completed';
        $wasUrgent = (bool) $task->is_urgent;

        $task->update([
            'status' => $data['status_changed_to']
        ]);

        // 🧹 تنظيف الساعات المرحلة عند إكمال المهمة + إرجاع المهام المتأثرة بطوارئها
        if (!$wasCompleted && $data['status_changed_to'] === 'completed') {
            try {
                $workloadService = app(\App\Services\WorkloadCascadingService::class);
                $workloadService->cleanupCompletedTaskShiftState('quick_task', $task->id);
                if ($wasUrgent && $task->assigned_to) {
                    $taskTitle = "مهمة سريعة: " . ($task->title ?? '');
                    $workloadService->autoRollbackWorkload((int) $task->assigned_to, $task, $taskTitle, 'quick_task');
                }
            } catch (\Throwable $e) {
                Log::error("Error in workload cleanup on reviewTask for quick task {$task->id}: " . $e->getMessage());
            }
        }

        // 🔔 إشعار داخلي: نتيجة المراجعة (اعتماد أو طلب تعديل) للموظف المنفذ
        try {
            $reviewer = $reviewerId ? User::find($reviewerId) : null;
            $assignee = User::find($task->assigned_to);

            if ($assignee && (int)$assignee->id !== (int)$reviewerId) {
                $tplService = app(\App\Services\NotificationTemplateService::class);

                if ($data['status_changed_to'] === 'completed') {
                    $tplKey = 'quick_task_approved';
                    if ($tplService->isEnabled($tplKey)) {
                        $templateData = $this->getQuickTaskTemplateData($task, $assignee, null, $reviewer);
                        $reviewerName = $templateData['reviewer_name'];

                        $title = $tplService->renderTitle($tplKey, $templateData) ?? 'اعتماد مهمة سريعة ✅';
                        $body = $tplService->render($tplKey, $templateData, false) ?? "تم اعتماد واكتمال مهمتك \"{$task->title}\" بنجاح من قِبل {$reviewerName}.";

                        Notification::send($assignee, new SystemNotification([
                            'title' => $title,
                            'body' => $body,
                            'url' => "/quick-tasks?task_id={$task->id}",
                            'icon' => 'check-circle',
                            'type' => 'quick_task_approved'
                        ]));
                    }
                } elseif ($data['status_changed_to'] === 'rejected') {
                    $tplKey = 'quick_task_rejected';
                    if ($tplService->isEnabled($tplKey)) {
                        $feedbackText = $data['feedback_text'] ?? 'يرجى مراجعة الملاحظات المسجلة';
                        $templateData = $this->getQuickTaskTemplateData($task, $assignee, null, $reviewer, [
                            'rejection_notes' => $feedbackText,
                            'rejection_reason' => $feedbackText,
                            'feedback_text' => $feedbackText,
                        ]);
                        $reviewerName = $templateData['reviewer_name'];
                        $notes = !empty($feedbackText) ? ' ملاحظات: ' . \Illuminate\Support\Str::limit($feedbackText, 60) : '';

                        $title = $tplService->renderTitle($tplKey, $templateData) ?? 'ملاحظات على المهمة السريعة ⚠️';
                        $body = $tplService->render($tplKey, $templateData, false) ?? "طلب {$reviewerName} تعديلات على مهمة \"{$task->title}\".{$notes}";

                        Notification::send($assignee, new SystemNotification([
                            'title' => $title,
                            'body' => $body,
                            'url' => "/quick-tasks?task_id={$task->id}",
                            'icon' => 'exclamation-circle',
                            'type' => 'quick_task_rejected'
                        ]));
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('QuickTask Notification Error (reviewTask): ' . $e->getMessage());
        }

        return $feedbackLog;
    }

    public function submitTask(QuickTask $task, array $data = [], $voiceFile = null, $attachmentFile = null, $userId = null)
    {
        $voicePath = null;
        $attachmentPath = null;

        if ($voiceFile) {
            $type = QuickTaskAttachmentSecurity::classifyType($voiceFile->getClientOriginalName());
            if ($type === 'audio') {
                $voicePath = QuickTaskAttachmentSecurity::storeSafely($voiceFile, 'submit_voice');
            } else {
                $attachmentPath = QuickTaskAttachmentSecurity::storeSafely($voiceFile, 'submit_attachment');
            }
        }

        if ($attachmentFile) {
            $attachmentPath = QuickTaskAttachmentSecurity::storeSafely($attachmentFile, 'submit_attachment');
        }

        $task->feedbackLogs()->create([
            'reviewer_id' => $userId ?? $task->assigned_to,
            'feedback_text' => $data['feedback_text'] ?? null,
            'voice_record_path' => $voicePath,
            'attachment_path' => $attachmentPath,
            'status_changed_to' => 'under_review',
        ]);

        $task->update(['status' => 'under_review']);
        $task->load(['creator', 'assignee', 'feedbackLogs.reviewer']);

        // 🔔 إشعار داخلي: تسليم المهمة للمراجعة والاعتماد (إشعار لصاحب التكليف أو مديري النظام)
        try {
            $submittingUser = User::find($userId ?? $task->assigned_to);
            $employeeName = $submittingUser ? $submittingUser->name : 'الموظف المنفذ';

            $recipients = collect();
            if ($task->created_by) {
                $creator = User::find($task->created_by);
                if ($creator && (int)$creator->id !== (int)($submittingUser?->id)) {
                    $recipients->push($creator);
                }
            }

            // إذا لم يكن منشئ المهمة موجوداً أو كان المنشئ هو نفسه المنفذ، يتم إشعار المديرين
            if ($recipients->isEmpty()) {
                $managers = User::where('role', 'manager')
                    ->where('id', '!=', $submittingUser?->id ?? 0)
                    ->get();
                $recipients = $recipients->merge($managers);
            }

            if ($recipients->isNotEmpty()) {
                $tplService = app(\App\Services\NotificationTemplateService::class);
                $tplKey = 'quick_task_submitted';

                if ($tplService->isEnabled($tplKey)) {
                    $templateData = $this->getQuickTaskTemplateData($task, $submittingUser, $task->creator);
                    $employeeName = $templateData['assignee_name'];

                    $title = $tplService->renderTitle($tplKey, $templateData) ?? 'تسليم مهمة سريعة للمراجعة 🚀';
                    $body = $tplService->render($tplKey, $templateData, false) ?? "قام {$employeeName} بتسليم مهمة \"{$task->title}\" للمراجعة والاعتماد.";

                    Notification::send($recipients->unique('id'), new SystemNotification([
                        'title' => $title,
                        'body' => $body,
                        'url' => "/quick-tasks?task_id={$task->id}",
                        'icon' => 'paper-plane',
                        'type' => 'quick_task_submitted'
                    ]));
                }
            }
        } catch (\Throwable $e) {
            Log::warning('QuickTask Notification Error (submitTask): ' . $e->getMessage());
        }

        return $task;
    }

    public function updateTask(QuickTask $task, array $data, $voiceFile = null, $attachmentFile = null)
    {
        $oldAssigneeId = (int)$task->assigned_to;
        $newAssigneeId = isset($data['assigned_to']) ? (int)$data['assigned_to'] : $oldAssigneeId;
        $wasUrgent = (bool)$task->is_urgent;
        $wasCompleted = $task->status === 'completed';
        $oldDeadlineStr = $task->deadline ? $task->deadline->format('Y-m-d H:i:s') : null;
        $oldHours = (float)($task->estimated_hours ?? 1.0);
        $authUserId = auth()->id();
        $updaterName = auth()->user() ? auth()->user()->name : 'الإدارة';

        $voicePath = $task->voice_record_path;
        $attachmentPath = $task->attachment_path;

        if ($voiceFile) {
            if ($voicePath && File::exists(public_path($voicePath))) {
                File::delete(public_path($voicePath));
            }

            $type = QuickTaskAttachmentSecurity::classifyType($voiceFile->getClientOriginalName());
            if ($type === 'audio') {
                $voicePath = QuickTaskAttachmentSecurity::storeSafely($voiceFile, 'voice_update');
            } else {
                $attachmentPath = QuickTaskAttachmentSecurity::storeSafely($voiceFile, 'attachment_update');
            }
        }

        if ($attachmentFile) {
            if ($attachmentPath && File::exists(public_path($attachmentPath))) {
                File::delete(public_path($attachmentPath));
            }
            $attachmentPath = QuickTaskAttachmentSecurity::storeSafely($attachmentFile, 'attachment_update');
        }

        $updateFields = [
            'assigned_to' => $newAssigneeId,
            'title' => array_key_exists('title', $data) ? $data['title'] : $task->title,
            'description' => array_key_exists('description', $data) ? $data['description'] : $task->description,
            'voice_record_path' => $voicePath,
            'attachment_path' => $attachmentPath,
            'deadline' => $data['deadline'] ?? $task->deadline,
        ];

        $newDeadlineStr = !empty($updateFields['deadline'])
            ? \Carbon\Carbon::parse($updateFields['deadline'])->format('Y-m-d H:i:s')
            : null;
        $deadlineChanged = array_key_exists('deadline', $data) && !empty($data['deadline']) && ($oldDeadlineStr !== $newDeadlineStr);

        if ($deadlineChanged) {
            $updateFields['is_displaced'] = false;
            $updateFields['original_deadline'] = null;
            $updateFields['displaced_reason'] = null;
        }

        if (array_key_exists('estimated_hours', $data)) {
            $updateFields['estimated_hours'] = (float)$data['estimated_hours'];
        }
        if (array_key_exists('is_urgent', $data)) {
            $updateFields['is_urgent'] = (bool)$data['is_urgent'];
        }
        if (array_key_exists('task_cost', $data)) {
            $updateFields['task_cost'] = ($data['task_cost'] !== null && $data['task_cost'] !== '') ? (float)$data['task_cost'] : null;
        }

        $task->update($updateFields);

        // 🔄 مزامنة تخصيصات الساعات والترحيل التلقائي للطوارئ
        $workloadService = app(\App\Services\WorkloadCascadingService::class);
        $assigneeChanged = ($oldAssigneeId !== $newAssigneeId);
        $hoursChanged = array_key_exists('estimated_hours', $updateFields) && ((float)$updateFields['estimated_hours'] !== $oldHours);
        $isUrgentNow = (bool)$task->is_urgent;

        if ($deadlineChanged) {
            $workloadService->clearAllAllocations('quick_task', $task->id);
        }
        if ($assigneeChanged && $oldAssigneeId > 0) {
            $workloadService->clearAllAllocations('quick_task', $task->id, $oldAssigneeId);
            if ($task->is_displaced && !$deadlineChanged) {
                $task->is_displaced = false;
                $task->displaced_reason = null;
                $task->saveQuietly();
            }
        }
        if ($hoursChanged && $newAssigneeId > 0) {
            $workloadService->reconcileEstimatedHours('quick_task', $task->id, $newAssigneeId, $workloadService->getQuickTaskEstimatedHours($task));
        }

        $taskTitle = "مهمة سريعة: " . ($task->title ?? '');
        try {
            if (!$wasUrgent && $isUrgentNow && !$wasCompleted) {
                if ($newAssigneeId > 0 && $task->deadline) {
                    $workloadService->autoCascadeWorkload($newAssigneeId, \Carbon\Carbon::parse($task->deadline), $task, $taskTitle, 'quick_task');
                }
            } elseif ($wasUrgent && !$isUrgentNow) {
                $userToRollback = $newAssigneeId ?: $oldAssigneeId;
                if ($userToRollback > 0) {
                    $workloadService->autoRollbackWorkload($userToRollback, $task, $taskTitle, 'quick_task');
                }
            } elseif ($wasUrgent && $isUrgentNow && !$wasCompleted && ($assigneeChanged || $deadlineChanged)) {
                if ($assigneeChanged && $oldAssigneeId > 0) {
                    $workloadService->autoRollbackWorkload($oldAssigneeId, $task, $taskTitle, 'quick_task');
                } elseif ($deadlineChanged && $newAssigneeId > 0) {
                    $workloadService->autoRollbackWorkload($newAssigneeId, $task, $taskTitle, 'quick_task');
                }
                if ($newAssigneeId > 0 && $task->deadline) {
                    $workloadService->autoCascadeWorkload($newAssigneeId, \Carbon\Carbon::parse($task->deadline), $task, $taskTitle, 'quick_task');
                }
            }
        } catch (\Throwable $e) {
            Log::error("Error in workload update sync for quick task {$task->id}: " . $e->getMessage());
        }

        // 🔔 إشعار داخلي: عند تعديل المهمة أو إعادة إسنادها لموظف آخر
        try {
            if ($oldAssigneeId !== $newAssigneeId) {
                $newAssignee = User::find($newAssigneeId);
                if ($newAssignee && (int)$newAssignee->id !== (int)$authUserId) {
                    Notification::send($newAssignee, new SystemNotification([
                        'title' => 'تم تحويل مهمة سريعة لك 🎯',
                        'body' => "تم إسناد مهمة \"{$task->title}\" إليك بواسطة {$updaterName}.",
                        'url' => "/quick-tasks?task_id={$task->id}",
                        'icon' => 'clipboard-check',
                        'type' => 'quick_task_reassigned'
                    ]));
                }
            } else {
                $assignee = User::find($newAssigneeId);
                if ($assignee && (int)$assignee->id !== (int)$authUserId) {
                    Notification::send($assignee, new SystemNotification([
                        'title' => 'تحديث في المهمة السريعة ✏️',
                        'body' => "قام {$updaterName} بتحديث تفاصيل مهمة \"{$task->title}\".",
                        'url' => "/quick-tasks?task_id={$task->id}",
                        'icon' => 'pencil',
                        'type' => 'quick_task_updated'
                    ]));
                }
            }
        } catch (\Throwable $e) {
            Log::warning('QuickTask Notification Error (updateTask): ' . $e->getMessage());
        }

        return $task;
    }

    public function deleteTask(QuickTask $task)
    {
        $taskTitle = $task->title;
        $assigneeId = $task->assigned_to;
        $wasUrgent = (bool)$task->is_urgent;
        $authUserId = auth()->id();
        $deleterName = auth()->user() ? auth()->user()->name : 'الإدارة';

        $workloadService = app(\App\Services\WorkloadCascadingService::class);
        $workloadService->clearAllAllocations('quick_task', $task->id);

        if ($task->voice_record_path && File::exists(public_path($task->voice_record_path))) {
            File::delete(public_path($task->voice_record_path));
        }

        if ($task->attachment_path && File::exists(public_path($task->attachment_path))) {
            File::delete(public_path($task->attachment_path));
        }

        foreach ($task->feedbackLogs as $log) {
            if ($log->voice_record_path && File::exists(public_path($log->voice_record_path))) {
                File::delete(public_path($log->voice_record_path));
            }
            if ($log->attachment_path && File::exists(public_path($log->attachment_path))) {
                File::delete(public_path($log->attachment_path));
            }
        }

        $deleted = $task->delete();

        // ↩️ إذا كانت المهمة المحذوفة عاجلة، نُرجع المهام المرحّلة بسببها
        if ($wasUrgent && $assigneeId) {
            try {
                $workloadService->autoRollbackWorkload((int)$assigneeId, $task, "مهمة سريعة: " . ($taskTitle ?? ''), 'quick_task');
            } catch (\Throwable $e) {
                Log::error("Error in autoRollbackWorkload on delete quick task {$task->id}: " . $e->getMessage());
            }
        }

        // 🔔 إشعار داخلي: إلغاء / حذف المهمة للموظف المكلف
        try {
            $assignee = User::find($assigneeId);
            if ($assignee && (int)$assignee->id !== (int)$authUserId) {
                Notification::send($assignee, new SystemNotification([
                    'title' => 'إلغاء مهمة سريعة 🗑️',
                    'body' => "تم إلغاء وحذف مهمة \"{$taskTitle}\" من قِبل {$deleterName}.",
                    'url' => '/quick-tasks',
                    'icon' => 'trash',
                    'type' => 'quick_task_deleted'
                ]));
            }
        } catch (\Throwable $e) {
            Log::warning('QuickTask Notification Error (deleteTask): ' . $e->getMessage());
        }

        return $deleted;
    }

    /**
     * تجهيز بيانات واستبدالات قالب إشعارات المهام السريعة
     */
    private function getQuickTaskTemplateData(QuickTask $task, ?User $assignee = null, ?User $creator = null, ?User $reviewer = null, array $extra = []): array
    {
        $assigneeUser = $assignee ?? ($task->assigned_to ? User::find($task->assigned_to) : null);
        $creatorUser = $creator ?? ($task->created_by ? User::find($task->created_by) : null);
        $reviewerUser = $reviewer ?? (auth()->check() ? auth()->user() : null);

        $assigneeName = $assigneeUser ? $assigneeUser->name : 'الموظف';
        $creatorName = $creatorUser ? $creatorUser->name : 'المدير';
        $reviewerName = $reviewerUser ? $reviewerUser->name : $creatorName;
        $rejectionNotes = $extra['rejection_notes'] ?? $extra['feedback_text'] ?? '';
        $completedAt = $extra['completed_at'] ?? match ($task->status) {
            'completed' => $task->completed_at ?? $task->updated_at,
            'under_review' => $task->submitted_at ?? $task->updated_at,
            default => null,
        };

        $timeData = app(\App\Services\NotificationDeadlineFormatter::class)->forDeadline($task->deadline, [
            'source_type' => 'quick_task',
            'source_id' => $task->id,
            'user' => $assigneeUser,
            'original_deadline' => $task->original_deadline,
            'is_displaced' => (bool)$task->is_displaced,
            'displaced_reason' => $task->displaced_reason,
            'completed_at' => $completedAt,
        ]);

        return array_merge([
            'task_title' => $task->title ?? 'مهمة سريعة',
            'deadline' => $timeData['deadline'],
            'due_date' => $timeData['deadline'],
            'time_remaining' => $timeData['time_remaining'],
            'deadline_status' => $timeData['deadline_status'],
            'shift_note' => $timeData['shift_note'],
            'sent_at' => $timeData['sent_at'],
            'assignee_name' => $assigneeName,
            'creator_name' => $creatorName,
            'reviewer_name' => $reviewerName,
            // Aliases
            'employee_name' => $assigneeName,
            'user_name' => $assigneeName,
            'manager_name' => $creatorName,
            'rejection_notes' => $rejectionNotes,
            'rejection_reason' => $rejectionNotes,
            'link' => url("/quick-tasks?task_id={$task->id}"),
        ], $extra);
    }
}