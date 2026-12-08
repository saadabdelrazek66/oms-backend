<?php

namespace App\Modules\Performance\Enums;

enum PointEntryStatus: string
{
    case APPLIED = 'applied';
    case WAIVED = 'waived';
    case REVERSED = 'reversed';

    public function labelAr(): string
    {
        return match ($this) {
            self::APPLIED => 'معتمد',
            self::WAIVED => 'معفى بقرار إداري',
            self::REVERSED => 'ملغي / معكوس',
        };
    }
}
