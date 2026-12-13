<?php

namespace App\Modules\Attendance\Enums;

enum RegularizationStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case AUTO_EXCUSED = 'auto_excused';

    public function labelAr(): string
    {
        return match ($this) {
            self::PENDING => 'بانتظار مراجعة الإدارة',
            self::APPROVED => 'تم اعتماد التسوية',
            self::REJECTED => 'مرفوضة',
            self::AUTO_EXCUSED => 'معالج تلقائياً ضمن الرصيد الشهري',
        };
    }
}
