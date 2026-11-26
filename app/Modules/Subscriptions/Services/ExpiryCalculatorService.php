<?php

namespace App\Modules\Subscriptions\Services;

use App\Modules\Subscriptions\Contracts\ExpiryCalculatorInterface;
use App\Modules\Subscriptions\Enums\BillingCycle;
use App\Modules\Subscriptions\Enums\UrgencyLevel;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use InvalidArgumentException;

class ExpiryCalculatorService implements ExpiryCalculatorInterface
{
    public function calculateNextExpiryDate(
        CarbonInterface $fromDate,
        BillingCycle $cycle,
        ?int $customDays = null
    ): CarbonInterface {
        $base = $fromDate->copy()->startOfDay();

        if ($cycle === BillingCycle::CUSTOM_DAYS) {
            if ($customDays === null || $customDays < 1) {
                throw new InvalidArgumentException('Custom cycle days must be a positive integer when billing cycle is custom_days.');
            }

            return $base->addDays($customDays);
        }

        $months = $cycle->monthsCount();
        if ($months === null || $months < 1) {
            throw new InvalidArgumentException("Unsupported billing cycle months count for {$cycle->value}.");
        }

        return $base->addMonthsNoOverflow($months);
    }

    public function calculateDaysRemaining(
        CarbonInterface $expiryDate,
        ?CarbonInterface $referenceDate = null
    ): int {
        $ref = ($referenceDate ? $referenceDate->copy() : Carbon::today())->startOfDay();
        $exp = $expiryDate->copy()->startOfDay();

        return (int) $ref->diffInDays($exp, false);
    }

    public function resolveUrgency(int $daysRemaining): UrgencyLevel
    {
        return UrgencyLevel::fromDaysRemaining($daysRemaining);
    }

    public function calculateMonthlyEquivalent(
        float $amount,
        BillingCycle $cycle,
        ?int $customDays = null
    ): float {
        if ($amount <= 0) {
            return 0.0;
        }

        $months = $cycle->monthsCount();
        if ($months !== null && $months > 0) {
            return round($amount / $months, 2);
        }

        $days = max(1, (int) ($customDays ?? 30));
        $averageDaysPerMonth = 30.4375;

        return round($amount * ($averageDaysPerMonth / $days), 2);
    }
}
