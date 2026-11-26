<?php

namespace App\Modules\Subscriptions\Contracts;

use App\Modules\Subscriptions\Enums\NotificationChannel;
use Illuminate\Database\Eloquent\Model;

interface SubscriptionReminderChannelInterface
{
    /**
     * The notification channel handled by this dispatcher.
     */
    public function channel(): NotificationChannel;

    /**
     * Dispatch a reminder through this channel and return per-recipient delivery outcomes.
     *
     * @param Model $subscription The subscription Eloquent model
     * @param array<string, mixed> $context Reminder metadata (days_before, target_expiry_date, urgency, is_test, etc.)
     * @param array<string, mixed> $recipients Resolved recipients (users, emails)
     * @return array<int, array{recipient: string, status: string, error: ?string}>
     */
    public function send(Model $subscription, array $context, array $recipients): array;
}
