<?php

namespace App\Modules\Leaves\Services;

use App\Models\User;
use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Modules\Leaves\Enums\LeaveDeductionSource;
use App\Modules\Leaves\Enums\LeaveLedgerAction;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveBalance;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Models\LeaveType;
use App\Modules\Notifications\Notifications\SystemNotification;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class LeaveRequestService
{
    public function __construct(
        protected LeaveCalculatorService $calculatorService,
        protected LeaveBalanceService $balanceService,
        protected LeaveWorkScheduleService $scheduleService
    ) {}

    /**
     * Evaluate all eligibility, notice, working-days, overlap, attachment, and balance rules
     * cleanly in one place so /preview and submit() never drift.
     *
     * @return array<string, mixed>
     */
    public function evaluatePreview(
        User $employee,
        LeaveType $leaveType,
        array $input,
        bool $allowNoticeOverride = false
    ): array {
        $errors = [];
        $warnings = [];

        if (!$leaveType->is_active) {
            $errors['leave_type_id'][] = "نوع الإجازة ({$leaveType->name}) معطّل حالياً ولا يمكن تقديم طلبات عليه.";
        }

        if (!$this->balanceService->isUserEligibleForType($employee, $leaveType)) {
            $errors['leave_type_id'][] = "نوع دوامك الحالي غير مؤهل للحصول على إجازة ({$leaveType->name}).";
        }

        $startDateStr = (string) $input['start_date'];
        $endDateStr = (string) $input['end_date'];
        $isHalfDay = (bool) ($input['is_half_day'] ?? false);
        $halfDayPeriod = isset($input['half_day_period']) && $input['half_day_period'] !== ''
            ? (string) $input['half_day_period']
            : null;

        $start = Carbon::parse($startDateStr)->startOfDay();
        $end = Carbon::parse($endDateStr)->startOfDay();

        if ($start->year !== $end->year) {
            $errors['end_date'][] = 'في حال امتداد الإجازة عبر سنتين مختلفتين، يرجى تقديم طلب منفصل لكل سنة لضمان دقة أرصدة العام.';
        }

        // Probation informational warning
        if ($employee->probation_ends_at && $start->lte(Carbon::parse($employee->probation_ends_at))) {
            $warnings[] = 'تنبيه: تاريخ الإجازة يقع ضمن فترة الاختبار المقررة للموظف (تنتهي في ' . $employee->probation_ends_at->format('Y-m-d') . ').';
        }

        // 1. Advance notice & backdate validation
        $today = Carbon::today();
        $daysAhead = (int) $today->diffInDays($start, false);
        $minNotice = (int) $leaveType->min_notice_days;
        $allowBackdated = (int) $leaveType->allow_backdated_days;

        if ($minNotice > 0) {
            $earliestAllowed = $today->copy()->addDays($minNotice);
            if ($daysAhead < $minNotice && !$allowNoticeOverride) {
                $errors['start_date'][] = "نوع الإجازة ({$leaveType->name}) يتطلب التقديم المسبق قبل موعد البداية بـ {$minNotice} أيام على الأقل. أقرب تاريخ بداية متاح لك هو: {$earliestAllowed->format('Y-m-d')}.";
            } elseif ($daysAhead < $minNotice && $allowNoticeOverride) {
                $warnings[] = "تم تفعيل استثناء الإشعار المسبق لهذه الإجازة (المطلوب عادة {$minNotice} أيام).";
            }
        } elseif ($daysAhead < 0) {
            $daysPast = abs($daysAhead);
            if ($daysPast > $allowBackdated) {
                $errors['start_date'][] = $allowBackdated > 0
                    ? "لا يمكن تقديم طلب بأثر رجعي أكثر من {$allowBackdated} يوم/أيام لنوع ({$leaveType->name})."
                    : "نوع الإجازة ({$leaveType->name}) لا يسمح بتقديم طلبات بأثر رجعي لتواريخ سابقة.";
            }
        }

        // 2. Working days calculation using Employee -> Department -> Company schedule
        $calc = null;
        if (!$end->lt($start)) {
            if ($isHalfDay && !$start->equalTo($end)) {
                $errors['is_half_day'][] = 'نصف اليوم متاح فقط عند اختيار يوم واحد (تاريخ البداية مطابق لتاريخ النهاية).';
            } elseif ($isHalfDay && !$leaveType->allow_half_day) {
                $errors['is_half_day'][] = "نوع الإجازة ({$leaveType->name}) لا يدعم نظام نصف اليوم.";
            } else {
                $calc = $this->calculatorService->calculateDays($employee, $leaveType, $start, $end, $isHalfDay);
                if (bccomp($calc['working_days_count'], '0.00', 2) <= 0) {
                    $errors['start_date'][] = 'الفترة المختارة تقع بالكامل ضمن أيام العطلة الأسبوعية أو العطلات الرسمية المقررة لك (عدد أيام العمل الفعلية = 0).';
                }
            }
        } else {
            $errors['end_date'][] = 'تاريخ نهاية الإجازة يجب أن يكون مساوياً أو لاحقاً لتاريخ البداية.';
        }

        $workingDaysNeeded = $calc ? $calc['working_days_count'] : '0.00';

        // 3. Max consecutive working days check (e.g. max 2 days for casual)
        if ($calc && $leaveType->max_consecutive_days !== null) {
            $maxConsec = (float) $leaveType->max_consecutive_days;
            if ((float) $workingDaysNeeded > $maxConsec) {
                $errors['end_date'][] = "الحد الأقصى المسموح به في الطلب الواحد لنوع ({$leaveType->name}) هو {$leaveType->max_consecutive_days} أيام عمل متصلة.";
            }
        }

        // 4. Attachment requirement calculation
        $requiresAttachmentNow = (bool) $leaveType->requires_attachment;
        if (!$requiresAttachmentNow && $leaveType->attachment_after_days !== null && bccomp($workingDaysNeeded, (string) $leaveType->attachment_after_days, 2) === 1) {
            $requiresAttachmentNow = true;
        }

        // 5. Overlap check
        $overlapping = $this->findOverlappingRequests($employee->id, $startDateStr, $endDateStr, $isHalfDay, $halfDayPeriod);
        if ($overlapping->isNotEmpty()) {
            $firstConflict = $overlapping->first();
            $errors['start_date'][] = "يوجد تعارض مع طلب إجازة آخر ({$firstConflict->request_number}) من {$firstConflict->start_date->format('Y-m-d')} إلى {$firstConflict->end_date->format('Y-m-d')}.";
        }

        // 6. Balance sufficiency check (respecting independent, from_annual pool, and unpaid)
        $balanceCheck = $this->checkBalanceAvailability($employee, $leaveType, (int) $start->year, $workingDaysNeeded);
        if (!$balanceCheck['sufficient'] && !empty($balanceCheck['error'])) {
            $errors['leave_type_id'][] = $balanceCheck['error'];
        }

        // 7. Team / department conflict preview
        $teamConflicts = $this->findTeamConflicts($employee, $startDateStr, $endDateStr);
        if ($teamConflicts->isNotEmpty()) {
            $warnings[] = 'تنبيه تنسيقي: يوجد ' . $teamConflicts->count() . ' من زملاء القسم لديهم إجازة متداخلة خلال نفس الفترة.';
        }

        return [
            'is_valid' => empty($errors),
            'errors' => $errors,
            'warnings' => $warnings,
            'calculation' => $calc,
            'requires_attachment_now' => $requiresAttachmentNow,
            'earliest_allowed_start_date' => $minNotice > 0 ? $today->copy()->addDays($minNotice)->format('Y-m-d') : null,
            'balance_impact' => $balanceCheck,
            'team_conflicts' => $teamConflicts->values()->all(),
        ];
    }

    /**
     * Submit a new leave request atomically with balance reservation.
     */
    public function submitRequest(
        User $employee,
        array $data,
        ?UploadedFile $attachment = null,
        bool $allowNoticeOverride = false,
        ?User $actingUser = null
    ): LeaveRequest {
        $leaveType = LeaveType::findOrFail((int) $data['leave_type_id']);
        $employee->loadMissing('departments:id,name,weekend_days');

        $evaluation = $this->evaluatePreview($employee, $leaveType, $data, $allowNoticeOverride);

        if ($evaluation['requires_attachment_now'] && !$attachment) {
            $evaluation['errors']['attachment'][] = "إرفاق مستند أو تقرير طبي إلزامي لطلب إجازة ({$leaveType->name}) بهذه المدة.";
        }

        if (!empty($evaluation['errors'])) {
            throw ValidationException::withMessages($evaluation['errors']);
        }

        $calc = $evaluation['calculation'];
        $start = Carbon::parse((string) $data['start_date'])->startOfDay();
        $year = (int) $start->year;
        $daysNeeded = $calc['working_days_count'];

        // Ensure balances exist outside lock
        $this->balanceService->ensureUserYearBalances($employee, $year, true, $actingUser?->id);

        $attachmentPath = null;
        if ($attachment) {
            $attachmentPath = $attachment->store('leaves/attachments', 'public');
        }

        try {
            $created = DB::transaction(function () use (
                $employee,
                $leaveType,
                $data,
                $calc,
                $year,
                $daysNeeded,
                $attachmentPath,
                $allowNoticeOverride,
                $actingUser
            ) {
                $isHalfDay = (bool) ($data['is_half_day'] ?? false);
                $halfDayPeriod = $isHalfDay ? ($data['half_day_period'] ?? null) : null;

                // Re-verify overlap inside transaction to avoid concurrent duplicate submission
                $overlapping = $this->findOverlappingRequests(
                    $employee->id,
                    $calc['start_date'],
                    $calc['end_date'],
                    $isHalfDay,
                    $halfDayPeriod,
                    true
                );

                if ($overlapping->isNotEmpty()) {
                    $firstConflict = $overlapping->first();
                    throw ValidationException::withMessages([
                        'start_date' => ["يوجد تعارض مع طلب إجازة آخر ({$firstConflict->request_number}) في نفس التواريخ."],
                    ]);
                }

                $requestNumber = $this->generateRequestNumber($year);

                $leaveRequest = LeaveRequest::create([
                    'request_number' => $requestNumber,
                    'user_id' => $employee->id,
                    'leave_type_id' => $leaveType->id,
                    'start_date' => $calc['start_date'],
                    'end_date' => $calc['end_date'],
                    'is_half_day' => $isHalfDay,
                    'half_day_period' => $halfDayPeriod,
                    'working_days_count' => $daysNeeded,
                    'calendar_days_count' => $calc['calendar_days_count'],
                    'effective_weekend_days' => $calc['effective_weekend_days'],
                    'excluded_days_snapshot' => $calc['excluded_days_snapshot'],
                    'status' => LeaveRequestStatus::PENDING->value,
                    'reason' => trim((string) $data['reason']),
                    'attachment_path' => $attachmentPath,
                    'notice_override' => $allowNoticeOverride && $leaveType->min_notice_days > 0,
                ]);

                $this->mutateBalancesForRequest($leaveRequest, $leaveType, 'reserve', $actingUser?->id);

                return $leaveRequest->load(['user.departments:id,name', 'leaveType']);
            });

            $this->notifyApproversOnSubmission($created);

            return $created;
        } catch (\Throwable $e) {
            if ($attachmentPath) {
                Storage::disk('public')->delete($attachmentPath);
            }
            throw $e;
        }
    }

    /**
     * Approve a pending leave request atomically (pending_days -> used_days).
     */
    public function approveRequest(LeaveRequest $request, User $reviewer): LeaveRequest
    {
        return DB::transaction(function () use ($request, $reviewer) {
            $locked = LeaveRequest::with('leaveType')->lockForUpdate()->findOrFail($request->id);

            $currentStatus = $locked->status instanceof LeaveRequestStatus
                ? $locked->status
                : LeaveRequestStatus::from((string) $locked->status);

            if ($currentStatus !== LeaveRequestStatus::PENDING) {
                throw ValidationException::withMessages([
                    'status' => ['يمكن الموافقة فقط على الطلبات التي لا تزال قيد المراجعة.'],
                ]);
            }

            $this->mutateBalancesForRequest($locked, $locked->leaveType, 'consume', $reviewer->id);

            $locked->status = LeaveRequestStatus::APPROVED->value;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = now();
            $locked->rejection_reason = null;
            $locked->save();

            return $locked->fresh(['user.departments:id,name', 'leaveType', 'reviewer:id,name']);
        });
    }

    /**
     * Dispatch approval notification cleanly outside DB transaction.
     */
    public function approveRequestAndNotify(LeaveRequest $request, User $reviewer): LeaveRequest
    {
        $approved = $this->approveRequest($request, $reviewer);
        $this->notifyRequester(
            $approved,
            'تم اعتماد طلب إجازتك',
            "تمت الموافقة على طلب {$approved->leaveType?->name} ({$approved->request_number}) لمدة {$approved->working_days_count} يوم.",
            'leave_approved'
        );
        return $approved;
    }

    /**
     * Reject a pending leave request atomically and release pending balance.
     */
    public function rejectRequest(LeaveRequest $request, User $reviewer, string $reason): LeaveRequest
    {
        return DB::transaction(function () use ($request, $reviewer, $reason) {
            $locked = LeaveRequest::with('leaveType')->lockForUpdate()->findOrFail($request->id);

            $currentStatus = $locked->status instanceof LeaveRequestStatus
                ? $locked->status
                : LeaveRequestStatus::from((string) $locked->status);

            if ($currentStatus !== LeaveRequestStatus::PENDING) {
                throw ValidationException::withMessages([
                    'status' => ['يمكن رفض الطلبات التي لا تزال قيد المراجعة فقط.'],
                ]);
            }

            $this->mutateBalancesForRequest($locked, $locked->leaveType, 'release', $reviewer->id);

            $locked->status = LeaveRequestStatus::REJECTED->value;
            $locked->reviewed_by = $reviewer->id;
            $locked->reviewed_at = now();
            $locked->rejection_reason = trim($reason);
            $locked->save();

            $fresh = $locked->fresh(['user.departments:id,name', 'leaveType', 'reviewer:id,name']);
            $this->notifyRequester(
                $fresh,
                'تم رفض طلب الإجازة',
                "تم رفض طلب {$fresh->leaveType?->name} ({$fresh->request_number}). السبب: {$fresh->rejection_reason}",
                'leave_rejected'
            );

            return $fresh;
        });
    }

    /**
     * Cancel a pending or approved leave request and release/refund held balance.
     */
    public function cancelRequest(
        LeaveRequest $request,
        User $actor,
        ?string $reason,
        bool $hasApproverPrivilege
    ): LeaveRequest {
        return DB::transaction(function () use ($request, $actor, $reason, $hasApproverPrivilege) {
            $locked = LeaveRequest::with('leaveType')->lockForUpdate()->findOrFail($request->id);

            $currentStatus = $locked->status instanceof LeaveRequestStatus
                ? $locked->status
                : LeaveRequestStatus::from((string) $locked->status);

            if (!$currentStatus->holdsBalance()) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن إلغاء طلب مرفوض أو ملغي بالفعل.'],
                ]);
            }

            if ((int) $locked->user_id !== (int) $actor->id && !$hasApproverPrivilege) {
                throw ValidationException::withMessages([
                    'user_id' => ['غير مصرح لك بإلغاء طلب إجازة موظف آخر.'],
                ]);
            }

            if ($currentStatus === LeaveRequestStatus::APPROVED) {
                $start = Carbon::parse($locked->start_date)->startOfDay();
                if (!$hasApproverPrivilege && !$start->gt(Carbon::today())) {
                    throw ValidationException::withMessages([
                        'status' => ['لا يمكن للموظف إلغاء إجازة معتمدة بعد حلول تاريخ بدايتها؛ يرجى التواصل مع الإدارة.'],
                    ]);
                }

                if ($hasApproverPrivilege && empty(trim((string) $reason))) {
                    throw ValidationException::withMessages([
                        'cancellation_reason' => ['يرجى إدخال سبب إلغاء الإجازة المعتمدة لأغراض الرقابة والتدقيق.'],
                    ]);
                }

                $this->mutateBalancesForRequest($locked, $locked->leaveType, 'refund', $actor->id);
            } else {
                $this->mutateBalancesForRequest($locked, $locked->leaveType, 'release', $actor->id);
            }

            $locked->status = LeaveRequestStatus::CANCELLED->value;
            $locked->cancelled_by = $actor->id;
            $locked->cancelled_at = now();
            $locked->cancellation_reason = $reason ? trim($reason) : 'إلغاء الطلب بواسطة مقدم الطلب';
            $locked->save();

            $fresh = $locked->fresh(['user.departments:id,name', 'leaveType', 'reviewer:id,name', 'canceller:id,name']);
            if ((int) $fresh->user_id !== (int) $actor->id) {
                $this->notifyRequester(
                    $fresh,
                    'تم إلغاء طلب الإجازة واسترداد الرصيد',
                    "قامت الإدارة بإلغاء الإجازة ({$fresh->request_number}) واسترداد {$fresh->working_days_count} يوم إلى رصيدك.",
                    'leave_cancelled'
                );
            }

            return $fresh;
        });
    }

    protected function notifyApproversOnSubmission(LeaveRequest $leaveRequest): void
    {
        try {
            $approvers = User::query()
                ->where('id', '!=', $leaveRequest->user_id)
                ->where(function ($q) {
                    $q->where('role', \App\Enums\Role::MANAGER->value)
                        ->orWhereHas('permissions', fn ($pq) => $pq->where('code', 'leaves.approve'));
                })
                ->get();

            if ($approvers->isEmpty()) {
                return;
            }

            Notification::send($approvers, new SystemNotification([
                'title' => 'طلب إجازة جديد بانتظار المراجعة',
                'body' => "قدّم {$leaveRequest->user?->name} طلب {$leaveRequest->leaveType?->name} لمدة {$leaveRequest->working_days_count} يوم ({$leaveRequest->start_date?->format('Y-m-d')}).",
                'url' => '/leaves?tab=team',
                'icon' => 'calendar',
                'type' => 'leave_submitted',
                'leave_request_id' => $leaveRequest->id,
            ]));
        } catch (\Throwable $e) {
            Log::warning('Failed to notify leave approvers: ' . $e->getMessage());
        }
    }

    protected function notifyRequester(LeaveRequest $leaveRequest, string $title, string $body, string $type): void
    {
        try {
            if (!$leaveRequest->user) {
                return;
            }

            $leaveRequest->user->notify(new SystemNotification([
                'title' => $title,
                'body' => $body,
                'url' => '/leaves?tab=my',
                'icon' => 'calendar',
                'type' => $type,
                'leave_request_id' => $leaveRequest->id,
            ]));
        } catch (\Throwable $e) {
            Log::warning('Failed to notify leave requester: ' . $e->getMessage());
        }
    }

    /**
     * List requests for either self-service or team/manager review with summary counts.
     *
     * @return array{paginator: LengthAwarePaginator, summary: array<string, int>}
     */
    public function listRequests(array $filters = [], ?int $onlyUserId = null): array
    {
        $baseQuery = LeaveRequest::query();

        if ($onlyUserId !== null) {
            $baseQuery->where('user_id', $onlyUserId);
        } elseif (!empty($filters['user_id'])) {
            $baseQuery->where('user_id', (int) $filters['user_id']);
        }

        if (!empty($filters['leave_type_id'])) {
            $baseQuery->where('leave_type_id', (int) $filters['leave_type_id']);
        }

        if (!empty($filters['department_id'])) {
            $deptId = (int) $filters['department_id'];
            $baseQuery->whereHas('user.departments', fn ($q) => $q->where('departments.id', $deptId));
        }

        if (!empty($filters['start_date'])) {
            $baseQuery->whereDate('end_date', '>=', $filters['start_date']);
        }

        if (!empty($filters['end_date'])) {
            $baseQuery->whereDate('start_date', '<=', $filters['end_date']);
        }

        if (!empty($filters['year'])) {
            $baseQuery->whereYear('start_date', (int) $filters['year']);
        }

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $baseQuery->where(function ($q) use ($search) {
                $q->where('request_number', 'like', "%{$search}%")
                    ->orWhere('reason', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$search}%"));
            });
        }

        $statsRow = (clone $baseQuery)
            ->toBase()
            ->selectRaw("
                COUNT(*) as total_count,
                SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count,
                SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as approved_count,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected_count
            ")
            ->first();

        if (!empty($filters['status'])) {
            $baseQuery->where('status', $filters['status']);
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 20), 5), 100);
        $paginator = $baseQuery
            ->with([
                'user:id,name,job_title',
                'user.departments:id,name',
                'leaveType',
                'reviewer:id,name',
                'canceller:id,name',
            ])
            ->latest('id')
            ->paginate($perPage);

        return [
            'paginator' => $paginator,
            'summary' => [
                'total_count' => (int) ($statsRow->total_count ?? 0),
                'pending_count' => (int) ($statsRow->pending_count ?? 0),
                'approved_count' => (int) ($statsRow->approved_count ?? 0),
                'rejected_count' => (int) ($statsRow->rejected_count ?? 0),
            ],
        ];
    }

    /**
     * Find colleagues in the same department(s) with pending or approved leaves overlapping the window.
     */
    public function findTeamConflicts(User $employee, string $startDate, string $endDate, ?int $ignoreRequestId = null): Collection
    {
        $deptIds = $employee->relationLoaded('departments')
            ? $employee->departments->pluck('id')->all()
            : $employee->departments()->pluck('departments.id')->all();

        if (empty($deptIds)) {
            return collect();
        }

        $query = LeaveRequest::query()
            ->with(['user:id,name,job_title', 'leaveType:id,name,color'])
            ->where('user_id', '!=', $employee->id)
            ->whereIn('status', [LeaveRequestStatus::PENDING->value, LeaveRequestStatus::APPROVED->value])
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate)
            ->whereHas('user.departments', fn ($q) => $q->whereIn('departments.id', $deptIds));

        if ($ignoreRequestId !== null) {
            $query->where('id', '!=', $ignoreRequestId);
        }

        return $query->get()->map(fn (LeaveRequest $r) => [
            'id' => $r->id,
            'request_number' => $r->request_number,
            'user_id' => $r->user_id,
            'employee_name' => $r->user?->name,
            'job_title' => $r->user?->job_title,
            'leave_type_name' => $r->leaveType?->name,
            'leave_type_color' => $r->leaveType?->color,
            'start_date' => $r->start_date?->format('Y-m-d'),
            'end_date' => $r->end_date?->format('Y-m-d'),
            'status' => $r->status instanceof LeaveRequestStatus ? $r->status->value : (string) $r->status,
            'status_label' => $r->status instanceof LeaveRequestStatus ? $r->status->labelAr() : (string) $r->status,
        ]);
    }

    /**
     * Calendar feed of team approved/pending leaves + public holidays inside a date window.
     *
     * @return array<string, mixed>
     */
    public function getCalendarData(string $startDate, string $endDate, array $filters = []): array
    {
        $reqQuery = LeaveRequest::query()
            ->with(['user:id,name,job_title', 'user.departments:id,name', 'leaveType:id,code,name,color'])
            ->whereIn('status', [LeaveRequestStatus::APPROVED->value, LeaveRequestStatus::PENDING->value])
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate);

        if (!empty($filters['department_id'])) {
            $deptId = (int) $filters['department_id'];
            $reqQuery->whereHas('user.departments', fn ($q) => $q->where('departments.id', $deptId));
        }

        if (!empty($filters['user_id'])) {
            $reqQuery->where('user_id', (int) $filters['user_id']);
        }

        $leaves = $reqQuery->orderBy('start_date')->get()->map(fn (LeaveRequest $r) => [
            'id' => $r->id,
            'request_number' => $r->request_number,
            'user_id' => $r->user_id,
            'employee_name' => $r->user?->name,
            'departments' => $r->user?->departments?->pluck('name')->values()->all() ?? [],
            'leave_type_name' => $r->leaveType?->name,
            'color' => $r->leaveType?->color ?? '#38bdf8',
            'start_date' => $r->start_date?->format('Y-m-d'),
            'end_date' => $r->end_date?->format('Y-m-d'),
            'working_days_count' => (string) $r->working_days_count,
            'is_half_day' => (bool) $r->is_half_day,
            'status' => $r->status instanceof LeaveRequestStatus ? $r->status->value : (string) $r->status,
            'status_label' => $r->status instanceof LeaveRequestStatus ? $r->status->labelAr() : (string) $r->status,
        ])->values()->all();

        $holidays = LeaveHoliday::query()
            ->whereBetween('holiday_date', [$startDate, $endDate])
            ->orderBy('holiday_date')
            ->get(['id', 'name', 'holiday_date', 'is_recurring'])
            ->map(fn (LeaveHoliday $h) => [
                'id' => $h->id,
                'name' => $h->name,
                'holiday_date' => $h->holiday_date?->format('Y-m-d'),
                'is_recurring' => (bool) $h->is_recurring,
            ])
            ->values()
            ->all();

        return [
            'leaves' => $leaves,
            'holidays' => $holidays,
        ];
    }

    /**
     * Check overlapping active/pending requests (allowing complementary morning/afternoon half-days).
     */
    protected function findOverlappingRequests(
        int $userId,
        string $startDate,
        string $endDate,
        bool $isHalfDay,
        ?string $halfDayPeriod,
        bool $lock = false
    ): Collection {
        $query = LeaveRequest::query()
            ->where('user_id', $userId)
            ->whereIn('status', [LeaveRequestStatus::PENDING->value, LeaveRequestStatus::APPROVED->value])
            ->whereDate('start_date', '<=', $endDate)
            ->whereDate('end_date', '>=', $startDate);

        if ($lock) {
            $query->lockForUpdate();
        }

        $candidates = $query->get();
        if (!$isHalfDay || !$halfDayPeriod) {
            return $candidates;
        }

        return $candidates->filter(function (LeaveRequest $existing) use ($startDate, $halfDayPeriod) {
            if (!$existing->is_half_day) {
                return true;
            }
            if ($existing->start_date?->format('Y-m-d') !== $startDate) {
                return true;
            }
            $existingPeriod = $existing->half_day_period instanceof HalfDayPeriod
                ? $existing->half_day_period->value
                : (string) $existing->half_day_period;

            return $existingPeriod === $halfDayPeriod;
        })->values();
    }

    /**
     * Validate balance sufficiency without mutating rows (used by preview & pre-submit).
     *
     * @return array<string, mixed>
     */
    protected function checkBalanceAvailability(
        User $employee,
        LeaveType $leaveType,
        int $year,
        string $neededDays
    ): array {
        $source = $leaveType->deduction_source instanceof LeaveDeductionSource
            ? $leaveType->deduction_source
            : LeaveDeductionSource::tryFrom((string) $leaveType->deduction_source);

        if ($source === LeaveDeductionSource::UNPAID) {
            return [
                'deduction_source' => LeaveDeductionSource::UNPAID->value,
                'sufficient' => true,
                'needed_days' => $neededDays,
                'available_before' => null,
                'available_after' => null,
                'error' => null,
            ];
        }

        $balances = LeaveBalance::query()
            ->where('user_id', $employee->id)
            ->where('year', $year)
            ->get()
            ->keyBy('leave_type_id');

        if ($balances->isEmpty()) {
            $balances = $this->balanceService->ensureUserYearBalances($employee, $year, true, null)->keyBy('leave_type_id');
        }

        $typeBal = $balances->get($leaveType->id);
        if (!$typeBal) {
            return [
                'deduction_source' => $source?->value,
                'sufficient' => false,
                'needed_days' => $neededDays,
                'available_before' => '0.00',
                'available_after' => '0.00',
                'error' => "لا يوجد رصيد مهيأ لك في نوع ({$leaveType->name}) لعام {$year}. يرجى مراجعة الإدارة.",
            ];
        }

        $typeAvailable = $typeBal->available_days;

        if ($source === LeaveDeductionSource::FROM_ANNUAL) {
            $annualType = $this->balanceService->getAnnualLeaveType();
            $annualBal = $annualType ? $balances->get($annualType->id) : null;
            if (!$annualBal) {
                return [
                    'deduction_source' => LeaveDeductionSource::FROM_ANNUAL->value,
                    'sufficient' => false,
                    'needed_days' => $neededDays,
                    'available_before' => '0.00',
                    'available_after' => '0.00',
                    'error' => "لا يوجد رصيد إجازة سنوية مهيأ لعام {$year} للخصم منه.",
                ];
            }

            $annualAvailable = $annualBal->available_days;
            $effectiveAvailable = bccomp($typeAvailable, $annualAvailable, 2) === -1 ? $typeAvailable : $annualAvailable;

            if (bccomp($typeAvailable, $neededDays, 2) === -1) {
                return [
                    'deduction_source' => LeaveDeductionSource::FROM_ANNUAL->value,
                    'sufficient' => false,
                    'needed_days' => $neededDays,
                    'available_before' => $effectiveAvailable,
                    'available_after' => $effectiveAvailable,
                    'error' => "رصيد سقف ({$leaveType->name}) غير كافٍ: المتاح {$typeAvailable} يوم والمطلوب {$neededDays} يوم.",
                ];
            }

            if (bccomp($annualAvailable, $neededDays, 2) === -1) {
                return [
                    'deduction_source' => LeaveDeductionSource::FROM_ANNUAL->value,
                    'sufficient' => false,
                    'needed_days' => $neededDays,
                    'available_before' => $effectiveAvailable,
                    'available_after' => $effectiveAvailable,
                    'error' => "الرصيد السنوي الكلي غير كافٍ لخصم ({$leaveType->name}): المتاح في السنوية {$annualAvailable} يوم والمطلوب {$neededDays} يوم.",
                ];
            }

            return [
                'deduction_source' => LeaveDeductionSource::FROM_ANNUAL->value,
                'sufficient' => true,
                'needed_days' => $neededDays,
                'available_before' => $effectiveAvailable,
                'available_after' => bcsub($effectiveAvailable, $neededDays, 2),
                'error' => null,
            ];
        }

        if (bccomp($typeAvailable, $neededDays, 2) === -1) {
            return [
                'deduction_source' => LeaveDeductionSource::INDEPENDENT->value,
                'sufficient' => false,
                'needed_days' => $neededDays,
                'available_before' => $typeAvailable,
                'available_after' => $typeAvailable,
                'error' => "رصيدك المتاح في ({$leaveType->name}) هو {$typeAvailable} يوم فقط، بينما المدة المطلوبة {$neededDays} يوم.",
            ];
        }

        return [
            'deduction_source' => LeaveDeductionSource::INDEPENDENT->value,
            'sufficient' => true,
            'needed_days' => $neededDays,
            'available_before' => $typeAvailable,
            'available_after' => bcsub($typeAvailable, $neededDays, 2),
            'error' => null,
        ];
    }

    /**
     * Atomically lock and update single or dual (Casual + Annual) LeaveBalance rows.
     * Must be executed inside an active DB transaction.
     */
    protected function mutateBalancesForRequest(
        LeaveRequest $leaveRequest,
        LeaveType $leaveType,
        string $mode,
        ?int $actorId = null
    ): void {
        $year = (int) Carbon::parse($leaveRequest->start_date)->year;
        $days = number_format((float) $leaveRequest->working_days_count, 2, '.', '');
        $source = $leaveType->deduction_source instanceof LeaveDeductionSource
            ? $leaveType->deduction_source
            : LeaveDeductionSource::tryFrom((string) $leaveType->deduction_source);

        $typeBal = LeaveBalance::query()
            ->where('user_id', $leaveRequest->user_id)
            ->where('leave_type_id', $leaveType->id)
            ->where('year', $year)
            ->first();

        if (!$typeBal && $source === LeaveDeductionSource::UNPAID) {
            $typeBal = LeaveBalance::create([
                'user_id' => $leaveRequest->user_id,
                'leave_type_id' => $leaveType->id,
                'year' => $year,
                'allocated_days' => '0.00',
                'carried_over_days' => '0.00',
                'adjusted_days' => '0.00',
                'pending_days' => '0.00',
                'used_days' => '0.00',
            ]);
        }

        if (!$typeBal) {
            throw ValidationException::withMessages([
                'leave_type_id' => ["لا يوجد سجل رصيد لهذا الموظف في نوع ({$leaveType->name}) لعام {$year}."],
            ]);
        }

        $targetIds = [$typeBal->id];
        $annualBalId = null;

        if ($source === LeaveDeductionSource::FROM_ANNUAL) {
            $annualType = $this->balanceService->getAnnualLeaveType();
            $annualBal = $annualType
                ? LeaveBalance::query()
                    ->where('user_id', $leaveRequest->user_id)
                    ->where('leave_type_id', $annualType->id)
                    ->where('year', $year)
                    ->first()
                : null;

            if (!$annualBal) {
                throw ValidationException::withMessages([
                    'leave_type_id' => ["لا يوجد رصيد إجازة سنوية للموظف لعام {$year}."],
                ]);
            }

            $annualBalId = $annualBal->id;
            if (!in_array($annualBalId, $targetIds, true)) {
                $targetIds[] = $annualBalId;
            }
        }

        sort($targetIds);
        $lockedMap = LeaveBalance::query()
            ->whereIn('id', $targetIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($mode === 'reserve' && $source !== LeaveDeductionSource::UNPAID) {
            $lockedType = $lockedMap->get($typeBal->id);
            if (bccomp($lockedType->available_days, $days, 2) === -1) {
                throw ValidationException::withMessages([
                    'leave_type_id' => ["رصيد ({$leaveType->name}) غير كافٍ: المتاح {$lockedType->available_days} يوم."],
                ]);
            }
            if ($annualBalId !== null) {
                $lockedAnnual = $lockedMap->get($annualBalId);
                if (bccomp($lockedAnnual->available_days, $days, 2) === -1) {
                    throw ValidationException::withMessages([
                        'leave_type_id' => ["الرصيد السنوي الكلي غير كافٍ: المتاح {$lockedAnnual->available_days} يوم."],
                    ]);
                }
            }
        }

        foreach ($targetIds as $balId) {
            /** @var LeaveBalance $bal */
            $bal = $lockedMap->get($balId);
            $pending = number_format((float) $bal->pending_days, 2, '.', '');
            $used = number_format((float) $bal->used_days, 2, '.', '');

            [$action, $delta] = match ($mode) {
                'reserve' => [LeaveLedgerAction::RESERVE, '-' . $days],
                'consume' => [LeaveLedgerAction::CONSUME, '0.00'],
                'release' => [LeaveLedgerAction::RELEASE, $days],
                'refund' => [LeaveLedgerAction::REFUND, $days],
            };

            if ($mode === 'reserve') {
                $bal->pending_days = bcadd($pending, $days, 2);
            } elseif ($mode === 'consume') {
                $newPending = bcsub($pending, $days, 2);
                $bal->pending_days = bccomp($newPending, '0.00', 2) === -1 ? '0.00' : $newPending;
                $bal->used_days = bcadd($used, $days, 2);
            } elseif ($mode === 'release') {
                $newPending = bcsub($pending, $days, 2);
                $bal->pending_days = bccomp($newPending, '0.00', 2) === -1 ? '0.00' : $newPending;
            } elseif ($mode === 'refund') {
                $newUsed = bcsub($used, $days, 2);
                $bal->used_days = bccomp($newUsed, '0.00', 2) === -1 ? '0.00' : $newUsed;
            }

            $bal->save();

            $noteSuffix = ($annualBalId !== null && $bal->id === $annualBalId) ? ' (خصم مرتبط من الرصيد السنوي)' : '';
            $this->balanceService->recordLedger(
                $bal,
                $action,
                $delta,
                "{$action->labelAr()} — طلب {$leaveRequest->request_number}{$noteSuffix}",
                $leaveRequest->id,
                $actorId
            );
        }
    }

    protected function generateRequestNumber(int $year): string
    {
        $prefix = "LVR-{$year}-";

        $latest = LeaveRequest::withTrashed()
            ->where('request_number', 'like', "{$prefix}%")
            ->orderByDesc('id')
            ->lockForUpdate()
            ->value('request_number');

        $nextSeq = 1;
        if ($latest && preg_match('/(\d+)$/', (string) $latest, $matches)) {
            $nextSeq = ((int) $matches[1]) + 1;
        }

        return $prefix . str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
    }
}
