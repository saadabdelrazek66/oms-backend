<?php

namespace App\Modules\Subscriptions\Models;

use App\Models\User;
use App\Modules\Subscriptions\Enums\BillingCycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class SubscriptionRenewal extends Model
{
    use LogsActivity;

    protected $table = 'subscription_renewals';

    protected $fillable = [
        'subscription_id',
        'previous_expiry_date',
        'new_expiry_date',
        'amount_paid',
        'currency',
        'billing_cycle',
        'invoice_reference',
        'renewed_by',
        'renewed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'previous_expiry_date' => 'date',
            'new_expiry_date' => 'date',
            'amount_paid' => 'decimal:2',
            'billing_cycle' => BillingCycle::class,
            'renewed_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('SubscriptionRenewals')
            ->setDescriptionForEvent(fn(string $eventName) => "تم {$eventName} تجديد اشتراك رقم {$this->subscription_id}");
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'subscription_id');
    }

    public function renewedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'renewed_by');
    }
}
