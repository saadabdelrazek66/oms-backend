<?php

namespace App\Modules\Finance\Enums;

enum TransactionStatus: string
{
    case COMPLETED = 'completed';
    case PENDING = 'pending';
    case VOIDED = 'voided';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::COMPLETED => 'مكتملة ومثبتة',
            self::PENDING => 'معلقة / تحت المعالجة',
            self::VOIDED => 'ملغاة (باطلة)',
        };
    }
}
