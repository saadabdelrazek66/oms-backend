<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\Role;
use App\Models\User;
use App\Modules\Subscriptions\Models\Subscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SubscriptionValidationTest extends TestCase
{
    use DatabaseTransactions;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        $this->manager = User::factory()->create(['role' => Role::MANAGER]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Domain octomedia.com',
            'category' => 'domain',
            'provider_name' => 'Cloudflare',
            'domain_or_identifier' => 'octomedia.com',
            'management_url' => 'https://dash.cloudflare.com',
            'account_email' => 'ops@octomedia.com',
            'amount' => 19.99,
            'currency' => 'USD',
            'billing_cycle' => 'annual',
            'start_date' => '2026-01-01',
            'next_expiry_date' => '2027-01-01',
            'channels' => ['email', 'browser', 'system'],
            'reminder_days_before' => [30, 14, 7, 3, 1, 0],
            'notify_user_ids' => [$this->manager->id],
            'notify_emails' => ['billing@octomedia.com'],
        ], $overrides);
    }

    public function test_unauthenticated_and_unauthorized_requests_are_blocked(): void
    {
        $this->getJson('/api/subscriptions')->assertStatus(401);

        $employee = User::factory()->create(['role' => Role::EMPLOYEE]);
        $this->actingAs($employee, 'sanctum')
            ->postJson('/api/subscriptions', $this->validPayload())
            ->assertStatus(403);
    }

    public function test_rejects_inconsistent_dates_and_missing_custom_cycle_days(): void
    {
        $response = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/subscriptions', $this->validPayload([
                'billing_cycle' => 'custom_days',
                'custom_cycle_days' => null,
                'start_date' => '2026-06-01',
                'next_expiry_date' => '2026-05-01',
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['next_expiry_date', 'custom_cycle_days']);
    }

    public function test_rejects_duplicate_negative_or_out_of_cycle_reminder_offsets(): void
    {
        $duplicate = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/subscriptions', $this->validPayload([
                'reminder_days_before' => [7, 7, 1],
            ]));
        $duplicate->assertStatus(422)->assertJsonValidationErrors(['reminder_days_before']);

        $exceedsMonthlyCycle = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/subscriptions', $this->validPayload([
                'billing_cycle' => 'monthly',
                'reminder_days_before' => [45, 7],
            ]));
        $exceedsMonthlyCycle->assertStatus(422)->assertJsonValidationErrors(['reminder_days_before']);
    }

    public function test_rejects_invalid_emails_bad_domain_and_missing_recipients(): void
    {
        $response = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/subscriptions', $this->validPayload([
                'category' => 'domain',
                'domain_or_identifier' => 'not a valid domain',
                'management_url' => 'javascript:alert(1)',
                'notify_emails' => ['invalid-email'],
                'notify_user_ids' => [],
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['domain_or_identifier', 'management_url', 'notify_emails']);

        $noRecipients = $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/subscriptions', $this->validPayload([
                'notify_user_ids' => [],
                'notify_emails' => [],
            ]));

        $noRecipients->assertStatus(422)
            ->assertJsonValidationErrors(['notify_user_ids']);
    }

    public function test_partial_patch_update_enforces_cross_field_validation_and_invalid_renew_date(): void
    {
        $sub = Subscription::create($this->validPayload(['created_by' => $this->manager->id]));

        $this->actingAs($this->manager, 'sanctum')
            ->patchJson("/api/subscriptions/{$sub->id}", [
                'next_expiry_date' => '2025-12-01',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['next_expiry_date']);

        $this->actingAs($this->manager, 'sanctum')
            ->postJson("/api/subscriptions/{$sub->id}/renew", [
                'new_expiry_date' => '2027-01-01',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_expiry_date']);
    }
}
