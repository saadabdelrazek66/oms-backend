<?php

namespace App\Modules\Pricing\Enums;

enum DiscountType: string
{
    case NONE = 'none';
    case PERCENTAGE = 'percentage';
    case FIXED = 'fixed';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::NONE => 'بدون خصم',
            self::PERCENTAGE => 'نسبة مئوية (%)',
            self::FIXED => 'مبلغ ثابت',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
