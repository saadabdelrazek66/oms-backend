<?php

namespace App\Modules\Attendance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Requests\CheckInRequest;
use App\Modules\Attendance\Requests\CheckOutRequest;
use App\Modules\Attendance\Requests\HeartbeatRequest;
use App\Modules\Attendance\Requests\RespondPresenceCheckRequest;
use App\Modules\Attendance\Requests\SubmitCheckoutRegularizationRequest;
use App\Modules\Attendance\Services\AttendanceClockService;
use App\Modules\Attendance\Services\AttendanceDeviceService;
use App\Modules\Attendance\Services\AttendancePresenceService;
use App\Modules\Attendance\Services\WebAuthnVerificationService;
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

    public function checkOut(CheckOutRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $record = $this->clockService->checkOut($request->user(), array_merge($validated, [
            'ip' => $request->ip(),
            'device_fingerprint' => $this->extractDeviceFingerprint($request),
            'enforce_device' => true,
        ]));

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
            (string) $validated['regularization_reason'],
            null,
            [
                'device_fingerprint' => $this->extractDeviceFingerprint($request),
                'ip' => $request->ip(),
                'enforce_device' => true,
            ]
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
            $validated['notes'] ?? null,
            null,
            [
                'device_fingerprint' => $this->extractDeviceFingerprint($request),
                'ip' => $request->ip(),
                'enforce_device' => true,
            ]
        );

        return $this->successResponse(['break' => $break], 'تم بدء الاستراحة بنجاح.', 201);
    }

    public function endBreak(Request $request): JsonResponse
    {
        $break = $this->clockService->endBreak(
            $request->user(),
            null,
            [
                'device_fingerprint' => $this->extractDeviceFingerprint($request),
                'ip' => $request->ip(),
                'enforce_device' => true,
            ]
        );

        return $this->successResponse(['break' => $break], 'تم إنهاء الاستراحة واستئناف العمل.');
    }

    public function heartbeat(HeartbeatRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $result = $this->presenceService->recordHeartbeat($request->user(), array_merge($validated, [
            'ip' => $request->ip(),
            'device_fingerprint' => $this->extractDeviceFingerprint($request),
            'enforce_device' => true,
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
            'webauthn_credential_id' => $validated['webauthn_credential_id'] ?? null,
            'webauthn_challenge_id' => $validated['webauthn_challenge_id'] ?? null,
            'webauthn_client_data_json' => $validated['webauthn_client_data_json'] ?? null,
            'webauthn_authenticator_data' => $validated['webauthn_authenticator_data'] ?? null,
            'webauthn_signature' => $validated['webauthn_signature'] ?? null,
            'device_fingerprint' => $this->extractDeviceFingerprint($request),
            'enforce_device' => true,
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
            ->with(['device:id,device_label,platform,status', 'checkOutDevice:id,device_label,platform,status', 'checkInLocation:id,name', 'checkOutLocation:id,name', 'breaks', 'fraudFlags', 'presenceChecks']);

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

        $summaryRows = (clone $query)->get([
            'id',
            'status',
            'worked_minutes',
            'break_minutes',
            'late_minutes',
            'early_leave_minutes',
            'overtime_minutes',
            'overtime_approved',
            'verification_score',
        ]);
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
                'total_break_minutes' => (int) $summaryRows->sum('break_minutes'),
                'total_late_minutes' => (int) $summaryRows->sum('late_minutes'),
                'total_early_leave_minutes' => (int) $summaryRows->sum('early_leave_minutes'),
                'total_approved_overtime_minutes' => (int) $summaryRows->where('overtime_approved', true)->sum('overtime_minutes'),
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

    public function webauthnChallenge(Request $request, WebAuthnVerificationService $webAuthnService): JsonResponse
    {
        $validated = $request->validate([
            'purpose' => ['required', 'string', 'in:register,assertion'],
            'device_fingerprint' => ['nullable', 'string', 'min:8', 'max:128', 'regex:/^[a-zA-Z0-9._:-]+$/'],
        ], [
            'purpose.required' => 'نوع التحدي الأمني مطلوب.',
            'purpose.in' => 'نوع التحدي الأمني غير مدعوم.',
        ]);

        $fingerprint = $validated['device_fingerprint'] ?? $this->extractDeviceFingerprint($request);
        $challengePayload = $webAuthnService->issueChallenge(
            $request->user(),
            $validated['purpose'],
            $request->getHost(),
            $fingerprint
        );

        return $this->successResponse($challengePayload, 'تم إصدار التحدي الأمني بنجاح.');
    }

    public function registerWebAuthn(Request $request, int $id, WebAuthnVerificationService $webAuthnService): JsonResponse
    {
        $validated = $request->validate([
            'challenge_id' => ['required', 'string', 'min:10', 'max:120'],
            'webauthn_credential_id' => ['required', 'string', 'min:6', 'max:255'],
            'webauthn_public_key' => ['required', 'string', 'min:32', 'max:4096'],
            'webauthn_public_key_alg' => ['nullable', 'integer', 'in:-7,-257'],
            'client_data_json' => ['required', 'string', 'min:12', 'max:8192'],
        ], [
            'challenge_id.required' => 'معرّف التحدي الأمني مطلوب لربط مفتاح الأمان.',
            'webauthn_credential_id.required' => 'معرّف مفتاح الأمان (WebAuthn) مطلوب.',
            'webauthn_credential_id.min' => 'معرّف مفتاح الأمان غير صالح.',
            'webauthn_public_key.required' => 'المفتاح العام (Public Key) مطلوب لتوثيق الجهاز.',
            'client_data_json.required' => 'بيانات المتصفح المشفرة (clientDataJSON) مطلوبة.',
        ]);

        $device = AttendanceDevice::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        if ($device->status === DeviceStatus::REVOKED) {
            throw ValidationException::withMessages([
                'device' => ['لا يمكن ربط مفتاح أمان بجهاز محظور.'],
            ]);
        }

        $verified = $webAuthnService->verifyRegistration($request->user(), $validated);

        $updated = $this->deviceService->bindWebAuthnCredential(
            $device,
            $verified['credential_id'],
            $verified['public_key_pem'],
            $verified['alg']
        );

        return $this->successResponse(['device' => $updated], 'تم ربط وتوثيق مفتاح الأمان / البصمة (WebAuthn) بالجهاز بنجاح.');
    }

    protected function extractDeviceFingerprint(Request $request): ?string
    {
        $headerFp = $request->header('X-Device-Fingerprint');
        if (is_string($headerFp) && trim($headerFp) !== '') {
            return trim($headerFp);
        }

        $bodyFp = $request->input('device_fingerprint');
        if (is_string($bodyFp) && trim($bodyFp) !== '') {
            return trim($bodyFp);
        }

        return null;
    }
}
