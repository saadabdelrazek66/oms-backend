<?php

namespace App\Modules\Attendance\Services;

use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\Carbon;
use Spatie\Activitylog\Models\Activity;

/**
 * Assemble a chronological shift audit timeline and OMS activity stream for an attendance record.
 */
class AttendanceTimelineService
{
    /**
     * Build the full timeline payload for a single attendance record without exposing sensitive secrets.
     *
     * @return array<string, mixed>
     */
    public function buildTimeline(AttendanceRecord $record): array
    {
        $record->loadMissing([
            'user:id,name,job_title,work_type',
            'user.departments:id,name',
            'device:id,device_label,platform,status',
            'checkOutDevice:id,device_label,platform,status',
            'checkInLocation:id,name',
            'checkOutLocation:id,name',
            'resolvedBy:id,name',
            'breaks' => fn ($q) => $q->orderBy('started_at'),
            'presenceChecks' => fn ($q) => $q->orderBy('dispatched_at'),
            'fraudFlags' => fn ($q) => $q->with('resolvedBy:id,name')->orderBy('created_at'),
        ]);

        $events = [];

        $this->appendCheckInEvent($record, $events);
        $this->appendBreakEvents($record, $events);
        $this->appendPresenceEvents($record, $events);
        $this->appendFraudFlagEvents($record, $events);
        $this->appendRegularizationAndCheckOutEvents($record, $events);
        $this->appendAdminResolutionEvent($record, $events);
        $activityCount = $this->appendOmsActivityEvents($record, $events);

        usort($events, static function (array $a, array $b): int {
            $cmp = ($a['sort_ts'] ?? 0) <=> ($b['sort_ts'] ?? 0);
            if ($cmp !== 0) {
                return $cmp;
            }
            return ($a['priority'] ?? 50) <=> ($b['priority'] ?? 50);
        });

        $cleanEvents = array_map(static function (array $event): array {
            unset($event['sort_ts'], $event['priority']);
            return $event;
        }, $events);

        $statusVal = $record->status instanceof \BackedEnum ? $record->status->value : (string) $record->status;
        $regVal = $record->regularization_status instanceof \BackedEnum
            ? $record->regularization_status->value
            : (string) ($record->regularization_status ?? '');

        return [
            'record' => [
                'id' => $record->id,
                'work_date' => $record->work_date?->toDateString(),
                'status' => $statusVal,
                'regularization_status' => $regVal ?: null,
                'work_type_snapshot' => $record->work_type_snapshot,
                'expected_start_time' => $record->expected_start_time,
                'expected_end_time' => $record->expected_end_time,
                'check_in_at' => $record->check_in_at?->toIso8601String(),
                'check_out_at' => $record->check_out_at?->toIso8601String(),
                'worked_minutes' => (int) ($record->worked_minutes ?? 0),
                'break_minutes' => (int) ($record->break_minutes ?? 0),
                'late_minutes' => (int) ($record->late_minutes ?? 0),
                'early_leave_minutes' => (int) ($record->early_leave_minutes ?? 0),
                'overtime_minutes' => (int) ($record->overtime_minutes ?? 0),
                'overtime_approved' => (bool) $record->overtime_approved,
                'penalty_exempted' => (bool) $record->penalty_exempted,
                'penalty_exemption_reason' => $record->penalty_exemption_reason,
                'verification_score' => (int) ($record->verification_score ?? 100),
                'user' => $record->user ? [
                    'id' => $record->user->id,
                    'name' => $record->user->name,
                    'job_title' => $record->user->job_title,
                    'department' => $record->user->departments?->pluck('name')->implode('، '),
                ] : null,
            ],
            'summary' => [
                'events_count' => count($cleanEvents),
                'breaks_count' => $record->breaks->count(),
                'presence_checks_count' => $record->presenceChecks->count(),
                'fraud_flags_count' => $record->fraudFlags->count(),
                'open_fraud_flags_count' => $record->fraudFlags->where('is_resolved', false)->count(),
                'oms_activity_count' => $activityCount,
            ],
            'events' => $cleanEvents,
        ];
    }

