<?php

namespace App\Modules\Performance\Enums;

enum PointRuleCategory: string
{
    case TIMELINESS = 'timeliness';
    case QUALITY = 'quality';
    case PRIORITY = 'priority';
    case MANUAL = 'manual';

    public function labelAr(): string
    {
        return match ($this) {
            self::TIMELINESS => 'الالتزام بالمواعيد',
            self::QUALITY => 'جودة التسليم والاعتماد',
            self::PRIORITY => 'المهام العاجلة',
            self::MANUAL => 'مكافآت وخصومات إدارية',
        };
    }
}
