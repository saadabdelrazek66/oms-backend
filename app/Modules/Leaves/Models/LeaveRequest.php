<?php

namespace App\Modules\Leaves\Models;

use App\Models\User;
use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class LeaveRequest extends Model
{
    use LogsActivity, SoftDeletes;

    protected $table = 'leave_requests';

    protected $fillable = [
        'request_number',
        'user_id',
        'leave_type_id',
        'start_date',
        'end_date',
        'is_half_day',
        'half_day_period',
        'working_days_count',
        'calendar_days_count',
        'effective_weekend_days',
        'excluded_days_snapshot',
        'status',
        'reason',
        'attachment_path',
        'notice_override',
        'reviewed_by',
        'reviewed_at',
        'rejection_reason',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'is_half_day' => 'boolean',
            'half_day_period' => HalfDayPeriod::class,
            'working_days_count' => 'decimal:2',
            'calendar_days_count' => 'integer',
            'effective_weekend_days' => 'array',
            'excluded_days_snapshot' => 'array',
            'status' => LeaveRequestStatus::class,
            'notice_override' => 'boolean',
            'reviewed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['status', 'start_date', 'end_date', 'working_days_count', 'rejection_reason', 'cancellation_reason'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('LeaveRequest')
            ->setDescriptionForEvent(fn (string $eventName) => "تم {$eventName} طلب إجازة رقم {$this->request_number}");
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
