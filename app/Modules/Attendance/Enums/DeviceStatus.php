<?php

namespace App\Modules\Attendance\Enums;

enum DeviceStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REVOKED = 'revoked';

    public function labelAr(): string
    {
        return match ($this) {
            self::PENDING => 'بانتظار اعتماد الإدارة',
            self::APPROVED => 'معتمد',
            self::REVOKED => 'ملغي / محظور',
        };
    }
}
