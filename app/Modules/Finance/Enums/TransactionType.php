<?php

namespace App\Modules\Finance\Enums;

enum TransactionType: string
{
    case INCOME = 'income';
    case EXPENSE = 'expense';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::INCOME => 'إيراد / مقبوضات',
            self::EXPENSE => 'مصروف / مدفوعات',
        };
    }
}
