<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ClientCredential;
use App\Models\User;
use App\Models\VaultPlatform;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientVaultPlatformsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_vault_platforms_returns_seeded_catalog_and_allows_creating_custom_platform(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('1234'),
        ]);

        Sanctum::actingAs($manager);

        $listRes = $this->getJson('/api/vault/platforms');
        $listRes->assertOk();

        $names = collect($listRes->json('data'))->pluck('name')->all();
        $this->assertContains('Facebook', $names);
        $this->assertContains('Hostinger', $names);
        $this->assertContains('Shopify', $names);

        // Add custom platform
        $createRes = $this->withHeaders(['X-Vault-Pin' => '1234'])
            ->postJson('/api/vault/platforms', ['name' => '  CustomCRM   Portal  ']);
        $createRes->assertCreated()
            ->assertJsonPath('data.name', 'CustomCRM Portal')
            ->assertJsonPath('already_exists', false);

        // Case-insensitive duplicate check returns existing record instead of duplicating
        $dupRes = $this->withHeaders(['X-Vault-Pin' => '1234'])
            ->postJson('/api/vault/platforms', ['name' => 'customcrm portal']);
        $dupRes->assertOk()
            ->assertJsonPath('data.name', 'CustomCRM Portal')
            ->assertJsonPath('already_exists', true);

        $this->assertSame(
            1,
            VaultPlatform::whereRaw('LOWER(name) = ?', ['customcrm portal'])->count()
        );
    }

    public function test_storing_credential_automatically_registers_missing_platform_and_normalizes_existing(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('5678'),
        ]);
        $client = Client::create(['name' => 'Vault Test Client']);

        Sanctum::actingAs($manager);

        // Submitting lowercase existing catalog platform normalizes to canonical casing
        $resExisting = $this->withHeaders(['X-Vault-Pin' => '5678'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => '  facebook ',
                'username' => 'client@fb.com',
                'password' => 'Secret!123',
            ]);
        $resExisting->assertCreated()
            ->assertJsonPath('data.platform', 'Facebook');

        // Submitting brand-new platform auto-adds it to vault_platforms
        $resNew = $this->withHeaders(['X-Vault-Pin' => '5678'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'Kajabi Pro',
                'username' => 'owner@kajabi.test',
                'password' => 'Secret!456',
            ]);
        $resNew->assertCreated()
            ->assertJsonPath('data.platform', 'Kajabi Pro');

        $this->assertDatabaseHas('vault_platforms', ['name' => 'Kajabi Pro']);

        $credId = $resNew->json('data.id');
        $updateRes = $this->withHeaders(['X-Vault-Pin' => '5678'])
            ->putJson("/api/vault/credentials/{$credId}", [
                'platform' => 'kajabi pro',
                'username' => 'owner@kajabi.test',
                'password' => 'Secret!789',
            ]);
        $updateRes->assertOk()
            ->assertJsonPath('data.platform', 'Kajabi Pro');

        $this->assertSame('Kajabi Pro', ClientCredential::find($credId)?->platform);
    }

    public function test_employee_without_vault_permission_cannot_access_platforms(): void
    {
        $employee = User::factory()->create(['role' => Role::EMPLOYEE]);
        Sanctum::actingAs($employee);

        $this->getJson('/api/vault/platforms')->assertForbidden();
        $this->postJson('/api/vault/platforms', ['name' => 'TestPlatform'])->assertForbidden();
    }

    public function test_strict_credential_validation_rules_and_two_char_password_support(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('4321'),
        ]);
        $client = Client::create(['name' => 'Strict Vault Client']);
        Sanctum::actingAs($manager);

        // 1. Invalid platform characters, incomplete URL, bad email username, whitespace password
        $badRes = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => '$$$',
                'login_url' => 'https://localhost-invalid',
                'username' => 'bad@email',
                'password' => '   ',
            ]);
        $badRes->assertStatus(422)
            ->assertJsonValidationErrors(['platform', 'login_url', 'username', 'password']);

        // 2. Real existing 2-character password is accepted once submitted (no forced complexity rules)
        $shortPwdRes = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'Instagram',
                'login_url' => 'https://www.instagram.com/accounts/login/',
                'username' => 'client@brand.com',
                'password' => 'ab',
            ]);
        $shortPwdRes->assertCreated();
        $this->assertSame('ab', $shortPwdRes->json('data.password'));

        // 3. Duplicate credential (same client + platform + username case-insensitively) is rejected
        $dupCredRes = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'instagram',
                'username' => 'CLIENT@brand.com',
                'password' => 'AnotherPass',
            ]);
        $dupCredRes->assertStatus(422)
            ->assertJsonValidationErrors(['username']);

        // 4. Missing both email and username fails; providing ONLY email or ONLY username succeeds;
        //    phone & backup_email are optional and validated cleanly when provided.
        $missingBothRes = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'Facebook',
                'password' => 'StrongPass123',
            ]);
        $missingBothRes->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'username']);

        $emailOnlyRes = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'Facebook',
                'email' => 'owner@brand.com',
                'password' => 'Pass#111',
            ]);
        $emailOnlyRes->assertCreated()
            ->assertJsonPath('data.email', 'owner@brand.com')
            ->assertJsonPath('data.username', null);

        $badOptionalRes = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'TikTok',
                'email' => 'tiktok@brand.com',
                'username' => 'brand_official',
                'backup_email' => 'TIKTOK@brand.com',
                'phone' => 'abc12',
                'password' => 'Pass#222',
            ]);
        $badOptionalRes->assertStatus(422)
            ->assertJsonValidationErrors(['backup_email', 'phone']);

        $fullRes = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'TikTok',
                'email' => 'tiktok@brand.com',
                'username' => 'brand_official',
                'backup_email' => 'recovery@brand.com',
                'phone' => '+20 101 234 5678',
                'password' => 'Pass#222',
            ]);
        $fullRes->assertCreated()
            ->assertJsonPath('data.email', 'tiktok@brand.com')
            ->assertJsonPath('data.username', 'brand_official')
            ->assertJsonPath('data.backup_email', 'recovery@brand.com')
            ->assertJsonPath('data.phone', '+20 101 234 5678');
    }
}
