<?php

namespace App\Modules\Finance\Enums;

enum ExpenseCycle: string
{
    case UNSCHEDULED = 'unscheduled';
    case MONTHLY = 'monthly';
    case QUARTERLY = 'quarterly';
    case SEMI_ANNUAL = 'semi_annual';
    case ANNUAL = 'annual';
    case BIENNIAL = 'biennial';
    case CUSTOM = 'custom';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::UNSCHEDULED => 'غير محدد / متكرر بالاستخدام',
            self::MONTHLY => 'شهري',
            self::QUARTERLY => 'ربع سنوي (3 شهور)',
            self::SEMI_ANNUAL => 'نصف سنوي (6 شهور)',
            self::ANNUAL => 'سنوي (12 شهراً)',
            self::BIENNIAL => 'كل سنتين (24 شهراً)',
            self::CUSTOM => 'مدة مخصصة (بالأشهر)',
        };
    }

    public function defaultMonths(): int
    {
        return match ($this) {
            self::UNSCHEDULED, self::MONTHLY, self::CUSTOM => 1,
            self::QUARTERLY => 3,
            self::SEMI_ANNUAL => 6,
            self::ANNUAL => 12,
            self::BIENNIAL => 24,
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
