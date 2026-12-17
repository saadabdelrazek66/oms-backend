<?php

namespace App\Modules\Attendance\Services;

use App\Models\User;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePolicy;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class AttendanceDeviceService
{
    /**
     * Resolve or register the employee's browser/device and check device-binding & collision rules.
     *
     * @param  array{device_label?: ?string, user_agent?: ?string, platform?: ?string, ip?: ?string, webauthn_credential_id?: ?string}  $context
     * @return array{
     *   device: AttendanceDevice,
     *   allowed: bool,
     *   is_new_device: bool,
     *   auto_approved: bool,
     *   colliding_users: Collection,
     *   rejection_reason: ?string
     * }
     */
    public function resolveDeviceForUser(
        User $user,
        AttendancePolicy $policy,
        string $fingerprint,
        array $context = []
    ): array {
        $fingerprint = trim($fingerprint);
        if ($fingerprint === '') {
            throw ValidationException::withMessages([
                'device_fingerprint' => ['تعذر قراءة بصمة الجهاز. يرجى تحديث الصفحة والمحاولة مرة أخرى.'],
            ]);
        }

        $collidingUsers = $this->findOtherUsersWithFingerprint($user->id, $fingerprint);

        $existing = AttendanceDevice::query()
            ->where('user_id', $user->id)
            ->where('device_fingerprint', $fingerprint)
            ->first();

        $isNewDevice = $existing === null;
        $autoApproved = false;

        if (!$existing) {
            $hasAnyPriorDevice = AttendanceDevice::query()
                ->where('user_id', $user->id)
                ->exists();

            $initialStatus = ($policy->auto_approve_first_device && !$hasAnyPriorDevice)
                ? DeviceStatus::APPROVED
                : DeviceStatus::PENDING;

            $autoApproved = $initialStatus === DeviceStatus::APPROVED;

            $existing = AttendanceDevice::create([
                'user_id' => $user->id,
                'device_fingerprint' => $fingerprint,
                'device_label' => $context['device_label'] ?? null,
                'user_agent' => $context['user_agent'] ?? null,
                'platform' => $context['platform'] ?? null,
                'webauthn_credential_id' => $context['webauthn_credential_id'] ?? null,
                'status' => $initialStatus,
                'approved_at' => $autoApproved ? now() : null,
                'last_used_at' => now(),
                'last_ip' => $context['ip'] ?? null,
            ]);
        } else {
            $existing->forceFill([
                'device_label' => $context['device_label'] ?? $existing->device_label,
                'user_agent' => $context['user_agent'] ?? $existing->user_agent,
                'platform' => $context['platform'] ?? $existing->platform,
                'last_used_at' => now(),
                'last_ip' => $context['ip'] ?? $existing->last_ip,
            ])->save();
        }

        $status = $existing->status instanceof DeviceStatus
            ? $existing->status
            : DeviceStatus::from((string) $existing->status);

        if ($status === DeviceStatus::REVOKED) {
            return [
                'device' => $existing,
                'allowed' => false,
                'is_new_device' => $isNewDevice,
                'auto_approved' => false,
                'colliding_users' => $collidingUsers,
                'rejection_reason' => 'هذا الجهاز محظور من تسجيل الحضور بقرار الإدارة.',
            ];
        }

        $allowed = !$policy->require_device_binding || $status === DeviceStatus::APPROVED;
        $rejectionReason = $allowed
            ? null
            : 'تم تسجيل هذا الجهاز كجهاز جديد، وهو بانتظار اعتماد المدير قبل السماح بتسجيل الحضور منه.';

        return [
            'device' => $existing,
            'allowed' => $allowed,
            'is_new_device' => $isNewDevice,
            'auto_approved' => $autoApproved,
            'colliding_users' => $collidingUsers,
            'rejection_reason' => $rejectionReason,
        ];
    }

    /**
     * Find other employees who have a device registered with the exact same fingerprint.
     */
    public function findOtherUsersWithFingerprint(int $userId, string $fingerprint): Collection
    {
        return AttendanceDevice::query()
            ->where('device_fingerprint', trim($fingerprint))
            ->where('user_id', '!=', $userId)
            ->where('status', '!=', DeviceStatus::REVOKED->value)
            ->with('user:id,name')
            ->get();
    }

    /**
     * Approve a pending or previously revoked device for future clock-ins.
     */
    public function approveDevice(AttendanceDevice $device, User $approver): AttendanceDevice
    {
        $device->forceFill([
            'status' => DeviceStatus::APPROVED,
            'approved_by' => $approver->id,
            'approved_at' => now(),
        ])->save();

        return $device->fresh(['user:id,name', 'approvedBy:id,name']);
    }

    /**
     * Revoke/block a device so it can no longer be used for attendance.
     */
    public function revokeDevice(AttendanceDevice $device, User $actor): AttendanceDevice
    {
        $device->forceFill([
            'status' => DeviceStatus::REVOKED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ])->save();

        return $device->fresh(['user:id,name', 'approvedBy:id,name']);
    }

    /**
     * Store WebAuthn credential details on an employee's device.
     */
    public function bindWebAuthnCredential(
        AttendanceDevice $device,
        string $credentialId,
        ?string $publicKey = null,
        ?int $alg = null
    ): AttendanceDevice {
        $device->forceFill([
            'webauthn_credential_id' => $credentialId,
            'webauthn_public_key' => $publicKey,
            'webauthn_public_key_alg' => $alg,
            'webauthn_sign_count' => 0,
        ])->save();

        return $device->fresh();
    }

    /**
     * Enforce continuous device verification on mid-shift actions (checkout, breaks, presence checks, heartbeat).
     * Blocks revoked or unapproved devices when require_device_binding is enabled, and flags device switches.
     */
    public function verifyActiveSessionDevice(
        User $user,
        \App\Modules\Attendance\Models\AttendanceRecord $record,
        AttendancePolicy $policy,
        ?string $fingerprint,
        AttendanceAntiFraudService $antiFraudService,
        string $actionLabel = 'العملية',
        ?string $ip = null,
        bool $blockSwitchIfUnapproved = true
    ): ?AttendanceDevice {
        $cleanFp = trim((string) ($fingerprint ?? ''));

        if ($cleanFp === '') {
            if ($policy->require_device_binding) {
                throw ValidationException::withMessages([
                    'device_fingerprint' => ["تعذر التحقق من بصمة الجهاز أثناء {$actionLabel}. يرجى تحديث الصفحة والمحاولة مرة أخرى."],
                ]);
            }
            return $record->device;
        }

        $device = AttendanceDevice::query()
            ->where('user_id', $user->id)
            ->where('device_fingerprint', $cleanFp)
            ->first();

        if (!$device) {
            $antiFraudService->recordFlag(
                $record,
                FraudFlagType::DEVICE_SWITCH_MID_SHIFT,
                'high',
                "محاولة تنفيذ ({$actionLabel}) من جهاز غير مسجل ومختلف عن جهاز تسجيل الدخول.",
                ['action' => $actionLabel, 'submitted_fingerprint_prefix' => substr($cleanFp, 0, 12)]
            );

            if ($policy->require_device_binding) {
                throw ValidationException::withMessages([
                    'device_fingerprint' => ['تم رصد محاولة تنفيذ العملية من جهاز غير معتمد ومختلف عن جهاز بداية الشيفت.'],
                ]);
            }

            return null;
        }

        $status = $device->status instanceof DeviceStatus
            ? $device->status
            : DeviceStatus::from((string) $device->status);

        if ($status === DeviceStatus::REVOKED) {
            $antiFraudService->recordFlag(
                $record,
                FraudFlagType::DEVICE_SWITCH_MID_SHIFT,
                'high',
                "محاولة تنفيذ ({$actionLabel}) من جهاز محظور.",
                ['action' => $actionLabel, 'device_id' => $device->id]
            );

            throw ValidationException::withMessages([
                'device_fingerprint' => ['هذا الجهاز محظور من الإدارة ولا يمكن استخدامه.'],
            ]);
        }

        if ($record->device_id && (int) $device->id !== (int) $record->device_id) {
            $antiFraudService->recordFlag(
                $record,
                FraudFlagType::DEVICE_SWITCH_MID_SHIFT,
                $status === DeviceStatus::APPROVED ? 'medium' : 'high',
                "تم رصد تبديل الجهاز أثناء الشيفت عند ({$actionLabel}).",
                [
                    'action' => $actionLabel,
                    'check_in_device_id' => $record->device_id,
                    'used_device_id' => $device->id,
                    'used_device_status' => $status->value,
                ]
            );

            if ($policy->require_device_binding && $blockSwitchIfUnapproved && $status !== DeviceStatus::APPROVED) {
                throw ValidationException::withMessages([
                    'device_fingerprint' => ['الجهاز المستخدم غير معتمد ولا يطابق جهاز تسجيل الحضور.'],
                ]);
            }
        }

        $device->forceFill([
            'last_used_at' => now(),
            'last_ip' => $ip ?? $device->last_ip,
        ])->save();

        return $device;
    }
}
