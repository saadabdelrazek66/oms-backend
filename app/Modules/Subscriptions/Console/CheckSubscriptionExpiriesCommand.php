<?php

namespace App\Modules\Subscriptions\Console;

use App\Modules\Subscriptions\Services\SubscriptionReminderEvaluatorService;
use Illuminate\Console\Command;

class CheckSubscriptionExpiriesCommand extends Command
{
    protected $signature = 'subscriptions:check-expiries
                            {--dry-run : فحص الاشتراكات المستحقة وعرضها دون إرسال فعلي}
                            {--queue : إرسال التنبيهات عبر طابور المهام (Queue)}';

    protected $description = 'فحص مواعيد انتهاء اشتراكات الشركة وإرسال التنبيهات الاستباقية عبر البريد والمتصفح والنظام';

    public function handle(SubscriptionReminderEvaluatorService $evaluator): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $useQueue = (bool) $this->option('queue');

        $this->info($dryRun
            ? '🔍 [Dry-Run] جارٍ فحص مواعيد انتهاء الاشتراكات دون إرسال فعلي...'
            : '🚀 جارٍ فحص مواعيد انتهاء الاشتراكات وإرسال التنبيهات المستحقة...');

        $report = $evaluator->evaluateAll($dryRun, $useQueue);

        $this->line("• إجمالي الاشتراكات المفحوصة: {$report['checked_count']}");
        $this->line("• حالات تم تحديثها: {$report['status_updated_count']}");

        if ($dryRun) {
            $count = count($report['items']);
            $this->line("• اشتراكات تستحق التنبيه الآن: {$count}");
        } else {
            $this->line("• تنبيهات تم إرسالها: {$report['dispatched_count']}");
            $this->line("• مهام أضيفت للـ Queue: {$report['queued_count']}");
            $this->line("• تنبيهات متخطاة (مرسلة مسبقاً): {$report['skipped_count']}");
        }

        if (!empty($report['items'])) {
            $rows = array_map(static function (array $item) {
                return [
                    $item['subscription_id'],
                    $item['name'],
                    $item['days_remaining'],
                    $item['matched_offset'],
                    $item['action'],
                ];
            }, $report['items']);

            $this->table(
                ['ID', 'الاشتراك', 'الأيام المتبقية', 'المرحلة', 'الإجراء'],
                $rows
            );
        }

        return self::SUCCESS;
    }
}
