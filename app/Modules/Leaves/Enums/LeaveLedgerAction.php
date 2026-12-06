<?php

namespace App\Modules\Leaves\Enums;

enum LeaveLedgerAction: string
{
    case ALLOCATE = 'allocate';
    case RESERVE = 'reserve';
    case RELEASE = 'release';
    case CONSUME = 'consume';
    case REFUND = 'refund';
    case MANUAL_ADJUST = 'manual_adjust';
    case CARRY_OVER = 'carry_over';

    public function labelAr(): string
    {
        return match ($this) {
            self::ALLOCATE => 'تخصيص رصيد سنوي',
            self::RESERVE => 'حجز مؤقت لطلب',
            self::RELEASE => 'فك الحجز (رفض/إلغاء)',
            self::CONSUME => 'اعتماد وخصم فعلي',
            self::REFUND => 'استرداد رصيد لإلغاء معتمد',
            self::MANUAL_ADJUST => 'تسوية إدارية يدوية',
            self::CARRY_OVER => 'ترحيل رصيد',
        };
    }
}
