<?php

namespace App\Modules\Attendance\Services;

use App\Enums\WorkType;
use App\Models\User;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendanceFraudFlag;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class AttendanceAntiFraudService
{
    private const FLAG_PENALTIES = [
        FraudFlagType::SAME_DEVICE_COLLISION->value => 35,
        FraudFlagType::DEVICE_SWITCH_MID_SHIFT->value => 35,
        FraudFlagType::OUTSIDE_OFFICE_POLICY->value => 30,
        FraudFlagType::MID_SHIFT_OUTSIDE_OFFICE->value => 30,
        FraudFlagType::IMPOSSIBLE_GPS_JUMP->value => 30,
        FraudFlagType::UNAPPROVED_DEVICE->value => 25,
        FraudFlagType::MISSED_PRESENCE_CHECKS->value => 20,
        FraudFlagType::SHARED_IP_COLLISION->value => 15,
        FraudFlagType::GPS_LOW_ACCURACY->value => 15,
        FraudFlagType::EXCESSIVE_BREAK_TIME->value => 10,
        FraudFlagType::IDLE_TIMEOUT->value => 0,
    ];

    public function __construct(
        protected AttendanceGeoIpService $geoIpService
    ) {}

    /**
     * Create or update an active unresolved fraud flag for a record and refresh its trust score.
     */
    public function recordFlag(
        AttendanceRecord $record,
        FraudFlagType $type,
        string $severity,
        string $description,
        array $meta = []
    ): AttendanceFraudFlag {
        $flag = AttendanceFraudFlag::query()
            ->where('attendance_record_id', $record->id)
            ->where('flag_type', $type->value)
            ->where('is_resolved', false)
            ->first();

        if ($flag) {
            $mergedMeta = array_merge($flag->meta ?? [], $meta);
            $flag->forceFill([
                'severity' => $severity,
                'description' => $description,
                'meta' => $mergedMeta,
            ])->save();
        } else {
            $flag = AttendanceFraudFlag::create([
                'attendance_record_id' => $record->id,
                'user_id' => $record->user_id,
                'flag_type' => $type,
                'severity' => $severity,
                'description' => $description,
                'meta' => $meta,
                'is_resolved' => false,
            ]);
        }

        $this->recalculateVerificationScore($record);

        return $flag;
    }

    /**
     * Run anti-fraud cross-checks immediately after a check-in record is saved.
     *
     * @param  array{
     *   colliding_users?: Collection,
     *   onsite_result?: ?array,
     *   device?: ?AttendanceDevice,
     *   gps_accuracy_meters?: ?int
     * }  $context
     */
    public function evaluateCheckInAnomalies(
        AttendanceRecord $record,
        AttendancePolicy $policy,
        array $context = []
    ): array {
        $flags = [];

        /** @var Collection $collidingUsers */
        $collidingUsers = $context['colliding_users'] ?? collect();
        if ($collidingUsers->isNotEmpty()) {
            $peerNames = $collidingUsers
                ->map(fn ($dev) => $dev->user?->name ?? "مستخدم #{$dev->user_id}")
                ->unique()
                ->values()
                ->all();

            $flags[] = $this->recordFlag(
                $record,
                FraudFlagType::SAME_DEVICE_COLLISION,
                'high',
                'تم استخدام نفس بصمة الجهاز المسجل لدى موظف آخر: ' . implode('، ', $peerNames),
                [
                    'colliding_user_ids' => $collidingUsers->pluck('user_id')->unique()->values()->all(),
                    'colliding_user_names' => $peerNames,
                ]
            );
        }

        if ($record->work_type_snapshot === WorkType::REMOTE->value && $record->check_in_ip) {
            $sharedIpPeers = $this->geoIpService->findSharedIpRemoteUsers(
                $record->user_id,
                $record->work_date->toDateString(),
                $record->check_in_ip,
                $policy
            );

            if ($sharedIpPeers->isNotEmpty()) {
                $peerNames = $sharedIpPeers
                    ->map(fn ($rec) => $rec->user?->name ?? "مستخدم #{$rec->user_id}")
                    ->unique()
                    ->values()
                    ->all();

                $flags[] = $this->recordFlag(
                    $record,
                    FraudFlagType::SHARED_IP_COLLISION,
                    'medium',
                    'تم رصد تسجيل حضور عن بُعد من نفس عنوان IP مع موظف آخر: ' . implode('، ', $peerNames),
                    [
                        'shared_ip' => $record->check_in_ip,
                        'peer_user_ids' => $sharedIpPeers->pluck('user_id')->unique()->values()->all(),
                        'peer_user_names' => $peerNames,
                    ]
                );
            }
        }

        if ($record->check_in_lat !== null && $record->check_in_lng !== null && $record->check_in_at) {
            $previousGeoRecord = AttendanceRecord::query()
                ->where('user_id', $record->user_id)
                ->where('id', '!=', $record->id)
                ->whereNotNull('check_in_at')
                ->where(function ($q) {
                    $q->where(function ($sub) {
                        $sub->whereNotNull('check_out_lat')->whereNotNull('check_out_lng')->whereNotNull('check_out_at');
                    })->orWhere(function ($sub) {
                        $sub->whereNotNull('check_in_lat')->whereNotNull('check_in_lng');
                    });
                })
                ->orderByRaw('COALESCE(check_out_at, check_in_at) DESC')
                ->first();

            $jump = $this->geoIpService->detectImpossibleGpsJump(
                $previousGeoRecord,
                (float) $record->check_in_lat,
                (float) $record->check_in_lng,
                $record->check_in_at
            );

            if ($jump !== null) {
                $flags[] = $this->recordFlag(
                    $record,
                    FraudFlagType::IMPOSSIBLE_GPS_JUMP,
                    'high',
                    "تم رصد قفزة جغرافية غير منطقية بسرعة تقديرية {$jump['implied_speed_kmh']} كم/س بين تسجيلين.",
                    $jump
                );
            }
        }

        $accuracySuspicious = ($context['onsite_result']['gps_accuracy_suspicious'] ?? false)
            || ($record->gps_accuracy_meters !== null && $record->gps_accuracy_meters > (int) $policy->max_gps_accuracy_meters);

        if ($accuracySuspicious) {
            $flags[] = $this->recordFlag(
                $record,
                FraudFlagType::GPS_LOW_ACCURACY,
                'low',
                "دقة GPS المبلغ عنها ({$record->gps_accuracy_meters} متر) تتجاوز الحد المعتمد ({$policy->max_gps_accuracy_meters} متر).",
                [
                    'reported_accuracy_meters' => $record->gps_accuracy_meters,
                    'max_allowed_meters' => $policy->max_gps_accuracy_meters,
                ]
            );
        }

        /** @var ?AttendanceDevice $device */
        $device = $context['device'] ?? null;
        if ($device) {
            $deviceStatus = $device->status instanceof DeviceStatus
                ? $device->status
                : DeviceStatus::from((string) $device->status);

            if ($deviceStatus !== DeviceStatus::APPROVED) {
                $flags[] = $this->recordFlag(
                    $record,
                    FraudFlagType::UNAPPROVED_DEVICE,
                    'medium',
                    'تم تسجيل الحضور من جهاز غير معتمد حتى الآن.',
                    ['device_id' => $device->id, 'device_status' => $deviceStatus->value]
                );
            }
        }

        if (empty($flags)) {
            $this->recalculateVerificationScore($record);
        }

        return $flags;
    }

    /**
     * Evaluate mid-shift Geo/IP compliance (check-out & active heartbeats) and intra-shift GPS jumps.
     *
     * @return array<string, mixed>
     */
    public function evaluateMidShiftGeoCheck(
        AttendanceRecord $record,
        AttendancePolicy $policy,
        ?string $ip,
        ?float $lat,
        ?float $lng,
        ?int $accuracyMeters,
        CarbonInterface $at,
        string $actionLabel = 'أثناء الشيفت',
        bool $flagOutsideOffice = true
    ): array {
        if ($lat !== null && $lng !== null && $record->check_in_lat !== null && $record->check_in_lng !== null && $record->check_in_at) {
            $jump = $this->geoIpService->detectImpossibleGpsJumpFromPoint(
                (float) $record->check_in_lat,
                (float) $record->check_in_lng,
                $record->check_in_at,
                $lat,
                $lng,
                $at
            );

            if ($jump !== null) {
                $this->recordFlag(
                    $record,
                    FraudFlagType::IMPOSSIBLE_GPS_JUMP,
                    'high',
                    "تم رصد قفزة جغرافية غير منطقية أثناء الشيفت عند ({$actionLabel}) بسرعة تقديرية {$jump['implied_speed_kmh']} كم/س.",
                    array_merge($jump, ['action' => $actionLabel])
                );
            }
        }

        $onsite = $this->geoIpService->verifyOnsite($policy, $ip, $lat, $lng, $accuracyMeters);

        if ($onsite['gps_accuracy_suspicious']) {
            $this->recordFlag(
                $record,
                FraudFlagType::GPS_LOW_ACCURACY,
                'low',
                "دقة GPS المبلغ عنها عند ({$actionLabel}) ({$accuracyMeters} متر) تتجاوز الحد المعتمد ({$policy->max_gps_accuracy_meters} متر).",
                [
                    'action' => $actionLabel,
                    'reported_accuracy_meters' => $accuracyMeters,
                    'max_allowed_meters' => $policy->max_gps_accuracy_meters,
                ]
            );
        }

        if ($flagOutsideOffice && ($onsite['ip_configured'] || $onsite['gps_configured']) && !$onsite['passed']) {
            $this->recordFlag(
                $record,
                FraudFlagType::MID_SHIFT_OUTSIDE_OFFICE,
                'high',
                "خروج عن نطاق المقر أو الشبكة عند ({$actionLabel}): " . ($onsite['failure_reason'] ?? 'خارج النطاق المعتمد.'),
                [
                    'action' => $actionLabel,
                    'client_ip' => $ip,
                    'lat' => $lat,
                    'lng' => $lng,
                    'distance_meters' => $onsite['distance_meters'],
                    'mode' => $onsite['mode'],
                ]
            );
        }

        return $onsite;
    }

    /**
     * Resolve a fraud flag and restore the record's verification score.
     */
    public function resolveFlag(AttendanceFraudFlag $flag, User $resolver, ?string $note = null): AttendanceFraudFlag
    {
        $flag->forceFill([
            'is_resolved' => true,
            'resolved_by' => $resolver->id,
            'resolved_at' => now(),
            'resolution_note' => $note,
        ])->save();

        if ($flag->attendanceRecord) {
            $this->recalculateVerificationScore($flag->attendanceRecord);
        }

        return $flag->fresh(['user:id,name', 'resolvedBy:id,name', 'attendanceRecord']);
    }

    /**
     * Recompute and persist the 0-100 trust score based on active unresolved fraud flags.
     */
    public function recalculateVerificationScore(AttendanceRecord $record): int
    {
        $unresolvedFlags = $record->fraudFlags()
            ->where('is_resolved', false)
            ->get();

        $score = 100;
        $hasUnresolvedMissedFlag = false;

        foreach ($unresolvedFlags as $flag) {
            $typeValue = $flag->flag_type instanceof FraudFlagType
                ? $flag->flag_type->value
                : (string) $flag->flag_type;

            if ($typeValue === FraudFlagType::IDLE_TIMEOUT->value) {
                continue;
            }

            if ($typeValue === FraudFlagType::MISSED_PRESENCE_CHECKS->value) {
                $hasUnresolvedMissedFlag = true;
            }

            $score -= self::FLAG_PENALTIES[$typeValue] ?? 15;
        }

        if ($hasUnresolvedMissedFlag) {
            $missedCount = $record->presenceChecks()
                ->where('status', PresenceCheckStatus::MISSED->value)
                ->count();

            if ($missedCount > 1) {
                $score -= ($missedCount - 1) * 10;
            }
        }

        $score = max(0, min(100, $score));

        if ((int) $record->verification_score !== $score) {
            $record->forceFill(['verification_score' => $score])->save();
        }

        return $score;
    }
}
