<?php

namespace App\Modules\Attendance\Models;

use App\Models\User;
use App\Modules\Attendance\Enums\FraudFlagType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceFraudFlag extends Model
{
    protected $table = 'attendance_fraud_flags';

    protected $fillable = [
        'attendance_record_id',
        'user_id',
        'flag_type',
        'severity',
        'description',
        'meta',
        'is_resolved',
        'resolved_by',
        'resolved_at',
        'resolution_note',
    ];

    protected $casts = [
        'flag_type' => FraudFlagType::class,
        'meta' => 'array',
        'is_resolved' => 'boolean',
        'resolved_at' => 'datetime',
    ];

    public function attendanceRecord(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'attendance_record_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
