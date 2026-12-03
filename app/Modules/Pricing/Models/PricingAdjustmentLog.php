<?php

namespace App\Modules\Pricing\Models;

use App\Models\User;
use App\Modules\Pricing\Enums\PriceAdjustmentType;
use App\Modules\Pricing\Enums\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PricingAdjustmentLog extends Model
{
    protected $table = 'pricing_adjustment_logs';

    protected $fillable = [
        'adjustment_type',
        'adjustment_value',
        'rounding_mode',
        'scope_type',
        'category_id',
        'affected_count',
        'reason',
        'changes_snapshot',
        'created_by',
    ];

    protected $casts = [
        'adjustment_type' => PriceAdjustmentType::class,
        'adjustment_value' => 'decimal:2',
        'rounding_mode' => RoundingMode::class,
        'affected_count' => 'integer',
        'changes_snapshot' => 'array',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(PricingCategory::class, 'category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
