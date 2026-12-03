<?php

namespace App\Modules\Pricing\Enums;

enum DocumentType: string
{
    case QUOTATION = 'quotation';
    case INVOICE = 'invoice';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::QUOTATION => 'عرض سعر رسمي',
            self::INVOICE => 'فاتورة مطالبة رسمية',
        };
    }

    public function labelEn(): string
    {
        return match ($this) {
            self::QUOTATION => 'OFFICIAL QUOTATION',
            self::INVOICE => 'OFFICIAL INVOICE',
        };
    }

    public function prefix(): string
    {
        return match ($this) {
            self::QUOTATION => 'QT',
            self::INVOICE => 'INV',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
