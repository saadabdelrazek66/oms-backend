<?php

namespace App\Modules\Finance\Enums;

enum RevenueNature: string
{
    case RETAINER = 'recurring_retainer';
    case PROJECT_MILESTONE = 'project_milestone';
    case CONSULTATION = 'consultation';
    case OTHER = 'other';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::RETAINER => 'عقد شهري مستمر (Retainer)',
            self::PROJECT_MILESTONE => 'دفعة مشروع محدد (Project Milestone)',
            self::CONSULTATION => 'استشارة / خدمة إضافية',
            self::OTHER => 'أخرى',
        };
    }
}
