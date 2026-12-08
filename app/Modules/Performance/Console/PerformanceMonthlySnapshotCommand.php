<?php

namespace App\Modules\Performance\Console;

use App\Modules\Performance\Services\PerformanceSweepService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class PerformanceMonthlySnapshotCommand extends Command
{
    protected $signature = 'performance:snapshot-month
        {--month= : Target YYYY-MM month (defaults to previous month when --lock is used, otherwise current month)}
        {--lock : Lock generated snapshots against automatic updates}';

    protected $description = 'توليد وحفظ لقطة التقييم الشهرية لنقاط الفريق.';

    public function handle(PerformanceSweepService $sweepService): int
    {
        $lock = (bool) $this->option('lock');
        $monthOption = $this->option('month');
        $month = $monthOption
            ? (string) $monthOption
            : ($lock ? Carbon::today()->subMonthNoOverflow()->format('Y-m') : Carbon::today()->format('Y-m'));

        $result = $sweepService->generateMonthlySnapshots($month, null, $lock);

        $this->info(
            "Snapshot [{$result['month']}] | saved: {$result['created_or_updated']}, skipped_locked: {$result['skipped_locked']}, locked: " . ($result['locked'] ? 'yes' : 'no')
        );

        return self::SUCCESS;
    }
}
