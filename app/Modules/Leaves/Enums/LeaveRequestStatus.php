<?php

namespace App\Modules\Leaves\Enums;

enum LeaveRequestStatus: string
{
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case CANCELLED = 'cancelled';

    public function labelAr(): string
    {
        return match ($this) {
            self::PENDING => 'قيد المراجعة',
            self::APPROVED => 'معتمدة',
            self::REJECTED => 'مرفوضة',
            self::CANCELLED => 'ملغاة',
        };
    }

    public function holdsBalance(): bool
    {
        return $this === self::PENDING || $this === self::APPROVED;
    }
}
