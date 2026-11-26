<?php

namespace App\Modules\Subscriptions\Services;

use App\Modules\Subscriptions\Contracts\ExpiryCalculatorInterface;
use App\Modules\Subscriptions\Enums\NotificationChannel;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Jobs\DispatchSubscriptionReminderJob;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\SubscriptionReminderLog;
use Carbon\CarbonInterface;

class SubscriptionReminderEvaluatorService
{
    public function __construct(
        protected ExpiryCalculatorInterface $expiryCalculator,
        protected SubscriptionService $subscriptionService,
        protected NotificationDispatcherService $dispatcher
    ) {}

    /**
     * Evaluate all active/monitored subscriptions, synchronize statuses, and dispatch due reminders.
     *
     * @return array<string, mixed>
     */
    public function evaluateAll(
        bool $dryRun = false,
        bool $useQueue = false,
        ?CarbonInterface $referenceDate = null
    ): array {
        $subscriptions = Subscription::query()->needsReminderCheck()->get();

        $report = [
            'checked_count' => $subscriptions->count(),
            'status_updated_count' => 0,
            'dispatched_count' => 0,
            'queued_count' => 0,
            'skipped_count' => 0,
            'dry_run' => $dryRun,
            'items' => [],
        ];

        foreach ($subscriptions as $subscription) {
            // 1. Sync lifecycle status (active / expiring_soon / expired)
            $computedStatus = $this->subscriptionService->resolveStatusForSubscription($subscription);
            if ($subscription->status !== $computedStatus) {
                $report['status_updated_count']++;
                if (!$dryRun) {
                    $subscription->status = $computedStatus;
                    $subscription->saveQuietly();
                }
            }

            // 2. Determine matched reminder stage
            $matchedOffset = $this->resolveMatchedOffset($subscription, $referenceDate);
            if ($matchedOffset === null) {
                continue;
            }

            // 3. Check if anything actually remains unsent for this stage (avoid noisy dry-run / duplicate queued jobs)
            if (!$this->hasPendingDeliveries($subscription, $matchedOffset)) {
                $report['skipped_count']++;
                continue;
            }

            $daysRemaining = $this->expiryCalculator->calculateDaysRemaining($subscription->next_expiry_date, $referenceDate);

            if ($dryRun) {
                $report['items'][] = [
                    'subscription_id' => $subscription->id,
                    'name' => $subscription->name,
                    'next_expiry_date' => $subscription->next_expiry_date?->toDateString(),
                    'days_remaining' => $daysRemaining,
                    'matched_offset' => $matchedOffset,
                    'channels' => $subscription->channels,
                    'action' => 'would_dispatch',
                ];
                continue;
            }

            if ($useQueue) {
                DispatchSubscriptionReminderJob::dispatch($subscription->id, $matchedOffset, false)
                    ->onQueue((string) config('subscriptions.mail.queue_name', 'default'));

                $report['queued_count']++;
                $report['items'][] = [
                    'subscription_id' => $subscription->id,
                    'name' => $subscription->name,
                    'days_remaining' => $daysRemaining,
                    'matched_offset' => $matchedOffset,
                    'action' => 'queued',
                ];
            } else {
                $dispatchResult = $this->dispatcher->dispatch($subscription, $matchedOffset, false);
                $report['dispatched_count'] += $dispatchResult['sent_count'];
                $report['skipped_count'] += $dispatchResult['skipped_count'];
                $report['items'][] = [
                    'subscription_id' => $subscription->id,
                    'name' => $subscription->name,
                    'days_remaining' => $daysRemaining,
                    'matched_offset' => $matchedOffset,
                    'sent_count' => $dispatchResult['sent_count'],
                    'failed_count' => $dispatchResult['failed_count'],
                    'action' => 'dispatched',
                ];
            }
        }

        return $report;
    }

    /**
     * Resolve the single active reminder offset to trigger for a subscription today.
     *
     * Picks the closest reached threshold (>= daysRemaining) to prevent blasting all earlier
     * missed thresholds simultaneously, or daily negative overdue offsets during grace period.
     */
    public function resolveMatchedOffset(Subscription $subscription, ?CarbonInterface $referenceDate = null): ?int
    {
        if (!$subscription->next_expiry_date) {
            return null;
        }

        if (in_array($subscription->status, [SubscriptionStatus::PAUSED, SubscriptionStatus::CANCELLED], true)) {
            return null;
        }

        $daysRemaining = $this->expiryCalculator->calculateDaysRemaining($subscription->next_expiry_date, $referenceDate);

        if ($daysRemaining >= 0) {
            $offsets = $subscription->effective_reminder_days;
            $reached = array_filter($offsets, static fn(int $offset) => $offset >= $daysRemaining);

            if (empty($reached)) {
                return null;
            }

            // Pick the smallest reached threshold (closest to current daysRemaining)
            return min($reached);
        }

        // Overdue escalation within grace period
        $graceDays = (int) ($subscription->grace_period_days ?? config('subscriptions.defaults.grace_period_days', 7));
        if ($graceDays > 0 && abs($daysRemaining) <= $graceDays) {
            return $daysRemaining;
        }

        return null;
    }

    /**
     * Check whether at least one enabled channel/recipient has not yet received this stage reminder.
     */
    public function hasPendingDeliveries(Subscription $subscription, int $daysBefore): bool
    {
        $targetExpiry = $subscription->next_expiry_date->copy()->startOfDay();
        $channels = is_array($subscription->channels) ? $subscription->channels : [];
        $recipients = $this->dispatcher->resolveRecipients($subscription);

        if (in_array(NotificationChannel::EMAIL->value, $channels, true)) {
            foreach ($recipients['emails'] as $email) {
                $alreadySent = SubscriptionReminderLog::query()
                    ->alreadyDispatched($subscription->id, $targetExpiry, $daysBefore, NotificationChannel::EMAIL, $email)
                    ->exists();
                if (!$alreadySent) {
                    return true;
                }
            }
        }

        foreach ([NotificationChannel::SYSTEM, NotificationChannel::BROWSER] as $rtChannel) {
            if (!in_array($rtChannel->value, $channels, true)) {
                continue;
            }
            foreach ($recipients['users'] as $user) {
                $alreadySent = SubscriptionReminderLog::query()
                    ->alreadyDispatched($subscription->id, $targetExpiry, $daysBefore, $rtChannel, "user:{$user->id}")
                    ->exists();
                if (!$alreadySent) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Trigger an immediate manual or test reminder for a specific subscription.
     *
     * @param array<int, string>|null $onlyChannels
     * @return array<string, mixed>
     */
    public function sendTestOrManualReminder(
        Subscription $subscription,
        bool $isTest = true,
        ?array $onlyChannels = null
    ): array {
        $daysRemaining = $this->expiryCalculator->calculateDaysRemaining($subscription->next_expiry_date);

        return $this->dispatcher->dispatch($subscription, $daysRemaining, $isTest, $onlyChannels);
    }
}
