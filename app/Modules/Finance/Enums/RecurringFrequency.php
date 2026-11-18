<?php

namespace App\Modules\Finance\Enums;

enum RecurringFrequency: string
{
    case MONTHLY = 'monthly';
    case QUARTERLY = 'quarterly';
    case YEARLY = 'yearly';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::MONTHLY => 'شهرياً',
            self::QUARTERLY => 'ربع سنوي (كل 3 أشهر)',
            self::YEARLY => 'سنوياً',
        };
    }
}
