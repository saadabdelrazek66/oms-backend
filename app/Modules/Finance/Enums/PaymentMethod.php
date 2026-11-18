<?php

namespace App\Modules\Finance\Enums;

enum PaymentMethod: string
{
    case CASH = 'cash';
    case BANK_TRANSFER = 'bank_transfer';
    case INSTAPAY = 'instapay';
    case VODAFONE_CASH = 'vodafone_cash';
    case CREDIT_CARD = 'credit_card';
    case CHEQUE = 'cheque';
    case OTHER = 'other';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::CASH => 'نقداً (كاش)',
            self::BANK_TRANSFER => 'تحويل بنكي',
            self::INSTAPAY => 'إنستاباي (InstaPay)',
            self::VODAFONE_CASH => 'محفظة إلكترونية (فودافون كاش)',
            self::CREDIT_CARD => 'بطاقة ائتمان / فيزا',
            self::CHEQUE => 'شيك مصرفي',
            self::OTHER => 'أخرى',
        };
    }
}
