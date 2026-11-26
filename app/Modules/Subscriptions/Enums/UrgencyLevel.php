<?php

namespace App\Modules\Subscriptions\Enums;

use App\Modules\Subscriptions\Enums\Concerns\HasEnumHelpers;

enum UrgencyLevel: string
{
    use HasEnumHelpers;

    case NORMAL = 'normal';
    case WARNING = 'warning';
    case CRITICAL = 'critical';
    case OVERDUE = 'overdue';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::NORMAL => 'آمن',
            self::WARNING => 'تنبيه مبكر',
            self::CRITICAL => 'حرج - تجديد عاجل',
            self::OVERDUE => 'منتهي / متأخر',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::NORMAL => 'emerald',
            self::WARNING => 'amber',
            self::CRITICAL => 'orange',
            self::OVERDUE => 'rose',
        };
    }

    public static function fromDaysRemaining(int $daysRemaining): self
    {
        if ($daysRemaining < 0) {
            return self::OVERDUE;
        }
        if ($daysRemaining <= 7) {
            return self::CRITICAL;
        }
        if ($daysRemaining <= 30) {
            return self::WARNING;
        }

        return self::NORMAL;
    }
}
