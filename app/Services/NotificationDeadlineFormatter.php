<?php

namespace App\Services;

use App\Modules\Performance\Services\EffectiveDeadlineResolver;
use Carbon\Carbon;

class NotificationDeadlineFormatter
{
    public function __construct(
        protected EffectiveDeadlineResolver $deadlineResolver
    ) {}

    /**
     * Build standardized Arabic time & deadline placeholders for notification templates.
     *
     * @param Carbon|string|null $rawDeadline
     * @param array{
     *   source_type?: string,
     *   source_id?: int,
     *   user?: \App\Models\User|null,
     *   original_deadline?: Carbon|string|null,
     *   is_displaced?: bool,
     *   displaced_reason?: string|null,
     *   completed_at?: Carbon|string|null,
     *   now?: Carbon|null,
     *   fallback_label?: string
     * } $options
     * @return array{
     *   deadline: string,
     *   time_remaining: string,
     *   deadline_status: string,
     *   shift_note: string,
     *   sent_at: string
     * }
     */
    public function forDeadline($rawDeadline, array $options = []): array
    {
        $now = ($options['now'] ?? null) instanceof Carbon ? $options['now']->copy() : now();
        $sentAt = self::formatClockLabel($now);
        $fallbackLabel = (string) ($options['fallback_label'] ?? 'غير محدد');

        $parsedRaw = $this->parseDeadline($rawDeadline);
        $parsedOrig = !empty($options['original_deadline'])
            ? $this->parseDeadline($options['original_deadline'])
            : null;

        $isDisplaced = (bool) ($options['is_displaced'] ?? false);
        $shiftReason = $options['displaced_reason'] ?? null;
        $effective = $parsedRaw;

        if (!empty($options['source_type']) && !empty($options['source_id'])) {
            $resolved = $this->deadlineResolver->resolve(
                rawDeadline: $parsedRaw,
                originalDeadline: $parsedOrig,
                sourceType: (string) $options['source_type'],
                sourceId: (int) $options['source_id'],
                user: $options['user'] ?? null,
                isDisplacedFlag: $isDisplaced,
                displacedReason: $shiftReason
            );
            $effective = $resolved['effective_deadline'] ?? $parsedRaw;
            $isDisplaced = (bool) ($resolved['is_displaced'] ?? $isDisplaced);
            $shiftReason = $resolved['shift_notes'] ?? $shiftReason;
        }

        $shiftNote = '';
        if ($isDisplaced) {
            $shiftNote = $shiftReason
                ? "🔄 *مراعاة التشفيت:* {$shiftReason}"
                : '🔄 *مراعاة التشفيت:* الموعد أعلاه يعكس الموعد العادل بعد ترحيل الساعات';
        }

        if (!$effective) {
            return [
                'deadline' => $fallbackLabel,
                'time_remaining' => $fallbackLabel,
                'deadline_status' => 'بدون موعد ⚪',
                'shift_note' => $shiftNote,
                'sent_at' => $sentAt,
            ];
        }

        $hasExplicitTime = $this->hasExplicitTime($rawDeadline) || $isDisplaced;
        $deadlineStr = self::formatDeadlineArabic($effective, $hasExplicitTime);

        if (!empty($options['completed_at'])) {
            $completedAt = $this->parseDeadline($options['completed_at']) ?? $now;
            $diffMinutes = (int) $effective->diffInMinutes($completedAt, false);

            if ($diffMinutes <= 0) {
                return [
                    'deadline' => $deadlineStr,
                    'time_remaining' => 'تم التسليم في الموعد ✅',
                    'deadline_status' => 'منجز في الموعد ✅',
                    'shift_note' => $shiftNote,
                    'sent_at' => $sentAt,
                ];
            }

            $lateText = self::formatDurationArabic($diffMinutes);
            return [
                'deadline' => $deadlineStr,
                'time_remaining' => "تم التسليم متأخراً بـ {$lateText} ⚠️",
                'deadline_status' => 'سُلّم متأخراً ⚠️',
                'shift_note' => $shiftNote,
                'sent_at' => $sentAt,
            ];
        }

        $diffMinutes = (int) $now->diffInMinutes($effective, false);

        if ($diffMinutes < 0) {
            $overdueText = self::formatDurationArabic(abs($diffMinutes));
            return [
                'deadline' => $deadlineStr,
                'time_remaining' => "متأخر منذ {$overdueText} 🔴",
                'deadline_status' => $isDisplaced ? 'متأخر (بعد التشفيت) 🔴' : 'متأخر 🔴',
                'shift_note' => $shiftNote,
                'sent_at' => $sentAt,
            ];
        }

        $remainingText = $diffMinutes < 1
            ? 'أقل من دقيقة'
            : self::formatDurationArabic($diffMinutes);

        if ($diffMinutes <= 120) {
            $status = $isDisplaced ? 'عاجل - أقل من ساعتين (مشفت) 🔥' : 'عاجل - أقل من ساعتين 🔥';
        } elseif ($diffMinutes <= 480) {
            $status = $isDisplaced ? 'اقترب الموعد (مشفت) 🔄' : 'اقترب الموعد 🟡';
        } else {
            $status = $isDisplaced ? 'ضمن الموعد (مُرحّل بالتشفيت) 🔄' : 'ضمن الموعد 🟢';
        }

        return [
            'deadline' => $deadlineStr,
            'time_remaining' => "متبقي {$remainingText} ⏳",
            'deadline_status' => $status,
            'shift_note' => $shiftNote,
            'sent_at' => $sentAt,
        ];
    }

