<?php

namespace App\Modules\Subscriptions\Enums;

use App\Modules\Subscriptions\Enums\Concerns\HasEnumHelpers;

enum SubscriptionStatus: string
{
    use HasEnumHelpers;

    case ACTIVE = 'active';
    case EXPIRING_SOON = 'expiring_soon';
    case EXPIRED = 'expired';
    case PAUSED = 'paused';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::ACTIVE => 'نشط',
            self::EXPIRING_SOON => 'ينتهي قريباً',
            self::EXPIRED => 'منتهي الصلاحية',
            self::PAUSED => 'موقوف مؤقتاً',
            self::CANCELLED => 'ملغي',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::ACTIVE => 'emerald',
            self::EXPIRING_SOON => 'amber',
            self::EXPIRED => 'rose',
            self::PAUSED => 'slate',
            self::CANCELLED => 'zinc',
        };
    }
}
