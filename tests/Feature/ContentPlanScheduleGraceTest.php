<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ContentPlanScheduleGraceTest extends TestCase
{
    use DatabaseTransactions;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_grace_period_depends_on_plan_creation_date_vs_start_date(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $reviewer = User::factory()->create(['role' => Role::EMPLOYEE]);
        $executor = User::factory()->create(['role' => Role::EMPLOYEE]);
        $client = Client::create(['name' => 'Creation Grace Client ' . uniqid()]);

        Sanctum::actingAs($manager);

        $basePayload = [
            'client_id' => $client->id,
            'plan_type' => 'Content Marketing Plan',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'requires_review' => true,
            'responsible_ids' => [$manager->id],
            'reviewer_ids' => [$reviewer->id],
            'executor_ids' => [$executor->id],
        ];

        // ============================================================
        // Scenario 1: Created WELL BEFORE month start (Nov 15 for Dec 1) -> ZERO grace!
        // Must deliver strictly before Dec 1 (<= Nov 30 23:59).
        // ============================================================
        Carbon::setTestNow(Carbon::parse('2026-11-15 10:00:00'));

        $this->postJson('/api/content-plans', array_merge($basePayload, [
            'planned_initial_delivery_date' => '2026-11-26 12:00:00',
            'planned_review_date' => '2026-11-28 15:00:00',
            'planned_delivery_date' => '2026-11-30 23:00:00',
        ]))->assertStatus(201);

        $this->postJson('/api/content-plans', array_merge($basePayload, [
            'planned_initial_delivery_date' => '2026-11-28 12:00:00',
            'planned_review_date' => '2026-11-30 15:00:00',
            'planned_delivery_date' => '2026-12-01 10:00:00',
        ]))->assertStatus(422)
            ->assertJsonValidationErrors(['planned_delivery_date']);

        // ============================================================
        // Scenario 2: Created RIGHT BEFORE month start (Nov 28 for Dec 1)
        // Nov 28 + 5 days = Dec 3 23:59 -> Dec 3 allowed, Dec 4 rejected!
        // ============================================================
        Carbon::setTestNow(Carbon::parse('2026-11-28 14:00:00'));

        $this->postJson('/api/content-plans', array_merge($basePayload, [
            'planned_initial_delivery_date' => '2026-12-01 10:00:00',
            'planned_review_date' => '2026-12-02 15:00:00',
            'planned_delivery_date' => '2026-12-03 20:00:00',
        ]))->assertStatus(201);

        $this->postJson('/api/content-plans', array_merge($basePayload, [
            'planned_initial_delivery_date' => '2026-12-01 10:00:00',
            'planned_review_date' => '2026-12-02 15:00:00',
            'planned_delivery_date' => '2026-12-04 09:00:00',
        ]))->assertStatus(422)
            ->assertJsonValidationErrors(['planned_delivery_date']);

        // ============================================================
        // Scenario 3: Created LATE on Dec 8 for a Dec 1..Dec 31 plan!
        // Grace starts from Dec 8 -> max allowed delivery = Dec 13 23:59!
        // ============================================================
        Carbon::setTestNow(Carbon::parse('2026-12-08 11:00:00'));

        $latePlanRes = $this->postJson('/api/content-plans', array_merge($basePayload, [
            'planned_initial_delivery_date' => '2026-12-10 12:00:00',
            'planned_review_date' => '2026-12-11 16:00:00',
            'planned_delivery_date' => '2026-12-13 22:00:00',
        ]))->assertStatus(201);
        $latePlanId = (int) $latePlanRes->json('data.id');

        // Exceeding Dec 13 (Dec 14) -> 422
        $this->postJson('/api/content-plans', array_merge($basePayload, [
            'planned_initial_delivery_date' => '2026-12-10 12:00:00',
            'planned_review_date' => '2026-12-11 16:00:00',
            'planned_delivery_date' => '2026-12-14 00:05:00',
        ]))->assertStatus(422)
            ->assertJsonValidationErrors(['planned_delivery_date']);

        // Internal order inside Dec 8..Dec 13 grace window still strictly enforced
        $this->postJson('/api/content-plans', array_merge($basePayload, [
            'planned_initial_delivery_date' => '2026-12-10 12:00:00',
            'planned_review_date' => '2026-12-13 18:00:00',
            'planned_delivery_date' => '2026-12-12 12:00:00',
        ]))->assertStatus(422)
            ->assertJsonValidationErrors(['planned_review_date']);

        // ============================================================
        // Scenario 4: Duplicate on Dec 8 for Dec 1..31 also gets Dec 13 grace
        // ============================================================
        $this->postJson("/api/content-plans/{$latePlanId}/duplicate", [
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'planned_initial_delivery_date' => '2026-12-09 12:00:00',
            'planned_review_date' => '2026-12-11 15:00:00',
            'planned_delivery_date' => '2026-12-13 18:00:00',
        ])->assertStatus(201);
    }
}
