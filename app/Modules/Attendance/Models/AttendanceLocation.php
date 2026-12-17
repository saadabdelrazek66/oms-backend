<?php

namespace App\Modules\Attendance\Models;

use App\Models\User;
use App\Services\CatalogCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class AttendanceLocation extends Model
{
    protected $table = 'attendance_locations';

    protected $fillable = [
        'name',
        'code',
        'latitude',
        'longitude',
        'radius_meters',
        'allowed_ips',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
        'radius_meters' => 'integer',
        'allowed_ips' => 'array',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => CatalogCache::bump(CatalogCache::DOMAIN_ATTENDANCE_POLICY));
        static::deleted(fn () => CatalogCache::bump(CatalogCache::DOMAIN_ATTENDANCE_POLICY));
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Retrieve all active geofenced branch locations cached under the attendance policy version.
     *
     * @return Collection<int, self>
     */
    public static function activeList(): Collection
    {
        $rows = CatalogCache::rememberVersioned(
            CatalogCache::DOMAIN_ATTENDANCE_POLICY,
            'active_locations_attrs',
            600,
            static fn (): array => self::query()
                ->where('is_active', true)
                ->orderBy('id')
                ->get()
                ->map(static fn (self $loc): array => $loc->getAttributes())
                ->all()
        );

        return self::hydrate($rows);
    }
}
