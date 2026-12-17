<?php

namespace App\Modules\Attendance\Enums;

enum FraudFlagType: string
{
    case SAME_DEVICE_COLLISION = 'same_device_collision';
    case SHARED_IP_COLLISION = 'shared_ip_collision';
    case IMPOSSIBLE_GPS_JUMP = 'impossible_gps_jump';
    case GPS_LOW_ACCURACY = 'gps_low_accuracy';
    case UNAPPROVED_DEVICE = 'unapproved_device';
    case IDLE_TIMEOUT = 'idle_timeout';
    case MISSED_PRESENCE_CHECKS = 'missed_presence_checks';
    case OUTSIDE_OFFICE_POLICY = 'outside_office_policy';
    case MID_SHIFT_OUTSIDE_OFFICE = 'mid_shift_outside_office';
    case DEVICE_SWITCH_MID_SHIFT = 'device_switch_mid_shift';
    case EXCESSIVE_BREAK_TIME = 'excessive_break_time';

    public function labelAr(): string
    {
        return match ($this) {
            self::SAME_DEVICE_COLLISION => 'تضارب جهاز: أكثر من موظف من نفس الجهاز',
            self::SHARED_IP_COLLISION => 'تنبيه شبكة: موظفان عن بُعد من نفس الـ IP',
            self::IMPOSSIBLE_GPS_JUMP => 'قفزة موقع جغرافي غير منطقية',
            self::GPS_LOW_ACCURACY => 'دقة GPS ضعيفة أو مشبوهة',
            self::UNAPPROVED_DEVICE => 'محاولة تسجيل من جهاز غير معتمد',
            self::IDLE_TIMEOUT => 'فترة خمول طويلة أثناء الشيفت',
            self::MISSED_PRESENCE_CHECKS => 'تجاهل تنبيهات تأكيد التواجد العشوائية',
            self::OUTSIDE_OFFICE_POLICY => 'محاولة تسجيل خارج نطاق المقر أو الشبكة',
            self::MID_SHIFT_OUTSIDE_OFFICE => 'خروج عن نطاق المقر أو الشبكة أثناء الشيفت',
            self::DEVICE_SWITCH_MID_SHIFT => 'تبديل الجهاز أثناء الشيفت عن جهاز الدخول',
            self::EXCESSIVE_BREAK_TIME => 'تجاوز الحد اليومي المسموح للاستراحات',
        };
    }
}
