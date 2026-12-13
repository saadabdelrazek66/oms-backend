<?php

namespace App\Modules\Attendance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Requests\CheckInRequest;
use App\Modules\Attendance\Requests\HeartbeatRequest;
use App\Modules\Attendance\Requests\RespondPresenceCheckRequest;
use App\Modules\Attendance\Requests\SubmitCheckoutRegularizationRequest;
use App\Modules\Attendance\Services\AttendanceClockService;
use App\Modules\Attendance\Services\AttendanceDeviceService;
use App\Modules\Attendance\Services\AttendancePresenceService;
use App\Traits\ApiResponseTrait;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AttendanceEmployeeController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected AttendanceClockService $clockService,
        protected AttendancePresenceService $presenceService,
        protected AttendanceDeviceService $deviceService
    ) {}

    public function myStatus(Request $request): JsonResponse
    {
        $user = $request->user();
        $context = $this->clockService->getDayContext($user);

        $context['detected_ip'] = $request->ip();
        $context['devices_summary'] = [
            'total' => $user->attendanceDevices()->count(),
            'approved' => $user->attendanceDevices()->where('status', 'approved')->count(),
            'pending' => $user->attendanceDevices()->where('status', 'pending')->count(),
        ];

        return $this->successResponse($context, 'تم جلب حالة الحضور اليومية بنجاح.');
    }

    public function checkIn(CheckInRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $payload = array_merge($validated, [
            'ip' => $request->ip(),
            'user_agent' => (string) $request->userAgent(),
        ]);

        $result = $this->clockService->checkIn($request->user(), $payload);

        return $this->successResponse($result, 'تم تسجيل الحضور بنجاح.', 201);
    }

    public function checkOut(Request $request): JsonResponse
    {
        $record = $this->clockService->checkOut($request->user(), [
            'ip' => $request->ip(),
        ]);

        return $this->successResponse(['record' => $record], 'تم تسجيل الانصراف بنجاح.');
    }

    public function submitRegularization(SubmitCheckoutRegularizationRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();
        $record = AttendanceRecord::with(['breaks', 'presenceChecks'])->findOrFail($id);

        $result = $this->clockService->submitRegularization(
            $request->user(),
            $record,
            Carbon::parse((string) $validated['requested_check_out_at']),
            (string) $validated['regularization_reason']
        );

        $message = $result['auto_approved']
            ? 'تم اعتماد تسوية الانصراف تلقائياً ضمن رصيد السماح الشهري.'
            : 'تم إرسال طلب تسوية الانصراف للإدارة بانتظار المراجعة.';

        return $this->successResponse($result, $message);
    }

    public function startBreak(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:255'],
        ], [
            'notes.max' => 'ملاحظة الاستراحة يجب ألا تتجاوز 255 حرفاً.',
        ]);

        $break = $this->clockService->startBreak(
            $request->user(),
            $validated['notes'] ?? null
        );

        return $this->successResponse(['break' => $break], 'تم بدء الاستراحة بنجاح.', 201);
    }

    public function endBreak(Request $request): JsonResponse
    {
        $break = $this->clockService->endBreak($request->user());

        return $this->successResponse(['break' => $break], 'تم إنهاء الاستراحة واستئناف العمل.');
    }

    public function heartbeat(HeartbeatRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->presenceService->recordHeartbeat($request->user(), array_merge($validated, [
            'ip' => $request->ip(),
        ]));

        return $this->successResponse($result, 'تم تحديث إشارة النشاط.');
    }

    public function respondPresenceCheck(RespondPresenceCheckRequest $request, int $id): JsonResponse
    {
        $validated = $request->validated();

        $check = AttendancePresenceCheck::findOrFail($id);

        $updated = $this->presenceService->respondToPresenceCheck($request->user(), $check, [
            'challenge_code' => $validated['challenge_code'],
            'webauthn_verified' => $validated['webauthn_verified'] ?? false,
            'ip' => $request->ip(),
        ]);

        return $this->successResponse(['presence_check' => $updated], 'تم تأكيد التواجد بنجاح.');
    }

    public function myRecords(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'status' => ['nullable', Rule::enum(AttendanceStatus::class)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ], [
            'month.date_format' => 'صيغة الشهر يجب أن تكون YYYY-MM.',
            'start_date.date_format' => 'صيغة تاريخ البداية غير صالحة.',
            'end_date.date_format' => 'صيغة تاريخ النهاية غير صالحة.',
            'end_date.after_or_equal' => 'تاريخ النهاية يجب أن يكون مساوياً أو لاحقاً لتاريخ البداية.',
        ]);

        $query = AttendanceRecord::query()
            ->where('user_id', $request->user()->id)
            ->with(['device:id,device_label,platform,status', 'breaks', 'fraudFlags', 'presenceChecks']);

        if (!empty($validated['month'])) {
            $monthStart = Carbon::createFromFormat('Y-m', $validated['month'])->startOfMonth();
            $query->whereBetween('work_date', [
                $monthStart->toDateString(),
                $monthStart->copy()->endOfMonth()->toDateString(),
            ]);
        } else {
            if (!empty($validated['start_date'])) {
                $query->whereDate('work_date', '>=', $validated['start_date']);
            }
            if (!empty($validated['end_date'])) {
                $query->whereDate('work_date', '<=', $validated['end_date']);
            }
        }

        if (!empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $summaryRows = (clone $query)->get(['id', 'status', 'worked_minutes', 'late_minutes', 'verification_score']);
        $paginator = $query->orderByDesc('work_date')
            ->paginate((int) ($validated['per_page'] ?? 31));

        return $this->successResponse([
            'data' => $paginator->items(),
            'summary' => [
                'total_days' => $summaryRows->count(),
                'present_days' => $summaryRows->filter(function ($row) {
                    $statusVal = $row->status instanceof \BackedEnum ? $row->status->value : (string) $row->status;
                    return in_array($statusVal, ['present', 'late', 'half_day_leave'], true);
                })->count(),
                'late_days' => $summaryRows->where('late_minutes', '>', 0)->count(),
                'total_worked_minutes' => (int) $summaryRows->sum('worked_minutes'),
                'total_late_minutes' => (int) $summaryRows->sum('late_minutes'),
                'avg_verification_score' => $summaryRows->count() > 0
                    ? (int) round($summaryRows->avg('verification_score'))
                    : 100,
            ],
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ], 'تم جلب سجل حضورك بنجاح.');
    }

    public function myDevices(Request $request): JsonResponse
    {
        $devices = AttendanceDevice::query()
            ->where('user_id', $request->user()->id)
            ->with('approvedBy:id,name')
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get();

        return $this->successResponse(['devices' => $devices], 'تم جلب أجهزتك المسجلة بنجاح.');
    }

    public function registerWebAuthn(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'webauthn_credential_id' => ['required', 'string', 'min:6', 'max:255'],
            'webauthn_public_key' => ['nullable', 'string', 'max:2000'],
        ], [
            'webauthn_credential_id.required' => 'معرّف مفتاح الأمان (WebAuthn) مطلوب.',
            'webauthn_credential_id.min' => 'معرّف مفتاح الأمان غير صالح.',
        ]);

        $device = AttendanceDevice::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        if ($device->status === DeviceStatus::REVOKED) {
            throw ValidationException::withMessages([
                'device' => ['لا يمكن ربط مفتاح أمان بجهاز محظور.'],
            ]);
        }

        $updated = $this->deviceService->bindWebAuthnCredential(
            $device,
            $validated['webauthn_credential_id'],
            $validated['webauthn_public_key'] ?? null
        );

        return $this->successResponse(['device' => $updated], 'تم ربط مفتاح الأمان / البصمة (WebAuthn) بالجهاز بنجاح.');
    }
}
