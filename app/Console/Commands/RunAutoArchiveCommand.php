<?php

namespace App\Console\Commands;

use App\Modules\Archive\Services\AutoArchiveService;
use Illuminate\Console\Command;

class RunAutoArchiveCommand extends Command
{
    protected $signature = 'archive:run-auto
                            {--dry-run : معاينة العناصر المؤهلة للأرشفة دون تنفيذ فعلي}
                            {--force : تشغيل الأرشفة التلقائية حتى لو كانت معطلة في الإعدادات}';

    protected $description = 'فحص وأرشفة المشاريع وخطط المحتوى والمنشورات والمهام السريعة التي تجاوزت مهلة الأرشفة التلقائية';

    public function handle(AutoArchiveService $autoArchiveService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        $result = $autoArchiveService->run($dryRun, $force);

        if ($result['skipped']) {
            $this->warn('الأرشفة التلقائية معطلة حالياً في إعدادات النظام (استخدم --force لتجاوز هذا الإعداد).');
            return self::SUCCESS;
        }

        $modeLabel = $dryRun ? 'معاينة (Dry Run)' : 'تنفيذ فعلي';
        $ruleLabel = $result['require_completed'] ? 'المكتملة/المسلّمة فقط' : 'جميع المنتهية زمنياً';

        $this->info("وضع التشغيل: {$modeLabel} | القاعدة: {$ruleLabel}");
        $this->table(
            ['الوحدة', 'العدد المؤهل/المؤرشف'],
            [
                ['المشاريع (projects)', $result['counts']['projects'] ?? 0],
                ['خطط المحتوى (content_plans)', $result['counts']['content_plans'] ?? 0],
                ['جداول المنشورات (plan_posts)', $result['counts']['plan_posts'] ?? 0],
                ['المهام السريعة (quick_tasks)', $result['counts']['quick_tasks'] ?? 0],
                ['الإجمالي', $result['total']],
                ['توزيعات الساعات المستقبلية المنظفة', $result['cleaned_allocations']],
            ]
        );

        return self::SUCCESS;
    }
}
