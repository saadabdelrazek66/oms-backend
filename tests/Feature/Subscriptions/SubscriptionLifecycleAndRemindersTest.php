<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\Role;
use App\Models\User;
use App\Modules\Subscriptions\Enums\NotificationChannel;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Mail\SubscriptionExpiryMail;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Models\SubscriptionReminderLog;
use App\Modules\Subscriptions\Notifications\SubscriptionExpiryAlertNotification;
use App\Modules\Subscriptions\Services\SubscriptionReminderEvaluatorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SubscriptionLifecycleAndRemindersTest extends TestCase
{
    use DatabaseTransactions;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'manager-sub-test@octomedia.com',
        ]);
    }

    public function test_crud_and_multi_currency_stats_workflow(): void
    {
        $initialTotal = Subscription::count();

        $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/subscriptions/meta')
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => ['categories', 'billing_cycles', 'statuses', 'channels', 'urgency_levels', 'supported_currencies', 'users'],
            ]);

        $usdRes = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/subscriptions', [
                'name' => 'Cloudflare Pro',
                'category' => 'domain',
                'provider_name' => 'Cloudflare',
                'domain_or_identifier' => 'octomedia.com',
                'amount' => 120,
                'currency' => 'USD',
                'billing_cycle' => 'annual',
                'start_date' => Carbon::today()->subYear()->toDateString(),
                'next_expiry_date' => Carbon::today()->addDays(5)->toDateString(),
                'channels' => ['email', 'browser', 'system'],
                'reminder_days_before' => [30, 14, 7, 3, 1, 0],
                'notify_user_ids' => [$this->manager->id],
            ]);
        $usdRes->assertStatus(201)->assertJsonPath('data.urgency', 'critical');

        $egpRes = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/subscriptions', [
                'name' => 'Local Mail Relay',
                'category' => 'email_service',
                'provider_name' => 'EGHost',
                'amount' => 500,
                'currency' => 'EGP',
                'billing_cycle' => 'monthly',
                'start_date' => Carbon::today()->toDateString(),
                'next_expiry_date' => Carbon::today()->addDays(45)->toDateString(),
                'channels' => ['system'],
                'reminder_days_before' => [14, 3, 0],
                'notify_user_ids' => [$this->manager->id],
            ]);
        $egpRes->assertStatus(201);

        $stats = $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/subscriptions/stats')
            ->assertStatus(200);

        $stats->assertJsonPath('data.total_count', $initialTotal + 2);
        $currencies = collect($stats->json('data.costs_by_currency'))->pluck('currency')->all();
        $this->assertContains('USD', $currencies);
        $this->assertContains('EGP', $currencies);

        $subId = $egpRes->json('data.id');
        $this->actingAs($this->manager, 'sanctum')
            ->deleteJson("/api/subscriptions/{$subId}")
            ->assertStatus(200);

        $this->assertSoftDeleted('subscriptions', ['id' => $subId]);
    }

    public function test_reminders_dispatch_across_all_three_channels_and_stay_idempotent(): void
    {
        Mail::fake();
        Notification::fake();

        $sub = Subscription::create([
            'name' => 'Production VPS',
            'category' => 'server',
            'provider_name' => 'DigitalOcean',
            'amount' => 80,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'start_date' => Carbon::today()->subDays(18)->toDateString(),
            'next_expiry_date' => Carbon::today()->addDays(12)->toDateString(),
            'status' => SubscriptionStatus::EXPIRING_SOON->value,
            'channels' => ['email', 'system', 'browser'],
            'reminder_days_before' => [30, 14, 7, 3, 1, 0],
            'notify_user_ids' => [$this->manager->id],
            'notify_emails' => ['devops@octomedia.com'],
            'created_by' => $this->manager->id,
        ]);

        // 1. Dry-run must NOT send anything or insert logs
        $this->artisan('subscriptions:check-expiries --dry-run')
            ->assertExitCode(0);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        $this->assertSame(0, SubscriptionReminderLog::where('subscription_id', $sub->id)->count());

        // 2. Real run: 12 days remaining matches nearest threshold 14
        $this->artisan('subscriptions:check-expiries')
            ->assertExitCode(0);

        Mail::assertQueued(SubscriptionExpiryMail::class, 2); // manager + devops
        Notification::assertSentTo(
            $this->manager,
            SubscriptionExpiryAlertNotification::class,
            fn(SubscriptionExpiryAlertNotification $notif, array $channels) =>
                in_array('database', $channels, true)
                && in_array('broadcast', $channels, true)
                && ($notif->payload['browser_push'] ?? false) === true
                && ($notif->payload['store_in_bell'] ?? false) === true
        );

        // 4 audit logs: 2 emails + 1 system + 1 browser
        $this->assertSame(4, SubscriptionReminderLog::where('subscription_id', $sub->id)->sentProduction()->count());

        // 3. Re-running on the same day must be strictly idempotent (no additional mails/notifications)
        Mail::fake();
        Notification::fake();

        $this->artisan('subscriptions:check-expiries')->assertExitCode(0);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();

        // 4. Test alert sends immediately (Mail::send, not queued) and sets is_test = true
        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/subscriptions/{$sub->id}/test-alert")
            ->assertStatus(200)
            ->assertJsonPath('data.is_test', true)
            ->assertJsonPath('data.sent_count', 4);

        Mail::assertSent(SubscriptionExpiryMail::class, 2);
        Notification::assertSentToTimes($this->manager, SubscriptionExpiryAlertNotification::class, 1);
    }

    public function test_renewal_creates_history_updates_expiry_and_resets_reminder_cycle(): void
    {
        Mail::fake();
        Notification::fake();

        $oldExpiry = Carbon::today()->addDays(2)->toDateString();
        $sub = Subscription::create([
            'name' => 'Primary Domain',
            'category' => 'domain',
            'provider_name' => 'Namecheap',
            'domain_or_identifier' => 'octomedia.com',
            'amount' => 15,
            'currency' => 'USD',
            'billing_cycle' => 'annual',
            'start_date' => Carbon::today()->subYear()->toDateString(),
            'next_expiry_date' => $oldExpiry,
            'status' => SubscriptionStatus::EXPIRING_SOON->value,
            'channels' => ['email', 'system'],
            'reminder_days_before' => [30, 7, 3, 1, 0],
            'notify_user_ids' => [$this->manager->id],
            'created_by' => $this->manager->id,
        ]);

        // Dispatch reminder for old cycle (daysRemaining=2 matches offset=3)
        $evaluator = app(SubscriptionReminderEvaluatorService::class);
        $firstReport = $evaluator->evaluateAll(false, false);
        $this->assertGreaterThan(0, $firstReport['dispatched_count']);

        // Renew subscription via API
        $renewResponse = $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/subscriptions/{$sub->id}/renew", [
                'amount_paid' => 16.50,
                'invoice_reference' => 'NC-2026-991',
                'notes' => 'تجديد تلقائي لمدة سنة',
            ]);

        $renewResponse->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::ACTIVE->value);

        $expectedNewExpiry = Carbon::parse($oldExpiry)->addMonthsNoOverflow(12)->toDateString();
        $this->assertSame($expectedNewExpiry, $renewResponse->json('data.next_expiry_date'));
        $this->assertDatabaseHas('subscription_renewals', [
            'subscription_id' => $sub->id,
            'previous_expiry_date' => $oldExpiry,
            'new_expiry_date' => $expectedNewExpiry,
            'invoice_reference' => 'NC-2026-991',
        ]);

        // Verify this subscription is no longer due for alert after renewal (~367 days left)
        $afterRenew = $evaluator->evaluateAll(true, false);
        $renewedItemDue = collect($afterRenew['items'])->firstWhere('subscription_id', $sub->id);
        $this->assertNull($renewedItemDue);
    }

    public function test_overdue_subscription_escalates_during_grace_period(): void
    {
        Mail::fake();
        Notification::fake();

        $sub = Subscription::create([
            'name' => 'SSL Cert',
            'category' => 'ssl',
            'provider_name' => 'DigiCert',
            'amount' => 99,
            'currency' => 'USD',
            'billing_cycle' => 'annual',
            'start_date' => Carbon::today()->subYear()->toDateString(),
            'next_expiry_date' => Carbon::today()->subDays(2)->toDateString(),
            'status' => SubscriptionStatus::ACTIVE->value,
            'grace_period_days' => 5,
            'channels' => ['email'],
            'reminder_days_before' => [14, 7, 0],
            'notify_emails' => ['sec@octomedia.com'],
            'created_by' => $this->manager->id,
        ]);

        $this->artisan('subscriptions:check-expiries')->assertExitCode(0);

        $sub->refresh();
        $this->assertSame(SubscriptionStatus::EXPIRED, $sub->status);
        Mail::assertQueued(SubscriptionExpiryMail::class, 1);

        $this->assertDatabaseHas('subscription_reminder_logs', [
            'subscription_id' => $sub->id,
            'days_before' => -2,
            'channel' => NotificationChannel::EMAIL->value,
            'urgency_level' => 'overdue',
            'status' => 'sent',
        ]);
    }
}
