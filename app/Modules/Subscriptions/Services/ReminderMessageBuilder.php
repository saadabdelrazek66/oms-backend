<?php

namespace App\Modules\Subscriptions\Services;

use App\Modules\Subscriptions\Contracts\ExpiryCalculatorInterface;
use App\Modules\Subscriptions\Enums\UrgencyLevel;
use App\Modules\Subscriptions\Models\Subscription;
use App\Services\NotificationTemplateService;
use App\Services\SettingService;

class ReminderMessageBuilder
{
    public function __construct(
        protected ExpiryCalculatorInterface $expiryCalculator,
        protected ?NotificationTemplateService $templateService = null
    ) {}

    /**
     * Build unified localized reminder context used across Email, System, and Browser channels.
     *
     * @return array<string, mixed>
     */
    public function build(Subscription $subscription, ?int $matchedOffset = null, bool $isTest = false): array
    {
        $daysRemaining = $this->expiryCalculator->calculateDaysRemaining($subscription->next_expiry_date);
        $urgency = $this->expiryCalculator->resolveUrgency($daysRemaining);
        $remainingText = $this->formatRemainingText($daysRemaining);
        $agencyName = (string) (SettingService::get('agency_name') ?: config('app.name', 'OMS'));

        $templateKey = match ($urgency) {
            UrgencyLevel::OVERDUE => 'subscription_expired_overdue',
            UrgencyLevel::CRITICAL => 'subscription_expiry_critical',
            default => 'subscription_expiry_warning',
        };

        $placeholders = [
            'subscription_name' => $subscription->name,
            'provider_name' => $subscription->provider_name,
            'domain' => $subscription->domain_or_identifier ?: '—',
            'amount' => number_format((float) $subscription->amount, 2),
            'currency' => $subscription->currency,
            'expiry_date' => $subscription->next_expiry_date?->toDateString() ?? '',
            'days_remaining' => (string) $daysRemaining,
            'remaining_text' => $remainingText,
            'urgency_label' => $urgency->label(),
            'link' => $this->buildActionUrl($subscription),
        ];

        $renderedTitle = null;
        $renderedBody = null;

        if ($this->templateService) {
            $renderedTitle = $this->templateService->renderTitle($templateKey, $placeholders);
            $renderedBody = $this->templateService->render($templateKey, $placeholders, false);
        }

        $title = $renderedTitle ?: $this->fallbackTitle($subscription, $urgency, $remainingText);
        $body = $renderedBody ?: $this->fallbackBody($subscription, $remainingText);
        $icon = $subscription->category?->icon() ?? '💳';

        return [
            'subscription_id' => $subscription->id,
            'target_expiry_date' => $subscription->next_expiry_date?->toDateString(),
            'days_before' => $matchedOffset ?? $daysRemaining,
            'days_remaining' => $daysRemaining,
            'urgency' => $urgency->value,
            'urgency_label' => $urgency->label(),
            'remaining_text' => $remainingText,
            'title' => $title,
            'email_subject' => "[{$urgency->label()}] {$subscription->name} — {$remainingText}",
            'body' => $body,
            'icon' => $icon,
            'type' => 'subscription_expiry',
            'url' => "/subscriptions?highlight={$subscription->id}",
            'action_url' => $this->buildActionUrl($subscription),
            'agency_name' => $agencyName,
            'is_test' => $isTest,
        ];
    }

    public function formatRemainingText(int $daysRemaining): string
    {
        if ($daysRemaining < 0) {
            $abs = abs($daysRemaining);
            return $abs === 1 ? 'منتهي منذ يوم واحد' : "منتهي منذ {$abs} أيام";
        }
        if ($daysRemaining === 0) {
            return 'ينتهي اليوم!';
        }
        if ($daysRemaining === 1) {
            return 'متبقي يوم واحد فقط';
        }
        if ($daysRemaining === 2) {
            return 'متبقي يومان';
        }
        if ($daysRemaining <= 10) {
            return "متبقي {$daysRemaining} أيام";
        }

        return "متبقي {$daysRemaining} يوماً";
    }

    protected function buildActionUrl(Subscription $subscription): string
    {
        $frontendUrl = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', config('app.url', 'http://localhost:5173'))), '/');

        return "{$frontendUrl}/subscriptions?highlight={$subscription->id}";
    }

    protected function fallbackTitle(Subscription $subscription, UrgencyLevel $urgency, string $remainingText): string
    {
        $prefix = match ($urgency) {
            UrgencyLevel::OVERDUE => '🚨 اشتراك منتهي',
            UrgencyLevel::CRITICAL => '⚠️ تنبيه عاجل',
            UrgencyLevel::WARNING => '⏰ تذكير تجديد',
            UrgencyLevel::NORMAL => '📌 إشعار اشتراك',
        };

        return "{$prefix}: {$subscription->name} ({$remainingText})";
    }

    protected function fallbackBody(Subscription $subscription, string $remainingText): string
    {
        $domainPart = $subscription->domain_or_identifier ? " ({$subscription->domain_or_identifier})" : '';
        $amountFormatted = number_format((float) $subscription->amount, 2);

        return "يرجى مراجعة اشتراك {$subscription->name}{$domainPart} لدى {$subscription->provider_name}. "
            . "الحالة الزمنية: {$remainingText} (تاريخ الانتهاء: {$subscription->next_expiry_date?->toDateString()}). "
            . "التكلفة المتوقعة: {$amountFormatted} {$subscription->currency}.";
    }
}