    private function appendCheckInEvent(AttendanceRecord $record, array &$events): void
    {
        if (!$record->check_in_at) {
            return;
        }

        $locationLabel = $record->checkInLocation?->name;
        $deviceLabel = $record->device?->device_label;
        $parts = array_filter([
            $locationLabel ? "الفرع: {$locationLabel}" : null,
            $deviceLabel ? "الجهاز: {$deviceLabel}" : null,
            $record->check_in_ip ? "IP: {$record->check_in_ip}" : null,
            $record->distance_from_office_meters !== null ? "المسافة: {$record->distance_from_office_meters}م" : null,
            $record->webauthn_verified ? 'تم التحقق بالبصمة (WebAuthn)' : null,
            $record->late_minutes > 0 ? "تأخير {$record->late_minutes} دقيقة" : 'في الموعد',
        ]);

        $events[] = [
            'id' => "check-in-{$record->id}",
            'type' => 'check_in',
            'category' => 'clock',
            'severity' => $record->late_minutes > 0 ? 'warning' : 'success',
            'title' => 'تسجيل الحضور (Check-in)',
            'subtitle' => implode(' • ', $parts),
            'timestamp' => $record->check_in_at->toIso8601String(),
            'sort_ts' => $record->check_in_at->getTimestamp(),
            'priority' => 10,
            'meta' => [
                'ip' => $record->check_in_ip,
                'location' => $locationLabel,
                'device' => $deviceLabel,
                'distance_meters' => $record->distance_from_office_meters,
                'gps_accuracy_meters' => $record->gps_accuracy_meters,
                'webauthn_verified' => (bool) $record->webauthn_verified,
                'late_minutes' => (int) ($record->late_minutes ?? 0),
            ],
        ];
    }

    private function appendBreakEvents(AttendanceRecord $record, array &$events): void
    {
        foreach ($record->breaks as $brk) {
            if ($brk->started_at) {
                $events[] = [
                    'id' => "break-start-{$brk->id}",
                    'type' => 'break_start',
                    'category' => 'break',
                    'severity' => 'info',
                    'title' => 'بدء استراحة',
                    'subtitle' => $brk->notes ? "ملاحظة: {$brk->notes}" : 'بداية وقت الاستراحة',
                    'timestamp' => $brk->started_at->toIso8601String(),
                    'sort_ts' => $brk->started_at->getTimestamp(),
                    'priority' => 20,
                    'meta' => ['notes' => $brk->notes],
                ];
            }

            if ($brk->ended_at) {
                $duration = (int) ($brk->duration_minutes ?? 0);
                $events[] = [
                    'id' => "break-end-{$brk->id}",
                    'type' => 'break_end',
                    'category' => 'break',
                    'severity' => 'info',
                    'title' => 'انتهاء الاستراحة واستئناف العمل',
                    'subtitle' => "المدة: {$duration} دقيقة",
                    'timestamp' => $brk->ended_at->toIso8601String(),
                    'sort_ts' => $brk->ended_at->getTimestamp(),
                    'priority' => 25,
                    'meta' => ['duration_minutes' => $duration],
                ];
            }
        }
    }

    private function appendPresenceEvents(AttendanceRecord $record, array &$events): void
    {
        foreach ($record->presenceChecks as $check) {
            $statusVal = $check->status instanceof PresenceCheckStatus
                ? $check->status->value
                : (string) $check->status;

            if ($check->dispatched_at) {
                $events[] = [
                    'id' => "presence-dispatch-{$check->id}",
                    'type' => 'presence_dispatched',
                    'category' => 'security',
                    'severity' => 'info',
                    'title' => 'إرسال تحقق تواجد مفاجئ',
                    'subtitle' => "مهلة الانتهاء: {$check->expires_at?->format('H:i')}",
                    'timestamp' => $check->dispatched_at->toIso8601String(),
                    'sort_ts' => $check->dispatched_at->getTimestamp(),
                    'priority' => 30,
                    'meta' => [
                        'check_id' => $check->id,
                        'status' => $statusVal,
                    ],
                ];
            }

            if ($check->responded_at) {
                $events[] = [
                    'id' => "presence-resp-{$check->id}",
                    'type' => 'presence_responded',
                    'category' => 'security',
                    'severity' => $statusVal === PresenceCheckStatus::CONFIRMED->value ? 'success' : 'warning',
                    'title' => $statusVal === PresenceCheckStatus::CONFIRMED->value
                        ? 'تم تأكيد التواجد بنجاح'
                        : 'استجابة لتحقق التواجد',
                    'subtitle' => implode(' • ', array_filter([
                        $check->response_ip ? "IP: {$check->response_ip}" : null,
                        $check->webauthn_verified ? 'مع تحقق WebAuthn' : null,
                        $check->failed_attempts > 0 ? "محاولات خاطئة: {$check->failed_attempts}" : null,
                    ])),
                    'timestamp' => $check->responded_at->toIso8601String(),
                    'sort_ts' => $check->responded_at->getTimestamp(),
                    'priority' => 32,
                    'meta' => [
                        'status' => $statusVal,
                        'response_ip' => $check->response_ip,
                        'failed_attempts' => (int) ($check->failed_attempts ?? 0),
                    ],
                ];
            } elseif ($statusVal === PresenceCheckStatus::MISSED->value && $check->expires_at) {
                $events[] = [
                    'id' => "presence-missed-{$check->id}",
                    'type' => 'presence_missed',
                    'category' => 'security',
                    'severity' => 'danger',
                    'title' => 'فوات تحقق التواجد (Missed)',
                    'subtitle' => 'لم يستجب الموظف قبل انتهاء المهلة أو تجاوز عدد المحاولات المسموح',
                    'timestamp' => $check->expires_at->toIso8601String(),
                    'sort_ts' => $check->expires_at->getTimestamp(),
                    'priority' => 34,
                    'meta' => ['status' => $statusVal, 'failed_attempts' => (int) ($check->failed_attempts ?? 0)],
                ];
            }
        }
    }

