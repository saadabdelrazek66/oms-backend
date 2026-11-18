<?php

namespace App\Modules\Finance\Enums;

enum AccountType: string
{
    case CASH = 'cash';
    case BANK = 'bank';
    case WALLET = 'wallet';
    case POS = 'pos';
    case OTHER = 'other';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::CASH => 'خزينة نقدية (كاش)',
            self::BANK => 'حساب بنكي',
            self::WALLET => 'محفظة إلكترونية',
            self::POS => 'نقطة بيع / بوابة دفع',
            self::OTHER => 'أخرى',
        };
    }
}
