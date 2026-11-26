<?php

namespace App\Modules\Subscriptions\Services\Channels;

use App\Modules\Subscriptions\Contracts\SubscriptionReminderChannelInterface;
use App\Modules\Subscriptions\Enums\NotificationChannel;
use App\Modules\Subscriptions\Mail\SubscriptionExpiryMail;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class EmailReminderChannel implements SubscriptionReminderChannelInterface
{
    public function channel(): NotificationChannel
    {
        return NotificationChannel::EMAIL;
    }

    /**
     * Send subscription expiry reminder emails with per-recipient fault isolation.
     *
     * @param Model $subscription
     * @param array<string, mixed> $context
     * @param array<string, mixed> $recipients ['emails' => array<int, string>]
     * @return array<int, array{recipient: string, status: string, error: ?string}>
     */
    public function send(Model $subscription, array $context, array $recipients): array
    {
        /** @var Subscription $subscription */
        $emails = array_values(array_unique(array_filter($recipients['emails'] ?? [])));
        $outcomes = [];

        $isTest = !empty($context['is_test']);
        $useQueue = !$isTest && (bool) config('subscriptions.mail.queue_enabled', true);

        foreach ($emails as $email) {
            try {
                $mailable = new SubscriptionExpiryMail($subscription, $context);

                if ($useQueue) {
                    $queueName = (string) config('subscriptions.mail.queue_name', 'default');
                    Mail::to($email)->queue($mailable->onQueue($queueName));
                } else {
                    Mail::to($email)->send($mailable);
                }

                $outcomes[] = [
                    'recipient' => $email,
                    'status' => 'sent',
                    'error' => null,
                ];
            } catch (\Throwable $e) {
                Log::error('[Subscriptions] Email reminder failed', [
                    'subscription_id' => $subscription->id,
                    'recipient' => $email,
                    'error' => $e->getMessage(),
                ]);

                $outcomes[] = [
                    'recipient' => $email,
                    'status' => 'failed',
                    'error' => mb_substr($e->getMessage(), 0, 1000),
                ];
            }
        }

        return $outcomes;
    }
}
