<?php

namespace App\Modules\Pricing\Enums;

enum RoundingMode: string
{
    case NONE = 'none';
    case NEAREST_10 = 'nearest_10';
    case NEAREST_50 = 'nearest_50';
    case NEAREST_100 = 'nearest_100';

    public function label(): string
    {
        return $this->labelAr();
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::NONE => 'بدون تقريب (دقة عشرية)',
            self::NEAREST_10 => 'تقريب لأقرب 10',
            self::NEAREST_50 => 'تقريب لأقرب 50',
            self::NEAREST_100 => 'تقريب لأقرب 100',
        };
    }

    public function step(): int
    {
        return match ($this) {
            self::NONE => 0,
            self::NEAREST_10 => 10,
            self::NEAREST_50 => 50,
            self::NEAREST_100 => 100,
        };
    }

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
