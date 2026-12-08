<?php

namespace App\Modules\Performance\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PerformanceMonthlySnapshot extends Model
{
    protected $table = 'performance_monthly_snapshots';

    protected $fillable = [
        'user_id',
        'month',
        'net_points',
        'earned_points',
        'deducted_points',
        'waived_points',
        'entries_count',
        'on_time_count',
        'late_count',
        'on_time_rate',
        'displaced_protected_count',
        'lifetime_points',
        'rank',
        'tier_key',
        'tier_label',
        'is_locked',
        'closed_by',
        'closed_at',
        'notes',
    ];

    protected $casts = [
        'net_points' => 'integer',
        'earned_points' => 'integer',
        'deducted_points' => 'integer',
        'waived_points' => 'integer',
        'entries_count' => 'integer',
        'on_time_count' => 'integer',
        'late_count' => 'integer',
        'on_time_rate' => 'integer',
        'displaced_protected_count' => 'integer',
        'lifetime_points' => 'integer',
        'rank' => 'integer',
        'is_locked' => 'boolean',
        'closed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
