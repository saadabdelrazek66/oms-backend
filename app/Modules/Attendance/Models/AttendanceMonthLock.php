<?php

namespace App\Modules\Attendance\Models;

use App\Models\User;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialTransaction;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class AttendanceMonthLock extends Model
{
    protected $table = 'attendance_month_locks';

    protected $fillable = [
        'month',
        'locked_by',
        'locked_at',
        'notes',
        'unlock_reason',
        'summary_snapshot',
    ];

    protected $casts = [
        'locked_at' => 'datetime',
        'summary_snapshot' => 'array',
    ];

    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public static function findActiveForMonth(string $month): ?self
    {
        if (!Schema::hasTable('attendance_month_locks')) {
            return null;
        }

        return self::query()
            ->where('month', $month)
            ->whereNotNull('locked_at')
            ->first();
    }

    public static function isSalaryPaidForMonth(int $userId, string $month): bool
    {
        if (!Schema::hasTable('financial_transactions')) {
            return false;
        }

        return FinancialTransaction::query()
            ->where('entity_type', User::class)
            ->where('entity_id', $userId)
            ->where('salary_month', $month)
            ->where('type', TransactionType::EXPENSE->value)
            ->where('status', '!=', TransactionStatus::VOIDED->value)
            ->exists();
    }

    public static function assertUnlockedForDate(CarbonInterface|string $workDate, ?int $userId = null): void
    {
        $month = $workDate instanceof CarbonInterface
            ? $workDate->format('Y-m')
            : Carbon::parse((string) $workDate)->format('Y-m');

        if (self::findActiveForMonth($month)) {
            throw ValidationException::withMessages([
                'month_lock' => ["تم إقفال شهر ({$month}) مالياً لاعتماد الرواتب ولا يمكن تعديل سجلات الحضور فيه."],
            ]);
        }

        if ($userId !== null && self::isSalaryPaidForMonth($userId, $month)) {
            throw ValidationException::withMessages([
                'month_lock' => ["تم صرف راتب شهر ({$month}) لهذا الموظف بالفعل، ولا يمكن تعديل سجل الحضور بعد الصرف."],
            ]);
        }
    }
}
