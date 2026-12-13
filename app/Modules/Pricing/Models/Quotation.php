<?php

namespace App\Modules\Pricing\Models;

use App\Models\Client;
use App\Models\User;
use App\Modules\Pricing\Enums\DiscountType;
use App\Modules\Pricing\Enums\DocumentType;
use App\Modules\Pricing\Enums\QuotationStatus;
use App\Traits\Archivable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Quotation extends Model
{
    use SoftDeletes, LogsActivity, Archivable;

    protected $table = 'quotations';

    protected $fillable = [
        'quotation_number',
        'document_type',
        'status',
        'title',
        'client_id',
        'client_name',
        'client_company',
        'client_phone',
        'client_email',
        'client_address',
        'issue_date',
        'valid_until',
        'currency',
        'subtotal',
        'discount_type',
        'discount_value',
        'discount_amount',
        'tax_rate',
        'tax_amount',
        'total_amount',
        'notes',
        'terms_and_conditions',
        'converted_from_id',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'document_type' => DocumentType::class,
        'status' => QuotationStatus::class,
        'discount_type' => DiscountType::class,
        'issue_date' => 'date:Y-m-d',
        'valid_until' => 'date:Y-m-d',
        'subtotal' => 'decimal:2',
        'discount_value' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'tax_rate' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('Quotation')
            ->setDescriptionForEvent(fn (string $eventName) => "تم {$eventName} المستند المالي: {$this->quotation_number}");
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuotationItem::class, 'quotation_id')->orderBy('sort_order')->orderBy('id');
    }

    public function convertedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'converted_from_id');
    }

    public function convertedInvoices(): HasMany
    {
        return $this->hasMany(self::class, 'converted_from_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