    public static function formatDurationArabic(int $totalMinutes): string
    {
        $absMinutes = abs($totalMinutes);
        if ($absMinutes < 1) {
            return 'أقل من دقيقة';
        }

        $days = intdiv($absMinutes, 1440);
        $hours = intdiv($absMinutes % 1440, 60);
        $minutes = $absMinutes % 60;

        $parts = [];

        if ($days > 0) {
            if ($days === 1) {
                $parts[] = '1 يوم';
            } elseif ($days === 2) {
                $parts[] = '2 يوم';
            } elseif ($days <= 10) {
                $parts[] = "{$days} أيام";
            } else {
                $parts[] = "{$days} يوم";
            }
        }

        if ($hours > 0) {
            if ($hours === 1) {
                $parts[] = '1 ساعة';
            } elseif ($hours === 2) {
                $parts[] = '2 ساعة';
            } elseif ($hours <= 10) {
                $parts[] = "{$hours} ساعات";
            } else {
                $parts[] = "{$hours} ساعة";
            }
        }

        if ($minutes > 0) {
            if ($minutes === 1) {
                $parts[] = '1 دقيقة';
            } elseif ($minutes === 2) {
                $parts[] = '2 دقيقة';
            } elseif ($minutes <= 10) {
                $parts[] = "{$minutes} دقائق";
            } else {
                $parts[] = "{$minutes} دقيقة";
            }
        }

        return implode(' و ', $parts);
    }

    public static function formatDeadlineArabic(Carbon $dt, bool $withTime = true): string
    {
        $dayName = self::arabicWeekday($dt);
        $datePart = $dt->format('Y-m-d');

        if (!$withTime) {
            return "{$dayName} {$datePart} (نهاية اليوم)";
        }

        $period = $dt->hour >= 12 ? 'م' : 'ص';
        $timeStr = $dt->format('h:i');

        return "{$dayName} {$datePart} - {$timeStr} {$period}";
    }

    public static function formatClockLabel(Carbon $dt): string
    {
        $period = $dt->hour >= 12 ? 'م' : 'ص';
        return $dt->format('Y-m-d h:i ') . $period;
    }

    private static function arabicWeekday(Carbon $dt): string
    {
        return match ($dt->dayOfWeek) {
            Carbon::SATURDAY => 'السبت',
            Carbon::SUNDAY => 'الأحد',
            Carbon::MONDAY => 'الاثنين',
            Carbon::TUESDAY => 'الثلاثاء',
            Carbon::WEDNESDAY => 'الأربعاء',
            Carbon::THURSDAY => 'الخميس',
            Carbon::FRIDAY => 'الجمعة',
            default => '',
        };
    }

    private function parseDeadline($value): ?Carbon
    {
        if (!$value) {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value->copy();
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        try {
            $dt = Carbon::parse($str);
            if (!$this->hasExplicitTime($value)) {
                return $dt->endOfDay();
            }
            return $dt;
        } catch (\Throwable) {
            return null;
        }
    }

    private function hasExplicitTime($value): bool
    {
        if ($value instanceof Carbon) {
            return $value->format('H:i:s') !== '00:00:00';
        }
        $str = (string) $value;
        return str_contains($str, ':') && !str_ends_with(trim($str), '00:00:00');
    }
}
