<?php

namespace App\Modules\Leaves\Models;

use App\Models\User;
use App\Modules\Leaves\Enums\LeaveLedgerAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeaveBalanceLedger extends Model
{
    public $timestamps = false;

    protected $table = 'leave_balance_ledgers';

    protected $fillable = [
        'leave_balance_id',
        'user_id',
        'leave_type_id',
        'year',
        'action',
        'days_delta',
        'balance_after',
        'leave_request_id',
        'reason',
        'created_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'action' => LeaveLedgerAction::class,
            'days_delta' => 'decimal:2',
            'balance_after' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    public function balance(): BelongsTo
    {
        return $this->belongsTo(LeaveBalance::class, 'leave_balance_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class, 'leave_request_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
