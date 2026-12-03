<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ClientVaultPinRecoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $pdo = DB::connection()->getPdo();
        if (DB::connection()->getDriverName() === 'sqlite' && method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'), 0);
        }
    }

    public function test_setup_pin_generates_six_hidden_recovery_codes_and_prevents_silent_overwrite(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'password' => Hash::make('ManagerPass!99'),
        ]);
        Sanctum::actingAs($manager);

        $setupRes = $this->postJson('/api/vault/setup-pin', ['pin' => '1234']);
        $setupRes->assertOk()
            ->assertJsonPath('recovery_codes_remaining', 6)
            ->assertJsonCount(6, 'recovery_codes');

        $codes = $setupRes->json('recovery_codes');
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^OCTO-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{4}-[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{4}$/', $code);
        }

        // Sensitive vault fields MUST stay hidden from serialized User model
        $userArray = $manager->fresh()->toArray();
        $this->assertArrayNotHasKey('vault_pin', $userArray);
        $this->assertArrayNotHasKey('vault_recovery_codes', $userArray);

        // Calling setup-pin again when PIN already exists must be blocked (422)
        $this->postJson('/api/vault/setup-pin', ['pin' => '9999'])
            ->assertStatus(422);

        $this->getJson('/api/vault/status')
            ->assertOk()
            ->assertJsonPath('has_pin', true)
            ->assertJsonPath('has_recovery_codes', true)
            ->assertJsonPath('recovery_codes_remaining', 6);
    }

    public function test_manager_can_change_pin_and_reset_forgotten_pin_with_single_use_recovery_code(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'password' => Hash::make('StrongLogin!123'),
        ]);
        Sanctum::actingAs($manager);

        $setupRes = $this->postJson('/api/vault/setup-pin', ['pin' => '1122'])->assertOk();
        $recoveryCodes = $setupRes->json('recovery_codes');

        // 1. Change PIN rejects wrong password or identical PIN
        $this->postJson('/api/vault/change-pin', [
            'current_password' => 'WrongPass',
            'current_pin' => '1122',
            'new_pin' => '3344',
            'new_pin_confirmation' => '3344',
        ])->assertStatus(422)->assertJsonValidationErrors(['current_password']);

        $this->postJson('/api/vault/change-pin', [
            'current_password' => 'StrongLogin!123',
            'current_pin' => '1122',
            'new_pin' => '1122',
            'new_pin_confirmation' => '1122',
        ])->assertStatus(422)->assertJsonValidationErrors(['new_pin']);

        // 2. Valid Change PIN succeeds -> old PIN fails, new PIN succeeds
        $this->postJson('/api/vault/change-pin', [
            'current_password' => 'StrongLogin!123',
            'current_pin' => '1122',
            'new_pin' => '3344',
            'new_pin_confirmation' => '3344',
        ])->assertOk();

        $this->postJson('/api/vault/verify-pin', ['pin' => '1122'])->assertForbidden();
        $this->postJson('/api/vault/verify-pin', ['pin' => '3344'])->assertOk();

        // 3. Reset PIN: wrong password does NOT burn recovery code
        $firstCode = $recoveryCodes[0];
        $this->postJson('/api/vault/reset-pin', [
            'current_password' => 'BadPassword!',
            'recovery_code' => $firstCode,
            'new_pin' => '7788',
            'new_pin_confirmation' => '7788',
        ])->assertStatus(422)->assertJsonValidationErrors(['current_password']);

        $this->getJson('/api/vault/status')->assertJsonPath('recovery_codes_remaining', 6);

        // 4. Valid Reset PIN (even lowercase without dashes) resets PIN and burns code
        $compactLowerCode = strtolower(str_replace('-', '', $firstCode));
        $this->postJson('/api/vault/reset-pin', [
            'current_password' => 'StrongLogin!123',
            'recovery_code' => $compactLowerCode,
            'new_pin' => '7788',
            'new_pin_confirmation' => '7788',
        ])->assertOk()->assertJsonPath('recovery_codes_remaining', 5);

        // Old PIN stops working; new PIN works
        $this->postJson('/api/vault/verify-pin', ['pin' => '3344'])->assertForbidden();
        $this->postJson('/api/vault/verify-pin', ['pin' => '7788'])->assertOk();

        // Reusing burned code is rejected (422)
        $this->postJson('/api/vault/reset-pin', [
            'current_password' => 'StrongLogin!123',
            'recovery_code' => $firstCode,
            'new_pin' => '9900',
            'new_pin_confirmation' => '9900',
        ])->assertStatus(422)->assertJsonValidationErrors(['recovery_code']);

        // 5. Regenerating recovery codes invalidates unused previous codes
        $regenRes = $this->postJson('/api/vault/recovery-codes/regenerate', [
            'current_password' => 'StrongLogin!123',
        ])->assertOk()->assertJsonPath('recovery_codes_remaining', 6);

        $newCodes = $regenRes->json('recovery_codes');
        $unusedOldCode = $recoveryCodes[1];

        $this->postJson('/api/vault/reset-pin', [
            'current_password' => 'StrongLogin!123',
            'recovery_code' => $unusedOldCode,
            'new_pin' => '5566',
            'new_pin_confirmation' => '5566',
        ])->assertStatus(422)->assertJsonValidationErrors(['recovery_code']);

        // New code works cleanly
        $this->postJson('/api/vault/reset-pin', [
            'current_password' => 'StrongLogin!123',
            'recovery_code' => $newCodes[0],
            'new_pin' => '5566',
            'new_pin_confirmation' => '5566',
        ])->assertOk()->assertJsonPath('recovery_codes_remaining', 5);

        // Audit trail must exist without leaking secrets
        $logs = Activity::where('log_name', 'ClientVaultSecurity')->get();
        $this->assertGreaterThanOrEqual(4, $logs->count());
        $serializedLogs = json_encode($logs->toArray());
        $this->assertStringNotContainsString('StrongLogin!123', $serializedLogs);
        $this->assertStringNotContainsString($newCodes[0], $serializedLogs);
        $this->assertStringNotContainsString('5566', $serializedLogs);
    }

    public function test_verify_pin_rate_limits_brute_force_and_blocks_unauthorized_employees(): void
    {
        $employee = User::factory()->create(['role' => Role::EMPLOYEE]);
        Sanctum::actingAs($employee);
        $this->postJson('/api/vault/reset-pin', [
            'current_password' => 'x',
            'recovery_code' => 'OCTO-AAAA-BBBB',
            'new_pin' => '1234',
            'new_pin_confirmation' => '1234',
        ])->assertForbidden();

        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('4321'),
        ]);
        Sanctum::actingAs($manager);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/vault/verify-pin', ['pin' => '0000'])->assertForbidden();
        }

        // 6th attempt must trigger 429 Too Many Requests
        $this->postJson('/api/vault/verify-pin', ['pin' => '4321'])
            ->assertStatus(429);
    }
}
