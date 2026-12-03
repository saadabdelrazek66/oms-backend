<?php

namespace App\Modules\Pricing\Enums;

enum PriceAdjustmentType: string
{
    case PERCENTAGE_INCREASE = 'percentage_increase';
    case PERCENTAGE_DECREASE = 'percentage_decrease';
    case FIXED_INCREASE = 'fixed_increase';
    case FIXED_DECREASE = 'fixed_decrease';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::PERCENTAGE_INCREASE => 'زيادة بنسبة مئوية (%)',
            self::PERCENTAGE_DECREASE => 'تخفيض بنسبة مئوية (%)',
            self::FIXED_INCREASE => 'زيادة بمبلغ ثابت',
            self::FIXED_DECREASE => 'تخفيض بمبلغ ثابت',
        };
    }

    public function isPercentage(): bool
    {
        return in_array($this, [self::PERCENTAGE_INCREASE, self::PERCENTAGE_DECREASE], true);
    }

    public function isIncrease(): bool
    {
        return in_array($this, [self::PERCENTAGE_INCREASE, self::FIXED_INCREASE], true);
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
