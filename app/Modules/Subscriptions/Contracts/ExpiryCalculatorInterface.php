<?php

namespace App\Modules\Subscriptions\Contracts;

use App\Modules\Subscriptions\Enums\BillingCycle;
use App\Modules\Subscriptions\Enums\UrgencyLevel;
use Carbon\CarbonInterface;

interface ExpiryCalculatorInterface
{
    /**
     * Calculate the next expiration date based on a starting date and billing cycle.
     */
    public function calculateNextExpiryDate(
        CarbonInterface $fromDate,
        BillingCycle $cycle,
        ?int $customDays = null
    ): CarbonInterface;

    /**
     * Calculate signed days remaining until expiry (negative when overdue).
     */
    public function calculateDaysRemaining(
        CarbonInterface $expiryDate,
        ?CarbonInterface $referenceDate = null
    ): int;

    /**
     * Determine urgency level from days remaining.
     */
    public function resolveUrgency(int $daysRemaining): UrgencyLevel;

    /**
     * Normalize subscription cost into a monthly equivalent amount.
     */
    public function calculateMonthlyEquivalent(
        float $amount,
        BillingCycle $cycle,
        ?int $customDays = null
    ): float;
}
