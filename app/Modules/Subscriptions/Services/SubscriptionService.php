<?php

namespace App\Modules\Subscriptions\Services;

use App\Modules\Subscriptions\Contracts\ExpiryCalculatorInterface;
use App\Modules\Subscriptions\Enums\BillingCycle;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\SubscriptionRenewal;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class SubscriptionService
{
    public function __construct(
        protected ExpiryCalculatorInterface $expiryCalculator
    ) {}

    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return Subscription::query()
            ->unarchived()
            ->with(['creator:id,name,email', 'updater:id,name,email'])
            ->withCount(['renewals', 'reminderLogs'])
            ->filter($filters)
            ->paginate($perPage);
    }

    public function create(array $data, ?int $userId = null): Subscription
    {
        return DB::transaction(function () use ($data, $userId) {
            $payload = $this->normalizeArrayFields($data);
            $payload['created_by'] = $userId;
            $payload['updated_by'] = $userId;

            $subscription = new Subscription($payload);
            $subscription->status = $this->resolveStatusForSubscription($subscription);
            $subscription->save();

            return $subscription->fresh(['creator:id,name,email', 'updater:id,name,email']);
        });
    }

    public function update(Subscription $subscription, array $data, ?int $userId = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $data, $userId) {
            $locked = Subscription::lockForUpdate()->findOrFail($subscription->id);
            $payload = $this->normalizeArrayFields($data);
            $payload['updated_by'] = $userId;

            $locked->fill($payload);
            $locked->status = $this->resolveStatusForSubscription($locked, $payload['status'] ?? null);
            $locked->save();

            return $locked->fresh(['creator:id,name,email', 'updater:id,name,email']);
        });
    }

    public function renew(Subscription $subscription, array $data, ?int $userId = null): Subscription
    {
        return DB::transaction(function () use ($subscription, $data, $userId) {
            $locked = Subscription::lockForUpdate()->findOrFail($subscription->id);

            $previousExpiry = $locked->next_expiry_date->copy()->startOfDay();
            $cycle = !empty($data['billing_cycle'])
                ? BillingCycle::from((string) $data['billing_cycle'])
                : $locked->billing_cycle;
            $customDays = $cycle === BillingCycle::CUSTOM_DAYS
                ? (int) ($data['custom_cycle_days'] ?? $locked->custom_cycle_days ?? 30)
                : null;

            if (!empty($data['new_expiry_date'])) {
                $newExpiry = Carbon::parse((string) $data['new_expiry_date'])->startOfDay();
            } else {
                $candidate = $this->expiryCalculator->calculateNextExpiryDate($previousExpiry, $cycle, $customDays);
                if ($candidate->lte(Carbon::today())) {
                    $candidate = $this->expiryCalculator->calculateNextExpiryDate(Carbon::today(), $cycle, $customDays);
                }
                $newExpiry = $candidate;
            }

            $amountPaid = array_key_exists('amount_paid', $data) && $data['amount_paid'] !== null
                ? (float) $data['amount_paid']
                : (float) $locked->amount;
            $currency = !empty($data['currency']) ? strtoupper((string) $data['currency']) : $locked->currency;

            SubscriptionRenewal::create([
                'subscription_id' => $locked->id,
                'previous_expiry_date' => $previousExpiry->toDateString(),
                'new_expiry_date' => $newExpiry->toDateString(),
                'amount_paid' => $amountPaid,
                'currency' => $currency,
                'billing_cycle' => $cycle->value,
                'invoice_reference' => $data['invoice_reference'] ?? null,
                'renewed_by' => $userId,
                'renewed_at' => now(),
                'notes' => $data['notes'] ?? null,
            ]);

            $locked->next_expiry_date = $newExpiry->toDateString();
            $locked->last_renewed_at = now();
            $locked->billing_cycle = $cycle;
            $locked->custom_cycle_days = $customDays;
            $locked->updated_by = $userId;
            // Clear explicit paused/expired status upon active renewal
            $locked->status = $this->resolveStatusForSubscription($locked, SubscriptionStatus::ACTIVE->value);
            $locked->save();

            return $locked->fresh(['creator:id,name,email', 'updater:id,name,email', 'renewals.renewedByUser:id,name']);
        });
    }

    public function delete(Subscription $subscription, ?int $userId = null): void
    {
        DB::transaction(function () use ($subscription, $userId) {
            if ($userId !== null) {
                $subscription->updated_by = $userId;
                $subscription->save();
            }
            $subscription->delete();
        });
    }

    /**
     * Synchronize computed subscription status (active / expiring_soon / expired)
     * while preserving manual paused or cancelled states.
     */
    public function resolveStatusForSubscription(
        Subscription $subscription,
        SubscriptionStatus|string|null $explicitStatus = null
    ): SubscriptionStatus {
        $target = $explicitStatus instanceof SubscriptionStatus
            ? $explicitStatus
            : ($explicitStatus !== null ? SubscriptionStatus::tryFrom((string) $explicitStatus) : $subscription->status);

        if ($target === SubscriptionStatus::PAUSED || $target === SubscriptionStatus::CANCELLED) {
            return $target;
        }

        if (!$subscription->next_expiry_date) {
            return SubscriptionStatus::ACTIVE;
        }

        $daysRemaining = $this->expiryCalculator->calculateDaysRemaining($subscription->next_expiry_date);
        $soonThreshold = (int) config('subscriptions.defaults.expiring_soon_threshold_days', 30);

        if ($daysRemaining < 0) {
            return SubscriptionStatus::EXPIRED;
        }

        if ($daysRemaining <= $soonThreshold) {
            return SubscriptionStatus::EXPIRING_SOON;
        }

        return SubscriptionStatus::ACTIVE;
    }

    /**
     * Dashboard summary metrics & multi-currency recurring cost estimates.
     *
     * @return array<string, mixed>
     */
    public function getSummaryStats(): array
    {
        $all = Subscription::query()->unarchived()->get();

        $totalCount = $all->count();
        $pausedCount = 0;
        $cancelledCount = 0;
        $expiredCount = 0;
        $critical7DaysCount = 0;
        $expiring30DaysCount = 0;
        $healthyCount = 0;
        $costsByCurrency = [];

        foreach ($all as $sub) {
            if ($sub->status === SubscriptionStatus::PAUSED) {
                $pausedCount++;
                continue;
            }
            if ($sub->status === SubscriptionStatus::CANCELLED) {
                $cancelledCount++;
                continue;
            }

            $days = $this->expiryCalculator->calculateDaysRemaining($sub->next_expiry_date);

            if ($days < 0) {
                $expiredCount++;
            } elseif ($days <= 7) {
                $critical7DaysCount++;
                $expiring30DaysCount++;
            } elseif ($days <= 30) {
                $expiring30DaysCount++;
            } else {
                $healthyCount++;
            }

            $currency = strtoupper((string) ($sub->currency ?: 'USD'));
            $monthlyEq = $this->expiryCalculator->calculateMonthlyEquivalent(
                (float) $sub->amount,
                $sub->billing_cycle,
                $sub->custom_cycle_days
            );

            if (!isset($costsByCurrency[$currency])) {
                $costsByCurrency[$currency] = [
                    'currency' => $currency,
                    'monthly_equivalent' => 0.0,
                    'annual_equivalent' => 0.0,
                    'subscriptions_count' => 0,
                ];
            }

            $costsByCurrency[$currency]['monthly_equivalent'] = round(
                $costsByCurrency[$currency]['monthly_equivalent'] + $monthlyEq,
                2
            );
            $costsByCurrency[$currency]['annual_equivalent'] = round(
                $costsByCurrency[$currency]['monthly_equivalent'] * 12,
                2
            );
            $costsByCurrency[$currency]['subscriptions_count']++;
        }

        return [
            'total_count' => $totalCount,
            'active_monitored_count' => $totalCount - $pausedCount - $cancelledCount,
            'healthy_count' => $healthyCount,
            'expiring_7_days_count' => $critical7DaysCount,
            'expiring_30_days_count' => $expiring30DaysCount,
            'expired_count' => $expiredCount,
            'paused_count' => $pausedCount,
            'cancelled_count' => $cancelledCount,
            'costs_by_currency' => array_values($costsByCurrency),
        ];
    }

    /**
     * Normalize JSON array inputs for consistent storage.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    protected function normalizeArrayFields(array $data): array
    {
        if (isset($data['reminder_days_before']) && is_array($data['reminder_days_before'])) {
            $offsets = array_values(array_unique(array_map('intval', $data['reminder_days_before'])));
            rsort($offsets);
            $data['reminder_days_before'] = $offsets;
        }

        if (isset($data['channels']) && is_array($data['channels'])) {
            $data['channels'] = array_values(array_unique(array_map('strval', $data['channels'])));
        }

        if (array_key_exists('notify_user_ids', $data)) {
            $ids = is_array($data['notify_user_ids']) ? $data['notify_user_ids'] : [];
            $data['notify_user_ids'] = array_values(array_unique(array_map('intval', $ids)));
        }

        if (array_key_exists('notify_emails', $data)) {
            $emails = is_array($data['notify_emails']) ? $data['notify_emails'] : [];
            $data['notify_emails'] = array_values(array_unique(array_filter(array_map(
                static fn($e) => strtolower(trim((string) $e)),
                $emails
            ))));
        }

        return $data;
    }
}
