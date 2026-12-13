<?php

namespace App\Modules\Attendance\Console;

use App\Modules\Attendance\Services\AttendanceMaintenanceService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class AttendanceSweepCommand extends Command
{
    protected $signature = 'attendance:sweep {--date= : Optional target date (Y-m-d) for absence sweep; defaults to yesterday} {--close-only : Only close overdue incomplete shifts without running the daily absence sweep}';

    protected $description = 'إغلاق الشيفتات المفتوحة المتجاوزة للحد الزمني وتسجيل حالات الغياب والإجازات تلقائياً.';

    public function handle(AttendanceMaintenanceService $maintenanceService): int
    {
        $closed = $maintenanceService->closeIncompleteShifts();
        $this->info("Closed incomplete shifts: {$closed['closed_count']}");

        if ($this->option('close-only')) {
            return self::SUCCESS;
        }

        $targetDate = $this->option('date') ? Carbon::parse((string) $this->option('date')) : now()->subDay();
        $absences = $maintenanceService->markAbsencesForDate($targetDate);

        $this->info("Date {$absences['work_date']} | absent: {$absences['marked_absent']}, on_leave: {$absences['marked_on_leave']}, skipped: {$absences['skipped']}");

        return self::SUCCESS;
    }
}
