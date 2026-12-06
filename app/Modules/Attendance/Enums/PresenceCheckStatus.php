<?php

namespace App\Modules\Attendance\Enums;

enum PresenceCheckStatus: string
{
    case PENDING = 'pending';
    case CONFIRMED = 'confirmed';
    case MISSED = 'missed';

    public function labelAr(): string
    {
        return match ($this) {
            self::PENDING => 'بانتظار التأكيد',
            self::CONFIRMED => 'تم التأكيد',
            self::MISSED => 'فائت / لم يرد',
        };
    }
}
