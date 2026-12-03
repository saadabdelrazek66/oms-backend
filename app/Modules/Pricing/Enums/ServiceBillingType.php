<?php

namespace App\Modules\Pricing\Enums;

enum ServiceBillingType: string
{
    case FIXED = 'fixed';
    case MONTHLY = 'monthly';
    case HOURLY = 'hourly';
    case CUSTOM = 'custom';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::FIXED => 'سعر ثابت (مرة واحدة)',
            self::MONTHLY => 'باقة شهرية متكررة',
            self::HOURLY => 'تسعير بالساعة',
            self::CUSTOM => 'حسب نطاق المشروع',
        };
    }

    public function unitLabelAr(): string
    {
        return match ($this) {
            self::FIXED => 'مرة واحدة',
            self::MONTHLY => 'شهرياً',
            self::HOURLY => 'للساعة',
            self::CUSTOM => 'حسب الاتفاق',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
