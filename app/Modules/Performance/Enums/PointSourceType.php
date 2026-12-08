<?php

namespace App\Modules\Performance\Enums;

enum PointSourceType: string
{
    case PLAN_POST = 'plan_post';
    case TASK = 'task';
    case QUICK_TASK = 'quick_task';
    case CONTENT_PLAN = 'content_plan';
    case MANUAL = 'manual';

    public function labelAr(): string
    {
        return match ($this) {
            self::PLAN_POST => 'منشور خطة محتوى',
            self::TASK => 'مهمة مشروع',
            self::QUICK_TASK => 'مهمة سريعة',
            self::CONTENT_PLAN => 'خطة محتوى',
            self::MANUAL => 'تقييم إداري يدوي',
        };
    }
}
