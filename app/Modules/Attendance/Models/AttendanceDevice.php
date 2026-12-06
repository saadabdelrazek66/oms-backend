<?php

namespace App\Modules\Attendance\Models;

use App\Models\User;
use App\Modules\Attendance\Enums\DeviceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceDevice extends Model
{
    protected $table = 'attendance_devices';

    protected $fillable = [
        'user_id',
        'device_fingerprint',
        'device_label',
        'user_agent',
        'platform',
        'webauthn_credential_id',
        'webauthn_public_key',
        'status',
        'approved_by',
        'approved_at',
        'last_used_at',
        'last_ip',
    ];

    protected $casts = [
        'status' => DeviceStatus::class,
        'approved_at' => 'datetime',
        'last_used_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class, 'device_id');
    }
}
