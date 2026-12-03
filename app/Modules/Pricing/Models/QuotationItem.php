<?php

namespace App\Modules\Pricing\Models;

use App\Modules\Pricing\Enums\ServiceBillingType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuotationItem extends Model
{
    protected $table = 'quotation_items';

    protected $fillable = [
        'quotation_id',
        'pricing_service_id',
        'service_name',
        'service_code',
        'billing_type',
        'description',
        'deliverables',
        'quantity',
        'unit_price',
        'line_total',
        'sort_order',
    ];

    protected $casts = [
        'billing_type' => ServiceBillingType::class,
        'deliverables' => 'array',
        'quantity' => 'decimal:2',
        'unit_price' => 'decimal:2',
        'line_total' => 'decimal:2',
        'sort_order' => 'integer',
    ];

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class, 'quotation_id');
    }

    public function pricingService(): BelongsTo
    {
        return $this->belongsTo(PricingService::class, 'pricing_service_id');
    }
}