    private function appendFraudFlagEvents(AttendanceRecord $record, array &$events): void
    {
        foreach ($record->fraudFlags as $flag) {
            $flagType = $flag->flag_type instanceof \BackedEnum ? $flag->flag_type->value : (string) $flag->flag_type;
            $sev = in_array($flag->severity, ['high', 'critical'], true) ? 'danger' : 'warning';

            if ($flag->created_at) {
                $events[] = [
                    'id' => "flag-open-{$flag->id}",
                    'type' => 'fraud_flag',
                    'category' => 'security',
                    'severity' => $sev,
                    'title' => "رصد مخالفة أمنية ({$flagType})",
                    'subtitle' => (string) ($flag->description ?: $flagType),
                    'timestamp' => $flag->created_at->toIso8601String(),
                    'sort_ts' => $flag->created_at->getTimestamp(),
                    'priority' => 40,
                    'meta' => [
                        'flag_id' => $flag->id,
                        'flag_type' => $flagType,
                        'severity' => $flag->severity,
                        'is_resolved' => (bool) $flag->is_resolved,
                    ],
                ];
            }

            if ($flag->is_resolved && $flag->resolved_at) {
                $resolverName = $flag->resolvedBy?->name ?? 'الإدارة';
                $events[] = [
                    'id' => "flag-resolved-{$flag->id}",
                    'type' => 'fraud_resolved',
                    'category' => 'admin',
                    'severity' => 'success',
                    'title' => "تسوية المخالفة ({$flagType})",
                    'subtitle' => implode(' • ', array_filter([
                        "بواسطة: {$resolverName}",
                        $flag->resolution_note ? "الملاحظة: {$flag->resolution_note}" : null,
                    ])),
                    'timestamp' => $flag->resolved_at->toIso8601String(),
                    'sort_ts' => $flag->resolved_at->getTimestamp(),
                    'priority' => 45,
                    'meta' => ['resolved_by' => $resolverName],
                ];
            }
        }
    }

    private function appendRegularizationAndCheckOutEvents(AttendanceRecord $record, array &$events): void
    {
        if ($record->regularization_submitted_at) {
            $events[] = [
                'id' => "reg-submit-{$record->id}",
                'type' => 'regularization_submitted',
                'category' => 'clock',
                'severity' => 'warning',
                'title' => 'تقديم طلب تسوية انصراف منسي',
                'subtitle' => implode(' • ', array_filter([
                    $record->requested_check_out_at ? "الانصراف المطلوب: {$record->requested_check_out_at->format('H:i')}" : null,
                    $record->regularization_reason ? "السبب: {$record->regularization_reason}" : null,
                ])),
                'timestamp' => $record->regularization_submitted_at->toIso8601String(),
                'sort_ts' => $record->regularization_submitted_at->getTimestamp(),
                'priority' => 60,
                'meta' => [
                    'requested_check_out_at' => $record->requested_check_out_at?->toIso8601String(),
                    'reason' => $record->regularization_reason,
                ],
            ];
        }

        if ($record->check_out_at) {
            $outLocation = $record->checkOutLocation?->name;
            $outDevice = $record->checkOutDevice?->device_label;
            $parts = array_filter([
                $outLocation ? "الفرع: {$outLocation}" : null,
                $outDevice ? "الجهاز: {$outDevice}" : null,
                $record->check_out_ip ? "IP: {$record->check_out_ip}" : null,
                $record->check_out_distance_meters !== null ? "المسافة: {$record->check_out_distance_meters}م" : null,
                "ساعات العمل: " . round(($record->worked_minutes ?? 0) / 60, 2) . "س",
                $record->early_leave_minutes > 0 ? "انصراف مبكر: {$record->early_leave_minutes}د" : null,
                $record->overtime_minutes > 0 ? ("إضافي: {$record->overtime_minutes}د" . ($record->overtime_approved ? ' (معتمد)' : ' (غير معتمد)')) : null,
            ]);

            $events[] = [
                'id' => "check-out-{$record->id}",
                'type' => 'check_out',
                'category' => 'clock',
                'severity' => $record->early_leave_minutes > 0 ? 'warning' : 'success',
                'title' => 'تسجيل الانصراف (Check-out)',
                'subtitle' => implode(' • ', $parts),
                'timestamp' => $record->check_out_at->toIso8601String(),
                'sort_ts' => $record->check_out_at->getTimestamp(),
                'priority' => 70,
                'meta' => [
                    'ip' => $record->check_out_ip,
                    'location' => $outLocation,
                    'device' => $outDevice,
                    'worked_minutes' => (int) ($record->worked_minutes ?? 0),
                    'early_leave_minutes' => (int) ($record->early_leave_minutes ?? 0),
                    'overtime_minutes' => (int) ($record->overtime_minutes ?? 0),
                    'overtime_approved' => (bool) $record->overtime_approved,
                ],
            ];
        }
    }

