<?php

namespace App\Modules\Subscriptions\Services;

use App\Enums\Role;
use App\Models\User;
use App\Modules\Subscriptions\Enums\NotificationChannel;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\SubscriptionReminderLog;
use App\Modules\Subscriptions\Services\Channels\EmailReminderChannel;
use App\Modules\Subscriptions\Services\Channels\RealtimeReminderChannel;
use App\Services\SettingService;
use Illuminate\Support\Collection;

class NotificationDispatcherService
{
    public function __construct(
        protected ReminderMessageBuilder $messageBuilder,
        protected EmailReminderChannel $emailChannel,
        protected RealtimeReminderChannel $realtimeChannel
    ) {}

    /**
     * Resolve internal system users and email addresses for a subscription.
     *
     * @return array{users: Collection<int, User>, emails: array<int, string>}
     */
    public function resolveRecipients(Subscription $subscription): array
    {
        $userIds = is_array($subscription->notify_user_ids)
            ? array_values(array_filter(array_map('intval', $subscription->notify_user_ids)))
            : [];

        $users = !empty($userIds)
            ? User::query()->whereIn('id', $userIds)->get()
            : collect();

        $emails = [];
        foreach ($users as $user) {
            if (!empty($user->email)) {
                $emails[] = strtolower(trim((string) $user->email));
            }
        }

        if (is_array($subscription->notify_emails)) {
            foreach ($subscription->notify_emails as $extraEmail) {
                $clean = strtolower(trim((string) $extraEmail));
                if ($clean !== '') {
                    $emails[] = $clean;
                }
            }
        }

        // Fallback safety net if a subscription has no explicit users/emails
        if ($users->isEmpty() && empty($emails)) {
            $users = User::query()->where('role', Role::MANAGER->value)->get();
            foreach ($users as $manager) {
                if (!empty($manager->email)) {
                    $emails[] = strtolower(trim((string) $manager->email));
                }
            }

            $officialEmail = SettingService::get('official_email');
            if (is_string($officialEmail) && filter_var(trim($officialEmail), FILTER_VALIDATE_EMAIL)) {
                $emails[] = strtolower(trim($officialEmail));
            }
        }

        return [
            'users' => $users->values(),
            'emails' => array_values(array_unique(array_filter($emails))),
        ];
    }

    /**
     * Dispatch reminders across active channels with strict idempotency & audit logging.
     *
     * @param array<int, string>|null $onlyChannels Optional override filter
     * @return array<string, mixed>
     */
    public function dispatch(
        Subscription $subscription,
        int $daysBefore,
        bool $isTest = false,
        ?array $onlyChannels = null
    ): array {
        $context = $this->messageBuilder->build($subscription, $daysBefore, $isTest);
        $recipients = $this->resolveRecipients($subscription);

        $activeChannels = is_array($subscription->channels) ? $subscription->channels : [];
        if ($onlyChannels !== null) {
            $activeChannels = array_values(array_intersect($activeChannels, $onlyChannels));
            if ($isTest && empty($activeChannels)) {
                $activeChannels = $onlyChannels;
            }
        }

        $targetExpiry = $subscription->next_expiry_date->copy()->startOfDay();
        $summary = [
            'subscription_id' => $subscription->id,
            'days_before' => $daysBefore,
            'is_test' => $isTest,
            'sent_count' => 0,
            'failed_count' => 0,
            'skipped_count' => 0,
            'channels' => [],
        ];

        // 1. Email Channel
        if (in_array(NotificationChannel::EMAIL->value, $activeChannels, true)) {
            $pendingEmails = [];
            foreach ($recipients['emails'] as $email) {
                if (!$isTest && $this->wasAlreadySent($subscription->id, $targetExpiry, $daysBefore, NotificationChannel::EMAIL, $email)) {
                    $summary['skipped_count']++;
                    continue;
                }
                $pendingEmails[] = $email;
            }

            if (!empty($pendingEmails)) {
                $emailOutcomes = $this->emailChannel->send($subscription, $context, ['emails' => $pendingEmails]);
                $this->recordOutcomes($subscription, $context, NotificationChannel::EMAIL, $emailOutcomes, $summary);
            }
        }

        // 2. Combined System (database) + Browser Push (broadcast) Channels
        $realtimeUsersByChannel = [];

        foreach ([NotificationChannel::SYSTEM, NotificationChannel::BROWSER] as $rtChannel) {
            if (!in_array($rtChannel->value, $activeChannels, true)) {
                continue;
            }

            $pendingUsers = [];
            foreach ($recipients['users'] as $user) {
                $recipientKey = "user:{$user->id}";
                if (!$isTest && $this->wasAlreadySent($subscription->id, $targetExpiry, $daysBefore, $rtChannel, $recipientKey)) {
                    $summary['skipped_count']++;
                    continue;
                }
                $pendingUsers[] = $user;
            }

            if (!empty($pendingUsers)) {
                $realtimeUsersByChannel[$rtChannel->value] = $pendingUsers;
            }
        }

        if (!empty($realtimeUsersByChannel)) {
            $rtOutcomes = $this->realtimeChannel->sendForChannels($subscription, $context, $recipients, $realtimeUsersByChannel);

            foreach ($rtOutcomes as $channelValue => $outcomes) {
                if (!empty($outcomes)) {
                    $this->recordOutcomes(
                        $subscription,
                        $context,
                        NotificationChannel::from($channelValue),
                        $outcomes,
                        $summary
                    );
                }
            }
        }

        return $summary;
    }

    protected function wasAlreadySent(
        int $subscriptionId,
        \Carbon\CarbonInterface $targetExpiryDate,
        int $daysBefore,
        NotificationChannel $channel,
        string $recipient
    ): bool {
        return SubscriptionReminderLog::query()
            ->alreadyDispatched($subscriptionId, $targetExpiryDate, $daysBefore, $channel, $recipient)
            ->exists();
    }

    /**
     * @param array<int, array{recipient: string, status: string, error: ?string}> $outcomes
     * @param array<string, mixed> $summary
     */
    protected function recordOutcomes(
        Subscription $subscription,
        array $context,
        NotificationChannel $channel,
        array $outcomes,
        array &$summary
    ): void {
        $snapshot = [
            'title' => $context['title'] ?? null,
            'body' => $context['body'] ?? null,
            'remaining_text' => $context['remaining_text'] ?? null,
        ];

        foreach ($outcomes as $outcome) {
            SubscriptionReminderLog::create([
                'subscription_id' => $subscription->id,
                'target_expiry_date' => $subscription->next_expiry_date->toDateString(),
                'days_before' => (int) ($context['days_before'] ?? 0),
                'channel' => $channel->value,
                'recipient' => $outcome['recipient'],
                'urgency_level' => $context['urgency'] ?? 'normal',
                'status' => $outcome['status'],
                'is_test' => !empty($context['is_test']),
                'error_message' => $outcome['error'] ?? null,
                'payload_snapshot' => $snapshot,
                'sent_at' => $outcome['status'] === 'sent' ? now() : null,
            ]);

            if ($outcome['status'] === 'sent') {
                $summary['sent_count']++;
            } else {
                $summary['failed_count']++;
            }

            $summary['channels'][$channel->value][] = $outcome;
        }
    }
}
