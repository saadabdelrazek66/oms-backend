<?php

namespace App\Modules\Subscriptions\Mail;

use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SubscriptionExpiryMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public Subscription $subscription,
        public array $context
    ) {}

    public function envelope(): Envelope
    {
        $prefix = !empty($this->context['is_test']) ? '[تجريبي] ' : '';
        $subject = $prefix . ($this->context['email_subject'] ?? $this->context['title'] ?? "تنبيه انتهاء اشتراك: {$this->subscription->name}");

        return new Envelope(
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'subscriptions::emails.expiry-reminder',
            with: [
                'subscription' => $this->subscription,
                'title' => $this->context['title'] ?? '',
                'body' => $this->context['body'] ?? '',
                'urgencyValue' => $this->context['urgency'] ?? 'warning',
                'urgencyLabel' => $this->context['urgency_label'] ?? 'تنبيه تجديد',
                'remainingText' => $this->context['remaining_text'] ?? '',
                'actionUrl' => $this->context['action_url'] ?? url('/subscriptions'),
                'agencyName' => $this->context['agency_name'] ?? config('app.name', 'OMS'),
                'isTest' => !empty($this->context['is_test']),
            ],
        );
    }
}
