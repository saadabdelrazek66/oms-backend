<?php

namespace App\Modules\Attendance\Enums;

enum OnsiteVerificationMode: string
{
    case BOTH = 'both';
    case EITHER = 'either';
    case IP_ONLY = 'ip_only';
    case GPS_ONLY = 'gps_only';

    public function labelAr(): string
    {
        return match ($this) {
            self::BOTH => 'شبكة نت الشركة + الموقع الجغرافي معاً (الأعلى أماناً)',
            self::EITHER => 'شبكة نت الشركة أو الموقع الجغرافي (مرونة تلقائية)',
            self::IP_ONLY => 'شبكة الإنترنت الخاصة بالشركة فقط (IP)',
            self::GPS_ONLY => 'الموقع الجغرافي للمقر فقط (GPS)',
        };
    }
}
