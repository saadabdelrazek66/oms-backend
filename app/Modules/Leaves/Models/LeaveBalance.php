<?php

namespace App\Modules\Leaves\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeaveBalance extends Model
{
    protected $table = 'leave_balances';

    protected $fillable = [
        'user_id',
        'leave_type_id',
        'year',
        'allocated_days',
        'carried_over_days',
        'adjusted_days',
        'pending_days',
        'used_days',
    ];

    protected $appends = [
        'total_entitlement',
        'available_days',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'allocated_days' => 'decimal:2',
            'carried_over_days' => 'decimal:2',
            'adjusted_days' => 'decimal:2',
            'pending_days' => 'decimal:2',
            'used_days' => 'decimal:2',
        ];
    }

    public function getTotalEntitlementAttribute(): string
    {
        $alloc = number_format((float) $this->allocated_days, 2, '.', '');
        $carry = number_format((float) $this->carried_over_days, 2, '.', '');
        $adj = number_format((float) $this->adjusted_days, 2, '.', '');

        return bcadd(bcadd($alloc, $carry, 2), $adj, 2);
    }

    public function getAvailableDaysAttribute(): string
    {
        $total = $this->getTotalEntitlementAttribute();
        $used = number_format((float) $this->used_days, 2, '.', '');
        $pending = number_format((float) $this->pending_days, 2, '.', '');

        return bcsub($total, bcadd($used, $pending, 2), 2);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(LeaveType::class, 'leave_type_id');
    }

    public function ledgers(): HasMany
    {
        return $this->hasMany(LeaveBalanceLedger::class, 'leave_balance_id');
    }
}
