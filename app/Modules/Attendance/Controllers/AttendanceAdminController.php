<?php

namespace App\Modules\Attendance\Controllers;

use App\Enums\WorkType;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Enums\RegularizationStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendanceFraudFlag;
use App\Modules\Attendance\Models\AttendanceLocation;
use App\Modules\Attendance\Models\AttendanceMonthLock;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Requests\AttendanceLocationRequest;
use App\Modules\Attendance\Requests\ResolveAttendanceRecordRequest;
use App\Modules\Attendance\Requests\UpdateAttendancePolicyRequest;
use App\Modules\Attendance\Services\AttendanceAntiFraudService;
use App\Modules\Attendance\Services\AttendanceCheckoutEvidenceService;
use App\Modules\Attendance\Services\AttendanceClockService;
use App\Modules\Attendance\Services\AttendanceDeviceService;
use App\Modules\Attendance\Services\AttendanceExcelExportService;
use App\Modules\Attendance\Services\AttendancePolicyService;
use App\Modules\Attendance\Services\AttendancePresenceService;
use App\Modules\Attendance\Services\AttendanceReportingService;
use App\Modules\Attendance\Services\AttendanceTimelineService;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Services\LeaveCalculatorService;
use App\Modules\Notifications\Notifications\SystemNotification;
use App\Traits\ApiResponseTrait;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceAdminController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected AttendanceDeviceService $deviceService,
        protected AttendanceAntiFraudService $antiFraudService,
        protected AttendancePolicyService $policyService,
        protected AttendancePresenceService $presenceService,
        protected AttendanceReportingService $reportingService,
        protected AttendanceClockService $clockService,
        protected AttendanceCheckoutEvidenceService $evidenceService,
        protected LeaveCalculatorService $leaveCalculatorService
    ) {}

    public function teamLive(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date'],
            'work_type' => ['nullable', 'string', 'max:24'],
            'department_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $dateObj = !empty($validated['date'])
            ? Carbon::parse($validated['date'])->startOfDay()
            : now()->startOfDay();
        $workDate = $dateObj->toDateString();

        $holidays = $this->leaveCalculatorService->resolveHolidaysInRange($dateObj, $dateObj);
        $holidayName = $holidays[$workDate] ?? null;

        $usersQuery = User::query()
            ->unarchived()
            ->with('departments:id,name,weekend_days')
            ->select(['id', 'name', 'job_title', 'role', 'work_type', 'work_start_time', 'work_end_time', 'daily_work_hours', 'working_days']);

        if (!empty($validated['work_type'])) {
            $usersQuery->where('work_type', $validated['work_type']);
        }

        if (!empty($validated['department_id'])) {
            $deptId = (int) $validated['department_id'];
            $usersQuery->whereHas('departments', fn ($q) => $q->where('departments.id', $deptId));
        }

        if (!empty($validated['search'])) {
            $search = trim($validated['search']);
            $usersQuery->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('job_title', 'like', "%{$search}%");
            });
        }

        $users = $usersQuery->orderBy('name')->get();
        $userIds = $users->pluck('id')->all();

        $recordsByUser = AttendanceRecord::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', $workDate)
            ->select([
                'id',
                'user_id',
                'device_id',
                'work_date',
                'check_in_at',
                'check_out_at',
                'check_in_ip',
                'late_minutes',
                'active_minutes',
                'break_minutes',
                'idle_minutes',
                'worked_minutes',
                'verification_score',
                'status',
            ])
            ->with([
                'device:id,device_label,platform,status',
                'breaks' => fn ($q) => $q->whereNull('ended_at')
                    ->orderBy('started_at')
                    ->select(['id', 'attendance_record_id', 'started_at', 'ended_at', 'notes']),
            ])
            ->withCount([
                'fraudFlags as unresolved_flags_count' => fn ($q) => $q->where('is_resolved', false)
                    ->where('flag_type', '!=', FraudFlagType::IDLE_TIMEOUT->value),
            ])
            ->get()
            ->keyBy('user_id');

        $leavesByUser = LeaveRequest::query()
            ->whereIn('user_id', $userIds)
            ->where('status', LeaveRequestStatus::APPROVED->value)
            ->whereDate('start_date', '<=', $workDate)
            ->whereDate('end_date', '>=', $workDate)
            ->with('leaveType:id,name')
            ->get()
            ->keyBy('user_id');

        $summary = [
            'total_employees' => $users->count(),
            'checked_in' => 0,
            'remote_online' => 0,
            'onsite_online' => 0,
            'on_break' => 0,
            'late' => 0,
            'on_leave' => 0,
            'absent' => 0,
            'flagged' => 0,
        ];

        $roster = $users->map(function (User $emp) use ($recordsByUser, $leavesByUser, $dateObj, $holidayName, &$summary) {
            /** @var ?AttendanceRecord $record */
            $record = $recordsByUser->get($emp->id);
            /** @var ?LeaveRequest $leave */
            $leave = $leavesByUser->get($emp->id);
            $isWorkingDay = $emp->isWorkingDay($dateObj);

            $workTypeVal = $emp->work_type instanceof WorkType
                ? $emp->work_type->value
                : (string) ($emp->work_type ?: WorkType::ONSITE->value);
            $workTypeLabel = $emp->work_type instanceof WorkType
                ? $emp->work_type->label()
                : $workTypeVal;

            $activeBreak = $record?->breaks?->first();
            $unresolvedFlagsCount = (int) ($record?->unresolved_flags_count ?? 0);

            if ($unresolvedFlagsCount > 0) {
                $summary['flagged']++;
            }

            if ($record && $record->check_in_at) {
                $summary['checked_in']++;
                if ((int) $record->late_minutes > 0) {
                    $summary['late']++;
                }

                if ($record->check_out_at) {
                    $liveState = 'checked_out';
                } elseif ($activeBreak) {
                    $liveState = 'on_break';
                    $summary['on_break']++;
                } else {
                    $liveState = 'online';
                    if ($workTypeVal === WorkType::REMOTE->value) {
                        $summary['remote_online']++;
                    } else {
                        $summary['onsite_online']++;
                    }
                }
            } elseif ($leave && !$leave->is_half_day) {
                $liveState = 'on_leave';
                $summary['on_leave']++;
            } elseif ($holidayName !== null) {
                $liveState = 'holiday';
            } elseif (!$isWorkingDay) {
                $liveState = 'weekend';
            } else {
                $liveState = 'absent';
                $summary['absent']++;
            }

            return [
                'user' => [
                    'id' => $emp->id,
                    'name' => $emp->name,
                    'job_title' => $emp->job_title,
                    'work_type' => $workTypeVal,
                    'work_type_label' => $workTypeLabel,
                    'departments' => $emp->departments->map(fn ($d) => [
                        'id' => $d->id,
                        'name' => $d->name,
                    ])->values(),
                ],
                'live_state' => $liveState,
                'is_working_day' => $isWorkingDay,
                'holiday_name' => $holidayName,
                'approved_leave' => $leave ? [
                    'id' => $leave->id,
                    'leave_type_name' => $leave->leaveType?->name,
                    'is_half_day' => (bool) $leave->is_half_day,
                ] : null,
                'active_break' => $activeBreak,
                'unresolved_flags_count' => $unresolvedFlagsCount,
                'record' => $record ? [
                    'id' => $record->id,
                    'user_id' => $record->user_id,
                    'device_id' => $record->device_id,
                    'work_date' => $record->work_date,
                    'check_in_at' => $record->check_in_at,
                    'check_out_at' => $record->check_out_at,
                    'check_in_ip' => $record->check_in_ip,
                    'late_minutes' => $record->late_minutes,
                    'early_leave_minutes' => $record->early_leave_minutes,
                    'overtime_minutes' => $record->overtime_minutes,
                    'overtime_approved' => (bool) $record->overtime_approved,
                    'active_minutes' => $record->active_minutes,
                    'break_minutes' => $record->break_minutes,
                    'idle_minutes' => 0,
                    'worked_minutes' => $record->worked_minutes,
                    'verification_score' => $record->verification_score,
                    'status' => $record->status instanceof \BackedEnum ? $record->status->value : $record->status,
                    'device' => $record->device ? [
                        'id' => $record->device->id,
                        'device_label' => $record->device->device_label,
                        'platform' => $record->device->platform,
                        'status' => $record->device->status instanceof \BackedEnum
                            ? $record->device->status->value
                            : $record->device->status,
                    ] : null,
                ] : null,
            ];
        })->values();

        return $this->successResponse([
            'work_date' => $workDate,
            'holiday_name' => $holidayName,
            'summary' => $summary,
            'roster' => $roster,
        ], 'تم جلب لوحة الحضور المباشرة للفريق.');
    }

    public function teamRecords(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'work_type' => ['nullable', 'string', 'max:24'],
            'status' => ['nullable', 'string', 'max:32'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date'],
            'has_unresolved_flags' => ['nullable', 'in:0,1,true,false'],
            'only_incomplete' => ['nullable', 'in:0,1,true,false'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AttendanceRecord::query()
            ->with([
                'user:id,name,job_title,work_type',
                'device:id,device_label,platform,status',
                'checkOutDevice:id,device_label,platform,status',
                'checkInLocation:id,name',
                'checkOutLocation:id,name',
                'fraudFlags',
                'resolvedBy:id,name',
            ]);

        if (!empty($validated['user_id'])) {
            $query->where('user_id', (int) $validated['user_id']);
        }

        if (!empty($validated['department_id'])) {
            $deptId = (int) $validated['department_id'];
            $query->whereHas('user.departments', fn ($q) => $q->where('departments.id', $deptId));
        }

        if (!empty($validated['work_type'])) {
            $query->where('work_type_snapshot', $validated['work_type']);
        }

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (!empty($validated['start_date'])) {
            $query->whereDate('work_date', '>=', $validated['start_date']);
        }

        if (!empty($validated['end_date'])) {
            $query->whereDate('work_date', '<=', $validated['end_date']);
        }

        if ($request->boolean('has_unresolved_flags')) {
            $query->whereHas('fraudFlags', fn ($q) => $q->where('is_resolved', false));
        }

        if ($request->boolean('only_incomplete')) {
            $today = now()->toDateString();
            $query->with(['breaks', 'presenceChecks'])
                ->where(function ($q) use ($today) {
                    $q->where('status', AttendanceStatus::INCOMPLETE->value)
                        ->orWhere(function ($sub) use ($today) {
                            $sub->whereNotNull('check_in_at')
                                ->whereNull('check_out_at')
                                ->whereDate('work_date', '<', $today)
                                ->whereNull('resolved_at');
                        })
                        ->orWhere('regularization_status', RegularizationStatus::PENDING->value);
                });
        }

        $paginator = $query->orderByDesc('work_date')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 25));

        $items = $paginator->items();
        if ($request->boolean('only_incomplete')) {
            $items = collect($items)->map(function (AttendanceRecord $rec) {
                $evidence = $this->evidenceService->buildEvidenceSummary($rec);
                unset($evidence['suggested_carbon']);
                $rec->setAttribute('checkout_evidence', $evidence);
                return $rec;
            })->values()->all();
        }

        return $this->successResponse([
            'data' => $items,
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ], 'تم جلب سجلات حضور الفريق بنجاح.');
    }

    public function reviewsSummary(): JsonResponse
    {
        $today = now()->toDateString();

        $pendingDevicesCount = AttendanceDevice::query()
            ->where('status', DeviceStatus::PENDING->value)
            ->count();

        $unresolvedFlagsCount = AttendanceFraudFlag::query()
            ->where('is_resolved', false)
            ->where('flag_type', '!=', FraudFlagType::IDLE_TIMEOUT->value)
            ->count();

        $incompleteRecordsCount = AttendanceRecord::query()
            ->where(function ($q) use ($today) {
                $q->where(function ($unres) use ($today) {
                    $unres->whereNull('resolved_at')
                        ->where(function ($inner) use ($today) {
                            $inner->where('status', AttendanceStatus::INCOMPLETE->value)
                                ->orWhere(function ($sub) use ($today) {
                                    $sub->whereNotNull('check_in_at')
                                        ->whereNull('check_out_at')
                                        ->whereDate('work_date', '<', $today);
                                });
                        });
                })->orWhere('regularization_status', RegularizationStatus::PENDING->value);
            })
            ->count();

        return $this->successResponse([
            'pending_devices_count' => $pendingDevicesCount,
            'unresolved_flags_count' => $unresolvedFlagsCount,
            'incomplete_records_count' => $incompleteRecordsCount,
            'total_pending_reviews' => $pendingDevicesCount + $unresolvedFlagsCount + $incompleteRecordsCount,
        ], 'تم جلب ملخص طلبات المراجعة.');
    }

    public function listDevices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:24'],
            'user_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $query = AttendanceDevice::query()
            ->with(['user:id,name,job_title,work_type', 'approvedBy:id,name']);

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (!empty($validated['user_id'])) {
            $query->where('user_id', (int) $validated['user_id']);
        }

        if (!empty($validated['search'])) {
            $search = trim($validated['search']);
            $query->whereHas('user', fn ($q) => $q->where('name', 'like', "%{$search}%"));
        }

        $devices = $query->orderByRaw("CASE status WHEN 'pending' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END")
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();

        return $this->successResponse(['devices' => $devices], 'تم جلب قائمة الأجهزة المسجلة.');
    }

    public function approveDevice(Request $request, int $id): JsonResponse
    {
        $device = AttendanceDevice::findOrFail($id);
        $approved = $this->deviceService->approveDevice($device, $request->user());

        return $this->successResponse(['device' => $approved], 'تم اعتماد الجهاز بنجاح.');
    }

    public function revokeDevice(Request $request, int $id): JsonResponse
    {
        $device = AttendanceDevice::findOrFail($id);
        $revoked = $this->deviceService->revokeDevice($device, $request->user());

        return $this->successResponse(['device' => $revoked], 'تم إيقاف وحظر الجهاز بنجاح.');
    }

    public function listFraudFlags(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'is_resolved' => ['nullable', 'in:0,1,true,false'],
            'flag_type' => ['nullable', 'string', 'max:50'],
            'severity' => ['nullable', 'string', 'max:20'],
            'user_id' => ['nullable', 'integer'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AttendanceFraudFlag::query()
            ->with([
                'user:id,name,job_title,work_type',
                'attendanceRecord:id,work_date,work_type_snapshot,check_in_at,check_out_at,verification_score,status',
                'resolvedBy:id,name',
            ]);

        if ($request->filled('is_resolved')) {
            $query->where('is_resolved', $request->boolean('is_resolved'));
        }

        if (!empty($validated['flag_type'])) {
            $query->where('flag_type', $validated['flag_type']);
        } else {
            $query->where('flag_type', '!=', FraudFlagType::IDLE_TIMEOUT->value);
        }

        if (!empty($validated['severity'])) {
            $query->where('severity', $validated['severity']);
        }

        if (!empty($validated['user_id'])) {
            $query->where('user_id', (int) $validated['user_id']);
        }

        $paginator = $query->orderBy('is_resolved')
            ->orderByDesc('created_at')
            ->paginate((int) ($validated['per_page'] ?? 25));

        return $this->successResponse([
            'data' => $paginator->items(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ], 'تم جلب سجل تنبيهات التلاعب.');
    }

    public function resolveFraudFlag(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'resolution_note' => ['nullable', 'string', 'max:500'],
        ], [
            'resolution_note.max' => 'ملاحظة المراجعة يجب ألا تتجاوز 500 حرف.',
        ]);

        $flag = AttendanceFraudFlag::with('attendanceRecord')->findOrFail($id);
        if ($flag->attendanceRecord) {
            AttendanceMonthLock::assertUnlockedForDate($flag->attendanceRecord->work_date ?: now(), $flag->user_id);
        }
        $resolved = $this->antiFraudService->resolveFlag(
            $flag,
            $request->user(),
            isset($validated['resolution_note']) ? trim((string) $validated['resolution_note']) : null
        );

        return $this->successResponse(['flag' => $resolved], 'تمت معالجة التنبيه وتحديث درجة الموثوقية.');
    }

    public function resolveRecord(ResolveAttendanceRecordRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();

        $record = AttendanceRecord::with(['breaks', 'user'])->findOrFail($id);
        AttendanceMonthLock::assertUnlockedForDate($record->work_date ?: now(), $record->user_id);
        $resType = (string) $validated['resolution_type'];

        $targetStatus = $record->status;
        if (!empty($validated['status'])) {
            $newStatus = AttendanceStatus::tryFrom($validated['status']);
            if (!$newStatus) {
                throw ValidationException::withMessages([
                    'status' => ['حالة الحضور المحددة غير صالحة.'],
                ]);
            }
            $targetStatus = $newStatus;
        } elseif ($resType === 'excused_half_day') {
            $targetStatus = AttendanceStatus::HALF_DAY_LEAVE;
        } elseif ($record->status === AttendanceStatus::INCOMPLETE) {
            $targetStatus = (int) $record->late_minutes > 0
                ? AttendanceStatus::LATE
                : AttendanceStatus::PRESENT;
        }

        if (!empty($validated['check_out_at'])) {
            $checkOutAt = Carbon::parse($validated['check_out_at']);
            if ($record->check_in_at && $checkOutAt->lt($record->check_in_at)) {
                throw ValidationException::withMessages([
                    'check_out_at' => ['وقت الانصراف يجب أن يكون بعد وقت الحضور.'],
                ]);
            }

            $record = $this->clockService->finalizeCheckout($record, $checkOutAt, null, false);
        } elseif ($resType === 'excused_half_day' && $record->check_in_at && (int) $record->worked_minutes === 0 && $record->user) {
            $record->worked_minutes = (int) round(($record->user->getDailyCapacity() / 2.0) * 60);
        } elseif ($resType === 'forgot_checkout_penalty' && !$record->check_out_at && empty($validated['status'])) {
            $evidence = $this->evidenceService->buildEvidenceSummary($record);
            if (!empty($evidence['suggested_carbon']) && $record->check_in_at && $evidence['suggested_carbon']->gt($record->check_in_at)) {
                $record = $this->clockService->finalizeCheckout($record, $evidence['suggested_carbon'], null, false);
            }
        }

        $record->status = $targetStatus;

        if ($record->regularization_status === RegularizationStatus::PENDING) {
            $record->regularization_status = ($targetStatus === AttendanceStatus::ABSENT)
                ? RegularizationStatus::REJECTED
                : RegularizationStatus::APPROVED;
        }

        if (array_key_exists('overtime_approved', $validated) && $validated['overtime_approved'] !== null) {
            $record->overtime_approved = (bool) $validated['overtime_approved'];
        }
        if (array_key_exists('penalty_exempted', $validated) && $validated['penalty_exempted'] !== null) {
            $record->penalty_exempted = (bool) $validated['penalty_exempted'];
        }
        if (array_key_exists('penalty_exemption_reason', $validated)) {
            $record->penalty_exemption_reason = $validated['penalty_exemption_reason'];
        }

        $record->resolution_type = $resType;
        $record->resolution_notes = $validated['resolution_notes'] ?? null;
        $record->resolved_by = $request->user()->id;
        $record->resolved_at = now();
        $record->save();

        try {
            if ($record->user) {
                $dateStr = $record->work_date ? $record->work_date->toDateString() : '';
                $statusLabel = $targetStatus instanceof AttendanceStatus ? $targetStatus->labelAr() : (string) $targetStatus;
                $record->user->notify(new SystemNotification([
                    'title' => 'تمت مراجعة وتسوية سجل الحضور',
                    'body' => "قامت الإدارة بتسوية سجل يوم {$dateStr} ({$statusLabel}).",
                    'url' => '/attendance?tab=my',
                    'icon' => 'clock',
                    'type' => 'attendance_record_resolved',
                    'attendance_record_id' => $record->id,
                ]));
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to notify employee of resolved attendance record: ' . $e->getMessage());
        }

        return $this->successResponse([
            'record' => $record->fresh(['user:id,name', 'device', 'fraudFlags', 'resolvedBy:id,name']),
        ], 'تمت تسوية سجل الحضور بنجاح.');
    }

    public function triggerPresenceCheck(Request $request, int $id): JsonResponse
    {
        $record = AttendanceRecord::findOrFail($id);

        if (!$record->check_in_at || $record->check_out_at) {
            throw ValidationException::withMessages([
                'record' => ['لا يمكن إرسال تحقق تواجد إلا لجلسة عمل مفتوحة حالياً.'],
            ]);
        }

        $alreadyPending = $record->presenceChecks()
            ->where('status', PresenceCheckStatus::PENDING->value)
            ->where('expires_at', '>=', now())
            ->exists();

        if ($alreadyPending) {
            throw ValidationException::withMessages([
                'presence_check' => ['يوجد تحقق تواجد نشط بالفعل بانتظار رد الموظف.'],
            ]);
        }

        $check = $this->presenceService->dispatchPresenceCheck($record, AttendancePolicy::current());

        return $this->successResponse(['presence_check' => $check->makeVisible('challenge_code')], 'تم إرسال تحقق التواجد المباشر للموظف.', 201);
    }

    public function showPolicy(Request $request): JsonResponse
    {
        $policy = $this->policyService->current()->load('updatedBy:id,name');
        $locations = AttendanceLocation::query()->orderByDesc('is_active')->orderBy('id')->get();

        return $this->successResponse([
            'policy' => $policy,
            'locations' => $locations,
            'detected_client_ip' => $request->ip(),
        ], 'تم جلب سياسة الحضور بنجاح.');
    }

    public function listLocations(): JsonResponse
    {
        $locations = AttendanceLocation::query()
            ->with('createdBy:id,name')
            ->orderByDesc('is_active')
            ->orderBy('id')
            ->get();

        return $this->successResponse(['locations' => $locations], 'تم جلب قائمة الفروع والمقرات بنجاح.');
    }

    public function storeLocation(AttendanceLocationRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['created_by'] = $request->user()->id;

        $location = AttendanceLocation::create($validated);

        return $this->successResponse([
            'location' => $location->fresh('createdBy:id,name'),
        ], 'تمت إضافة الفرع / المقر بنجاح.', 201);
    }

    public function updateLocation(AttendanceLocationRequest $request, int $id): JsonResponse
    {
        $location = AttendanceLocation::findOrFail($id);
        $location->fill($request->validated())->save();

        return $this->successResponse([
            'location' => $location->fresh('createdBy:id,name'),
        ], 'تم تحديث بيانات الفرع بنجاح.');
    }

    public function destroyLocation(int $id): JsonResponse
    {
        $location = AttendanceLocation::findOrFail($id);
        $location->delete();

        return $this->successResponse(null, 'تم حذف الفرع بنجاح.');
    }

    public function monthlyReport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'department_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
        ]);

        $month = $validated['month'] ?? now()->format('Y-m');
        $summary = $this->reportingService->getMonthlySummary(
            $month,
            isset($validated['department_id']) ? (int) $validated['department_id'] : null,
            isset($validated['user_id']) ? (int) $validated['user_id'] : null
        );

        return $this->successResponse($summary, 'تم إعداد تقرير الحضور والغياب الشهري بنجاح.');
    }

    public function exportMonthlyExcel(Request $request, AttendanceExcelExportService $excelService): StreamedResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'department_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
        ]);

        $month = $validated['month'] ?? now()->format('Y-m');

        return $excelService->streamMonthlyReport(
            $month,
            isset($validated['department_id']) ? (int) $validated['department_id'] : null,
            isset($validated['user_id']) ? (int) $validated['user_id'] : null
        );
    }

    public function recordTimeline(int $id, AttendanceTimelineService $timelineService): JsonResponse
    {
        $record = AttendanceRecord::findOrFail($id);

        return $this->successResponse(
            $timelineService->buildTimeline($record),
            'تم جلب التسلسل الزمني للوردية بنجاح.'
        );
    }

    public function updatePolicy(UpdateAttendancePolicyRequest $request): JsonResponse
    {
        $updated = $this->policyService->update($request->validated(), $request->user());

        return $this->successResponse([
            'policy' => $updated,
            'detected_client_ip' => $request->ip(),
        ], 'تم تحديث سياسة الحضور بنجاح.');
    }

    public function listMonthLocks(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
        ]);

        $locks = AttendanceMonthLock::query()
            ->with('lockedBy:id,name')
            ->orderByDesc('month')
            ->limit(24)
            ->get();

        $requestedMonth = $validated['month'] ?? now()->format('Y-m');
        $currentLock = $locks->firstWhere('month', $requestedMonth);

        return $this->successResponse([
            'locks' => $locks,
            'current_lock' => $currentLock,
        ], 'تم جلب حالة إقفال الشهور بنجاح.');
    }

    public function lockMonth(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], [
            'month.required' => 'يرجى تحديد الشهر المطلوب إقفاله.',
            'month.date_format' => 'صيغة الشهر يجب أن تكون YYYY-MM.',
        ]);

        $month = $validated['month'];
        $existing = AttendanceMonthLock::findActiveForMonth($month);
        if ($existing) {
            throw ValidationException::withMessages([
                'month' => ["شهر ({$month}) مقفل بالفعل بتاريخ {$existing->locked_at->format('Y-m-d')}."],
            ]);
        }

        $snapshot = $this->reportingService->getMonthlySummary($month);

        $lock = AttendanceMonthLock::updateOrCreate(
            ['month' => $month],
            [
                'locked_by' => $request->user()->id,
                'locked_at' => now(),
                'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) : null,
                'unlock_reason' => null,
                'summary_snapshot' => $snapshot,
            ]
        );

        return $this->successResponse([
            'month_lock' => $lock->fresh('lockedBy:id,name'),
        ], "تم إقفال شهر ({$month}) وحفظ لقطة الرواتب بنجاح.", 201);
    }

    public function unlockMonth(Request $request, string $month): JsonResponse
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw ValidationException::withMessages([
                'month' => ['صيغة الشهر يجب أن تكون YYYY-MM.'],
            ]);
        }

        $validated = $request->validate([
            'unlock_reason' => ['nullable', 'string', 'max:255'],
        ]);

        $lock = AttendanceMonthLock::findActiveForMonth($month);
        if (!$lock) {
            throw ValidationException::withMessages([
                'month' => ["شهر ({$month}) غير مقفل حالياً."],
            ]);
        }

        $lock->forceFill([
            'locked_at' => null,
            'unlock_reason' => isset($validated['unlock_reason']) ? trim((string) $validated['unlock_reason']) : null,
        ])->save();

        return $this->successResponse([
            'month_lock' => $lock->fresh(),
        ], "تم فك إقفال شهر ({$month}) بنجاح.");
    }
}
