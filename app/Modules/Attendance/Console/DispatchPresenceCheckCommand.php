<?php

namespace App\Modules\Attendance\Console;

use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendancePresenceService;
use Illuminate\Console\Command;

class DispatchPresenceCheckCommand extends Command
{
    protected $signature = 'attendance:dispatch-presence {user_id? : Optional user ID (defaults to latest active shift today)} {--force : Issue a new check even if one is already pending}';

    protected $description = 'إرسال تحقق تواجد عشوائي فوري لجلسة عمل مفتوحة اليوم لاختبار التنبيه محلياً.';

    public function handle(AttendancePresenceService $presenceService): int
    {
        $query = AttendanceRecord::query()
            ->whereDate('work_date', today())
            ->whereNotNull('check_in_at')
            ->whereNull('check_out_at')
            ->latest('id');

        if ($userId = $this->argument('user_id')) {
            $query->where('user_id', (int) $userId);
        }

        $record = $query->first();
        if (!$record) {
            $this->error('لا توجد جلسة عمل مفتوحة اليوم' . ($userId ? " للموظف رقم {$userId}." : '.'));
            return self::FAILURE;
        }

        $existing = $record->presenceChecks()
            ->where('status', PresenceCheckStatus::PENDING->value)
            ->where('expires_at', '>=', now())
            ->latest('dispatched_at')
            ->first();

        if ($existing && !$this->option('force')) {
            $this->info("Active pending Check #{$existing->id} already exists for user_id={$record->user_id} | code={$existing->challenge_code} | expires={$existing->expires_at}");
            $this->line('Use --force to dispatch a fresh check.');
            return self::SUCCESS;
        }

        $check = $presenceService->dispatchPresenceCheck($record, AttendancePolicy::current());

        $this->info("Dispatched Check #{$check->id} for user_id={$record->user_id} | code={$check->challenge_code} | expires={$check->expires_at}");
        return self::SUCCESS;
    }
}
