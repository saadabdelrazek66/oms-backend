<?php

namespace App\Modules\Attendance\Models;

use App\Models\User;
use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Services\CatalogCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendancePolicy extends Model
{
    protected $table = 'attendance_policies';

    protected $fillable = [
        'office_name',
        'office_latitude',
        'office_longitude',
        'office_radius_meters',
        'max_gps_accuracy_meters',
        'allowed_office_ips',
        'onsite_verification_mode',
        'grace_minutes',
        'require_device_binding',
        'auto_approve_first_device',
        'require_webauthn_for_remote',
        'heartbeat_interval_seconds',
        'idle_threshold_minutes',
        'remote_presence_checks_enabled',
        'remote_presence_checks_count',
        'presence_check_timeout_minutes',
        'auto_close_incomplete_after_hours',
        'monthly_forgot_checkout_allowance',
        'checkout_reminder_enabled',
        'checkout_reminder_delay_minutes',
        'updated_by',
    ];

    protected $casts = [
        'office_latitude' => 'float',
        'office_longitude' => 'float',
        'office_radius_meters' => 'integer',
        'max_gps_accuracy_meters' => 'integer',
        'allowed_office_ips' => 'array',
        'onsite_verification_mode' => OnsiteVerificationMode::class,
        'grace_minutes' => 'integer',
        'require_device_binding' => 'boolean',
        'auto_approve_first_device' => 'boolean',
        'require_webauthn_for_remote' => 'boolean',
        'heartbeat_interval_seconds' => 'integer',
        'idle_threshold_minutes' => 'integer',
        'remote_presence_checks_enabled' => 'boolean',
        'remote_presence_checks_count' => 'integer',
        'presence_check_timeout_minutes' => 'integer',
        'auto_close_incomplete_after_hours' => 'integer',
        'monthly_forgot_checkout_allowance' => 'integer',
        'checkout_reminder_enabled' => 'boolean',
        'checkout_reminder_delay_minutes' => 'integer',
    ];

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    protected static function booted(): void
    {
        static::saved(fn () => CatalogCache::bump(CatalogCache::DOMAIN_ATTENDANCE_POLICY));
        static::deleted(fn () => CatalogCache::bump(CatalogCache::DOMAIN_ATTENDANCE_POLICY));
    }

    /**
     * Retrieve the singleton attendance policy row, creating it with defaults if missing.
     */
    public static function current(): self
{
    $attributes = CatalogCache::rememberVersioned(
        CatalogCache::DOMAIN_ATTENDANCE_POLICY,
        'current_attrs',
        600,
        function (): array {
            $policy = self::query()->orderBy('id')->first();

            if (! $policy) {
                $policy = self::query()->create(array_merge(
                    ['allowed_office_ips' => []],
                    config('attendance.defaults', [])
                ));
            }

            return $policy->getAttributes();
        }
    );

    return (new self())->newFromBuilder($attributes);
}
}
