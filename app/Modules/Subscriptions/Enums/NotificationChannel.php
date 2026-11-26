<?php

namespace App\Modules\Subscriptions\Enums;

use App\Modules\Subscriptions\Enums\Concerns\HasEnumHelpers;

enum NotificationChannel: string
{
    use HasEnumHelpers;

    case EMAIL = 'email';
    case BROWSER = 'browser';
    case SYSTEM = 'system';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::EMAIL => 'البريد الإلكتروني',
            self::BROWSER => 'إشعارات المتصفح',
            self::SYSTEM => 'إشعارات النظام الداخلية',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::EMAIL => '📧',
            self::BROWSER => '🔔',
            self::SYSTEM => '💬',
        };
    }
}
