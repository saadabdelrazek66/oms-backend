<?php

namespace App\Modules\Leaves\Enums;

enum LeaveDeductionSource: string
{
    case INDEPENDENT = 'independent';
    case FROM_ANNUAL = 'from_annual';
    case UNPAID = 'unpaid';

    public function labelAr(): string
    {
        return match ($this) {
            self::INDEPENDENT => 'رصيد مستقل',
            self::FROM_ANNUAL => 'يُخصم من الرصيد السنوي',
            self::UNPAID => 'بدون أجر (يؤثر على الراتب)',
        };
    }
}
