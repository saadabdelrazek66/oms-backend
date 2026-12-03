<?php

namespace App\Modules\Pricing\Enums;

enum QuotationStatus: string
{
    case DRAFT = 'draft';
    case SENT = 'sent';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case INVOICED = 'invoiced';
    case CANCELLED = 'cancelled';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::DRAFT => 'مسودة',
            self::SENT => 'مُرسل للعميل',
            self::APPROVED => 'معتمد من العميل',
            self::REJECTED => 'مرفوض',
            self::INVOICED => 'محوّل لفاتورة',
            self::CANCELLED => 'ملغي',
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
