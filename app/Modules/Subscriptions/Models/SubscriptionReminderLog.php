<?php

namespace App\Modules\Subscriptions\Models;

use App\Modules\Subscriptions\Enums\NotificationChannel;
use App\Modules\Subscriptions\Enums\UrgencyLevel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionReminderLog extends Model
{
    protected $table = 'subscription_reminder_logs';

    protected $fillable = [
        'subscription_id',
        'target_expiry_date',
        'days_before',
        'channel',
        'recipient',
        'urgency_level',
        'status',
        'is_test',
        'error_message',
        'payload_snapshot',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'target_expiry_date' => 'date',
            'days_before' => 'integer',
            'channel' => NotificationChannel::class,
            'urgency_level' => UrgencyLevel::class,
            'is_test' => 'boolean',
            'payload_snapshot' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class, 'subscription_id');
    }

    public function scopeSentProduction(Builder $query): Builder
    {
        return $query->where('status', 'sent')->where('is_test', false);
    }

    public function scopeFailed(Builder $query): Builder
    {
        return $query->where('status', 'failed');
    }

    public function scopeAlreadyDispatched(
        Builder $query,
        int $subscriptionId,
        CarbonInterface $targetExpiryDate,
        int $daysBefore,
        NotificationChannel $channel,
        string $recipient
    ): Builder {
        return $query->sentProduction()
            ->where('subscription_id', $subscriptionId)
            ->whereDate('target_expiry_date', $targetExpiryDate->toDateString())
            ->where('days_before', $daysBefore)
            ->where('channel', $channel->value)
            ->where('recipient', $recipient);
    }
}
