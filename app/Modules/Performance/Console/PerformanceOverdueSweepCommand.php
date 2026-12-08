<?php

namespace App\Modules\Performance\Console;

use App\Modules\Performance\Services\PerformanceSweepService;
use Illuminate\Console\Command;

class PerformanceOverdueSweepCommand extends Command
{
    protected $signature = 'performance:sweep-overdue {--limit=200 : Max open overdue items to inspect per source}';

    protected $description = 'فحص المهام والمنشورات المتأخرة المفتوحة مع مراعاة مواعيد التشفيت والإجازات.';

    public function handle(PerformanceSweepService $sweepService): int
    {
        $limit = max(10, min(1000, (int) $this->option('limit')));
        $result = $sweepService->sweepOverdueItems($limit);

        $this->info(
            "Overdue sweep finished | checked: {$result['checked']}, recorded: {$result['recorded']}, protected_or_reversed: {$result['protected_or_reversed']}"
        );

        return self::SUCCESS;
    }
}
