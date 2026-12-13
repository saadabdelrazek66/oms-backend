<?php

namespace App\Modules\Pricing\Models;

use App\Models\User;
use App\Modules\Pricing\Enums\ServiceBillingType;
use App\Traits\Archivable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class PricingService extends Model
{
    use SoftDeletes, LogsActivity, Archivable {
        scopeActive as scopeArchivableActive;
    }

    protected $table = 'pricing_services';

    protected $fillable = [
        'category_id',
        'code',
        'name',
        'summary',
        'deliverables',
        'billing_type',
        'unit_price',
        'currency',
        'is_active',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'deliverables' => 'array',
        'billing_type' => ServiceBillingType::class,
        'unit_price' => 'decimal:2',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('PricingService')
            ->setDescriptionForEvent(fn (string $eventName) => "تم {$eventName} خدمة التسعير: {$this->name}");
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(PricingCategory::class, 'category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function quotationItems(): HasMany
    {
        return $this->hasMany(QuotationItem::class, 'pricing_service_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $this->scopeUnarchived($query)->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('name');
    }
}
