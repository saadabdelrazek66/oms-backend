<?php

namespace App\Modules\Subscriptions\Enums;

use App\Modules\Subscriptions\Enums\Concerns\HasEnumHelpers;

enum SubscriptionCategory: string
{
    use HasEnumHelpers;

    case DOMAIN = 'domain';
    case HOSTING = 'hosting';
    case SSL = 'ssl';
    case SAAS = 'saas';
    case MARKETING_TOOL = 'marketing_tool';
    case SERVER = 'server';
    case EMAIL_SERVICE = 'email_service';
    case OTHER = 'other';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::DOMAIN => 'نطاقات (Domains)',
            self::HOSTING => 'استضافة مواقع (Hosting)',
            self::SSL => 'شهادات أمان (SSL)',
            self::SAAS => 'أدوات وبرمجيات (SaaS)',
            self::MARKETING_TOOL => 'أدوات تسويق وإعلانات',
            self::SERVER => 'خوادم وسيرفرات (VPS / Cloud)',
            self::EMAIL_SERVICE => 'خدمات البريد الإلكتروني',
            self::OTHER => 'اشتراكات أخرى',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::DOMAIN => '🌐',
            self::HOSTING => '🏠',
            self::SSL => '🔒',
            self::SAAS => '🧩',
            self::MARKETING_TOOL => '📣',
            self::SERVER => '🖥️',
            self::EMAIL_SERVICE => '📧',
            self::OTHER => '📦',
        };
    }
}
