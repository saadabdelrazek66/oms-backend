<?php

namespace App\Modules\Subscriptions\Enums;

use App\Modules\Subscriptions\Enums\Concerns\HasEnumHelpers;

enum BillingCycle: string
{
    use HasEnumHelpers;

    case MONTHLY = 'monthly';
    case QUARTERLY = 'quarterly';
    case SEMI_ANNUAL = 'semi_annual';
    case ANNUAL = 'annual';
    case BIENNIAL = 'biennial';
    case CUSTOM_DAYS = 'custom_days';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::MONTHLY => 'شهري',
            self::QUARTERLY => 'ربع سنوي (كل 3 أشهر)',
            self::SEMI_ANNUAL => 'نصف سنوي (كل 6 أشهر)',
            self::ANNUAL => 'سنوي',
            self::BIENNIAL => 'كل سنتين',
            self::CUSTOM_DAYS => 'مخصص (عدد أيام محدد)',
        };
    }

    public function monthsCount(): ?int
    {
        return match ($this) {
            self::MONTHLY => 1,
            self::QUARTERLY => 3,
            self::SEMI_ANNUAL => 6,
            self::ANNUAL => 12,
            self::BIENNIAL => 24,
            self::CUSTOM_DAYS => null,
        };
    }

    public function approximateDays(): int
    {
        return match ($this) {
            self::MONTHLY => 30,
            self::QUARTERLY => 90,
            self::SEMI_ANNUAL => 180,
            self::ANNUAL => 365,
            self::BIENNIAL => 730,
            self::CUSTOM_DAYS => 30,
        };
    }
}
