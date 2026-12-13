<?php

namespace App\Modules\Subscriptions\Jobs;

use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\NotificationDispatcherService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DispatchSubscriptionReminderJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * @param array<int, string>|null $onlyChannels
     */
    public function __construct(
        public int $subscriptionId,
        public int $daysBefore,
        public bool $isTest = false,
        public ?array $onlyChannels = null
    ) {
        $this->tries = (int) config('subscriptions.mail.retry_tries', 3);
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return config('subscriptions.mail.retry_backoff_seconds', [60, 300, 900]);
    }

    public function handle(NotificationDispatcherService $dispatcher): void
    {
        $subscription = Subscription::find($this->subscriptionId);
        if (!$subscription || $subscription->isArchived()) {
            return;
        }

        if (!$this->isTest && in_array($subscription->status, [SubscriptionStatus::PAUSED, SubscriptionStatus::CANCELLED], true)) {
            return;
        }

        $dispatcher->dispatch($subscription, $this->daysBefore, $this->isTest, $this->onlyChannels);
    }
}
