<?php

namespace App\Modules\Attendance\Models;

use App\Models\User;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendancePresenceCheck extends Model
{
    protected $table = 'attendance_presence_checks';

    protected $fillable = [
        'attendance_record_id',
        'user_id',
        'challenge_code',
        'dispatched_at',
        'expires_at',
        'responded_at',
        'webauthn_verified',
        'response_ip',
        'status',
    ];

    protected $casts = [
        'dispatched_at' => 'datetime',
        'expires_at' => 'datetime',
        'responded_at' => 'datetime',
        'webauthn_verified' => 'boolean',
        'status' => PresenceCheckStatus::class,
    ];

    public function attendanceRecord(): BelongsTo
    {
        return $this->belongsTo(AttendanceRecord::class, 'attendance_record_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