    private function appendAdminResolutionEvent(AttendanceRecord $record, array &$events): void
    {
        if (!$record->resolved_at) {
            return;
        }

        $resolverName = $record->resolvedBy?->name ?? 'الإدارة';
        $parts = array_filter([
            "بواسطة: {$resolverName}",
            $record->resolution_type ? "القرار: {$record->resolution_type}" : null,
            $record->penalty_exempted ? 'إعفاء من خصم اليوم' : null,
            $record->overtime_approved ? 'اعتماد الوقت الإضافي' : null,
            $record->resolution_notes ? "ملاحظات: {$record->resolution_notes}" : null,
        ]);

        $events[] = [
            'id' => "admin-res-{$record->id}",
            'type' => 'admin_resolution',
            'category' => 'admin',
            'severity' => 'info',
            'title' => 'إجراء ومراجعة إدارية',
            'subtitle' => implode(' • ', $parts),
            'timestamp' => $record->resolved_at->toIso8601String(),
            'sort_ts' => $record->resolved_at->getTimestamp(),
            'priority' => 80,
            'meta' => [
                'resolution_type' => $record->resolution_type,
                'resolved_by' => $resolverName,
                'penalty_exempted' => (bool) $record->penalty_exempted,
                'overtime_approved' => (bool) $record->overtime_approved,
            ],
        ];
    }

    private function appendOmsActivityEvents(AttendanceRecord $record, array &$events): int
    {
        if (!$record->work_date && !$record->check_in_at) {
            return 0;
        }

        $workDate = $record->work_date instanceof Carbon
            ? $record->work_date->toDateString()
            : Carbon::parse((string) $record->work_date)->toDateString();

        $windowStart = $record->check_in_at
            ? $record->check_in_at->copy()->subMinutes(5)
            : Carbon::parse($workDate)->startOfDay();
        $windowEnd = $record->check_out_at
            ? $record->check_out_at->copy()->addMinutes(10)
            : Carbon::parse($workDate)->endOfDay();

        $count = 0;
        try {
            $activities = Activity::query()
                ->where('causer_id', $record->user_id)
                ->whereBetween('created_at', [$windowStart, $windowEnd])
                ->orderBy('created_at')
                ->limit(30)
                ->get(['id', 'description', 'event', 'subject_type', 'subject_id', 'created_at']);

            foreach ($activities as $act) {
                if (!$act->created_at) {
                    continue;
                }
                $subjectShort = $act->subject_type ? class_basename((string) $act->subject_type) : null;
                $events[] = [
                    'id' => "activity-{$act->id}",
                    'type' => 'oms_activity',
                    'category' => 'activity',
                    'severity' => 'info',
                    'title' => (string) ($act->description ?: 'نشاط داخل النظام'),
                    'subtitle' => implode(' • ', array_filter([
                        $subjectShort ? "{$subjectShort} #{$act->subject_id}" : null,
                        $act->event ? "الحدث: {$act->event}" : null,
                    ])),
                    'timestamp' => $act->created_at->toIso8601String(),
                    'sort_ts' => $act->created_at->getTimestamp(),
                    'priority' => 50,
                    'meta' => [
                        'event' => $act->event,
                        'subject_type' => $subjectShort,
                        'subject_id' => $act->subject_id,
                    ],
                ];
                $count++;
            }
        } catch (\Throwable) {
            // Gracefully degrade if activity_log table is absent in isolated contexts
        }

        return $count;
    }
}
