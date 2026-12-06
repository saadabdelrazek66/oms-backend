<?php

namespace App\Modules\Attendance\Enums;

enum AttendanceStatus: string
{
    case PRESENT = 'present';
    case LATE = 'late';
    case ON_LEAVE = 'on_leave';
    case HALF_DAY_LEAVE = 'half_day_leave';
    case ABSENT = 'absent';
    case INCOMPLETE = 'incomplete';

    public function labelAr(): string
    {
        return match ($this) {
            self::PRESENT => 'حاضر بالموعد',
            self::LATE => 'متأخر',
            self::ON_LEAVE => 'في إجازة معتمدة',
            self::HALF_DAY_LEAVE => 'إجازة نصف يوم',
            self::ABSENT => 'غائب',
            self::INCOMPLETE => 'لم يسجل انصراف',
        };
    }
}
