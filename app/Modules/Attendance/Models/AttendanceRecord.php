<?php

namespace App\Modules\Attendance\Models;

use App\Models\User;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\RegularizationStatus;
use App\Modules\Leaves\Models\LeaveRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceRecord extends Model
{
    protected $table = 'attendance_records';

    protected $fillable = [
        'user_id',
        'work_date',
        'work_type_snapshot',
        'expected_start_time',
        'expected_end_time',
        'check_in_at',
        'check_out_at',
        'device_id',
        'check_in_ip',
        'check_out_ip',
        'check_in_lat',
        'check_in_lng',
        'gps_accuracy_meters',
        'distance_from_office_meters',
        'verification_method',
        'webauthn_verified',
        'last_heartbeat_at',
        'last_activity_at',
        'last_verified_work_at',
        'active_minutes',
        'idle_minutes',
        'break_minutes',
        'worked_minutes',
        'late_minutes',
        'verification_score',
        'status',
        'leave_request_id',
        'resolution_type',
        'resolution_notes',
        'resolved_by',
        'resolved_at',
        'auto_closed_at',
        'regularization_status',
        'requested_check_out_at',
        'regularization_reason',
        'regularization_submitted_at',
    ];

    protected $casts = [
        'work_date' => 'date:Y-m-d',
        'check_in_at' => 'datetime',
        'check_out_at' => 'datetime',
        'check_in_lat' => 'float',
        'check_in_lng' => 'float',
        'gps_accuracy_meters' => 'integer',
        'distance_from_office_meters' => 'integer',
        'webauthn_verified' => 'boolean',
        'last_heartbeat_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'last_verified_work_at' => 'datetime',
        'active_minutes' => 'integer',
        'idle_minutes' => 'integer',
        'break_minutes' => 'integer',
        'worked_minutes' => 'integer',
        'late_minutes' => 'integer',
        'verification_score' => 'integer',
        'status' => AttendanceStatus::class,
        'resolved_at' => 'datetime',
        'auto_closed_at' => 'datetime',
        'regularization_status' => RegularizationStatus::class,
        'requested_check_out_at' => 'datetime',
        'regularization_submitted_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(AttendanceDevice::class, 'device_id');
    }

    public function leaveRequest(): BelongsTo
    {
        return $this->belongsTo(LeaveRequest::class, 'leave_request_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function breaks(): HasMany
    {
        return $this->hasMany(AttendanceBreak::class, 'attendance_record_id');
    }

    public function presenceChecks(): HasMany
    {
        return $this->hasMany(AttendancePresenceCheck::class, 'attendance_record_id');
    }

    public function fraudFlags(): HasMany
    {
        return $this->hasMany(AttendanceFraudFlag::class, 'attendance_record_id');
    }
}
