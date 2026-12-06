<?php

namespace App\Modules\Leaves\Enums;

enum HalfDayPeriod: string
{
    case MORNING = 'morning';
    case AFTERNOON = 'afternoon';

    public function labelAr(): string
    {
        return match ($this) {
            self::MORNING => 'النصف الأول (صباحاً)',
            self::AFTERNOON => 'النصف الثاني (مساءً)',
        };
    }
}
