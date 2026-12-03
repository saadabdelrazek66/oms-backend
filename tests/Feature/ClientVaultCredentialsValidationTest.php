<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ClientCredential;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ClientVaultCredentialsValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $pdo = DB::connection()->getPdo();
        if (DB::connection()->getDriverName() === 'sqlite' && method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'), 0);
        }
    }

    public function test_credential_requires_email_or_username_and_validates_optional_phone_and_backup_email(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('4321'),
        ]);
        $client = Client::create(['name' => 'Vault Validation Client']);
        Sanctum::actingAs($manager);

        // 1. Missing both email and username must fail
        $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'Facebook',
                'password' => 'StrongPass123',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'username']);

        // 2. Providing ONLY email (username null) succeeds
        $emailOnlyRes = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'Facebook',
                'email' => 'owner@brand.com',
                'password' => 'Pass#111',
            ]);
        $emailOnlyRes->assertCreated()
            ->assertJsonPath('data.email', 'owner@brand.com')
            ->assertJsonPath('data.username', null);

        // 3. Providing ONLY username (email null) succeeds
        $usernameOnlyRes = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'Instagram',
                'username' => 'brand_handle',
                'password' => 'Pass#123',
            ]);
        $usernameOnlyRes->assertCreated()
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.username', 'brand_handle');

        // 4. Optional backup_email (cannot match primary email or be malformed) & optional phone (must be valid digits)
        $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'TikTok',
                'email' => 'tiktok@brand.com',
                'username' => 'brand_official',
                'backup_email' => 'TIKTOK@brand.com',
                'phone' => 'abc12',
                'password' => 'Pass#222',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['backup_email', 'phone']);

        // 5. Full valid credential with separate email, username, backup_email, and phone succeeds & decrypts in index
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

        // 6. Encrypted vault index includes email, username, backup_email, phone
        $indexRes = $this->withHeaders(['X-Vault-Pin' => '4321'])->getJson('/api/vault/clients')->assertOk();
        $key = env('VAULT_SECRET_KEY', 'OctoSpaceSecureVaultKey2026!@#$*');
        $decrypted = openssl_decrypt(
            base64_decode($indexRes->json('payload')),
            'aes-256-cbc',
            $key,
            OPENSSL_RAW_DATA,
            base64_decode($indexRes->json('iv'))
        );
        $clients = json_decode((string) $decrypted, true);
        $row = collect($clients)->firstWhere('id', $client->id);
        $tiktok = collect($row['credentials'] ?? [])->firstWhere('platform', 'TikTok');

        $this->assertNotNull($tiktok);
        $this->assertSame('tiktok@brand.com', $tiktok['email']);
        $this->assertSame('brand_official', $tiktok['username']);
        $this->assertSame('recovery@brand.com', $tiktok['backup_email']);
        $this->assertSame('+20 101 234 5678', $tiktok['phone']);
    }

    public function test_duplicate_email_or_username_on_same_platform_is_rejected_and_update_ignores_self(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('4321'),
        ]);
        $client = Client::create(['name' => 'Duplicate Check Client']);
        Sanctum::actingAs($manager);

        $created = $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'Google Ads',
                'email' => 'ads@brand.com',
                'username' => 'ads_mgr',
                'password' => 'Secret99',
            ])->assertCreated();

        $credId = $created->json('data.id');

        // Duplicate email on same platform
        $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->postJson("/api/vault/clients/{$client->id}/credentials", [
                'platform' => 'google ads',
                'email' => 'ADS@brand.com',
                'password' => 'Secret88',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email']);

        // Updating self with same email & adding phone/backup_email succeeds
        $this->withHeaders(['X-Vault-Pin' => '4321'])
            ->putJson("/api/vault/credentials/{$credId}", [
                'platform' => 'Google Ads',
                'email' => 'ads@brand.com',
                'username' => 'ads_mgr',
                'backup_email' => 'backup@brand.com',
                'phone' => '01012345678',
                'password' => 'Secret99',
            ])
            ->assertOk()
            ->assertJsonPath('data.phone', '01012345678')
            ->assertJsonPath('data.backup_email', 'backup@brand.com');

        $this->assertSame(1, ClientCredential::where('client_id', $client->id)->count());
    }
}
