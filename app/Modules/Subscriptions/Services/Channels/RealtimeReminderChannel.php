<?php

namespace App\Modules\Subscriptions\Services\Channels;

use App\Models\User;
use App\Modules\Subscriptions\Contracts\SubscriptionReminderChannelInterface;
use App\Modules\Subscriptions\Enums\NotificationChannel;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Notifications\SubscriptionExpiryAlertNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class RealtimeReminderChannel implements SubscriptionReminderChannelInterface
{
    public function channel(): NotificationChannel
    {
        return NotificationChannel::SYSTEM;
    }

    /**
     * Dispatch a single system-channel notification per user.
     */
    public function send(Model $subscription, array $context, array $recipients): array
    {
        return $this->sendForChannels($subscription, $context, $recipients, [
            NotificationChannel::SYSTEM->value => $recipients['users'] ?? [],
        ])[NotificationChannel::SYSTEM->value] ?? [];
    }

    /**
     * Dispatch combined internal system (database) and browser push (broadcast) notifications
     * without duplicating WebSocket broadcast events for the same user.
     *
     * @param Subscription $subscription
     * @param array<string, mixed> $context
     * @param array<string, mixed> $recipients ['users' => iterable<User>]
     * @param array<string, array<int, User>> $usersByChannel Map of channel ('system'|'browser') => pending users
     * @return array<string, array<int, array{recipient: string, status: string, error: ?string}>>
     */
    public function sendForChannels(
        Subscription $subscription,
        array $context,
        array $recipients,
        array $usersByChannel
    ): array {
        $outcomes = [
            NotificationChannel::SYSTEM->value => [],
            NotificationChannel::BROWSER->value => [],
        ];

        $systemUsers = collect($usersByChannel[NotificationChannel::SYSTEM->value] ?? [])->keyBy('id');
        $browserUsers = collect($usersByChannel[NotificationChannel::BROWSER->value] ?? [])->keyBy('id');

        $allUserIds = $systemUsers->keys()->merge($browserUsers->keys())->unique();

        foreach ($allUserIds as $userId) {
            /** @var User|null $user */
            $user = $systemUsers->get($userId) ?? $browserUsers->get($userId);
            if (!$user) {
                continue;
            }

            $needsSystem = $systemUsers->has($userId);
            $needsBrowser = $browserUsers->has($userId);

            $viaChannels = ['broadcast'];
            if ($needsSystem) {
                array_unshift($viaChannels, 'database');
            }

            $payload = [
                'title' => $context['title'],
                'body' => $context['body'],
                'url' => $context['url'],
                'icon' => $context['icon'],
                'type' => $context['type'],
                'urgency' => $context['urgency'],
                'subscription_id' => $subscription->id,
                'days_remaining' => $context['days_remaining'],
                'browser_push' => $needsBrowser,
                'store_in_bell' => $needsSystem,
                'is_test' => !empty($context['is_test']),
            ];

            $recipientKey = "user:{$user->id}";

            try {
                $user->notify(new SubscriptionExpiryAlertNotification($payload, $viaChannels));

                if ($needsSystem) {
                    $outcomes[NotificationChannel::SYSTEM->value][] = [
                        'recipient' => $recipientKey,
                        'status' => 'sent',
                        'error' => null,
                    ];
                }
                if ($needsBrowser) {
                    $outcomes[NotificationChannel::BROWSER->value][] = [
                        'recipient' => $recipientKey,
                        'status' => 'sent',
                        'error' => null,
                    ];
                }
            } catch (\Throwable $e) {
                Log::error('[Subscriptions] Realtime reminder failed', [
                    'subscription_id' => $subscription->id,
                    'user_id' => $user->id,
                    'error' => $e->getMessage(),
                ]);

                $errorMsg = mb_substr($e->getMessage(), 0, 1000);
                if ($needsSystem) {
                    $outcomes[NotificationChannel::SYSTEM->value][] = [
                        'recipient' => $recipientKey,
                        'status' => 'failed',
                        'error' => $errorMsg,
                    ];
                }
                if ($needsBrowser) {
                    $outcomes[NotificationChannel::BROWSER->value][] = [
                        'recipient' => $recipientKey,
                        'status' => 'failed',
                        'error' => $errorMsg,
                    ];
                }
            }
        }

        return $outcomes;
    }
}
