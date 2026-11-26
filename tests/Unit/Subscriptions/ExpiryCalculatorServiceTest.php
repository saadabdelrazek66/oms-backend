<?php

namespace Tests\Unit\Subscriptions;

use App\Modules\Subscriptions\Enums\BillingCycle;
use App\Modules\Subscriptions\Enums\UrgencyLevel;
use App\Modules\Subscriptions\Services\ExpiryCalculatorService;
use Carbon\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ExpiryCalculatorServiceTest extends TestCase
{
    private ExpiryCalculatorService $calculator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new ExpiryCalculatorService();
    }

    public function test_it_handles_month_end_without_overflow(): void
    {
        $jan31 = Carbon::parse('2026-01-31');

        $nextMonthly = $this->calculator->calculateNextExpiryDate($jan31, BillingCycle::MONTHLY);
        $nextQuarterly = $this->calculator->calculateNextExpiryDate($jan31, BillingCycle::QUARTERLY);

        $this->assertSame('2026-02-28', $nextMonthly->toDateString());
        $this->assertSame('2026-04-30', $nextQuarterly->toDateString());
    }

    public function test_it_handles_leap_year_annual_renewal_safely(): void
    {
        $leapDay = Carbon::parse('2024-02-29');

        $nextAnnual = $this->calculator->calculateNextExpiryDate($leapDay, BillingCycle::ANNUAL);

        $this->assertSame('2025-02-28', $nextAnnual->toDateString());
    }

    public function test_it_calculates_custom_days_and_guards_invalid_values(): void
    {
        $start = Carbon::parse('2026-03-01');
        $next = $this->calculator->calculateNextExpiryDate($start, BillingCycle::CUSTOM_DAYS, 45);

        $this->assertSame('2026-04-15', $next->toDateString());

        $this->expectException(InvalidArgumentException::class);
        $this->calculator->calculateNextExpiryDate($start, BillingCycle::CUSTOM_DAYS, 0);
    }

    public function test_it_calculates_signed_days_remaining_and_urgency_thresholds(): void
    {
        $ref = Carbon::parse('2026-06-10');

        $this->assertSame(-2, $this->calculator->calculateDaysRemaining(Carbon::parse('2026-06-08'), $ref));
        $this->assertSame(0, $this->calculator->calculateDaysRemaining(Carbon::parse('2026-06-10'), $ref));
        $this->assertSame(7, $this->calculator->calculateDaysRemaining(Carbon::parse('2026-06-17'), $ref));

        $this->assertSame(UrgencyLevel::OVERDUE, $this->calculator->resolveUrgency(-1));
        $this->assertSame(UrgencyLevel::CRITICAL, $this->calculator->resolveUrgency(0));
        $this->assertSame(UrgencyLevel::CRITICAL, $this->calculator->resolveUrgency(7));
        $this->assertSame(UrgencyLevel::WARNING, $this->calculator->resolveUrgency(8));
        $this->assertSame(UrgencyLevel::WARNING, $this->calculator->resolveUrgency(30));
        $this->assertSame(UrgencyLevel::NORMAL, $this->calculator->resolveUrgency(31));
    }

    public function test_it_calculates_monthly_equivalent_costs_accurately(): void
    {
        $this->assertSame(10.0, $this->calculator->calculateMonthlyEquivalent(120.0, BillingCycle::ANNUAL));
        $this->assertSame(50.0, $this->calculator->calculateMonthlyEquivalent(150.0, BillingCycle::QUARTERLY));
        $this->assertSame(100.0, $this->calculator->calculateMonthlyEquivalent(600.0, BillingCycle::SEMI_ANNUAL));
        $this->assertSame(20.0, $this->calculator->calculateMonthlyEquivalent(480.0, BillingCycle::BIENNIAL));
        $this->assertSame(0.0, $this->calculator->calculateMonthlyEquivalent(0.0, BillingCycle::MONTHLY));
    }
}
