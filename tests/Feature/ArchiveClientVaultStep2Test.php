<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Requests\ExportClientVaultRequest;
use App\Models\Client;
use App\Models\ClientCredential;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Archive\Models\ArchiveFolder;
use App\Services\ClientVaultExcelExportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ArchiveClientVaultStep2Test extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $archiveOnlyEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        $this->manager = User::factory()->create([
            'name' => 'مدير الخزنة',
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('4321'),
            'vault_pin_updated_at' => now(),
        ]);

        $this->archiveOnlyEmployee = User::factory()->create([
            'name' => 'موظف الأرشيف',
            'role' => Role::EMPLOYEE,
            'has_custom_permissions' => true,
        ]);

        $archiveView = Permission::firstOrCreate(
            ['code' => 'archive.view'],
            ['name' => 'تصفح الأرشيف', 'module' => 'archive']
        );
        $archiveManage = Permission::firstOrCreate(
            ['code' => 'archive.manage'],
            ['name' => 'إدارة الأرشيف', 'module' => 'archive']
        );
        $this->archiveOnlyEmployee->permissions()->syncWithoutDetaching([$archiveView->id, $archiveManage->id]);
        $this->archiveOnlyEmployee->unsetRelation('permissions');
    }

    public function test_client_credentials_archive_schema_and_system_folder(): void
    {
        foreach (['archived_at', 'archived_by', 'archive_reason', 'is_auto_archived', 'archive_folder_id'] as $col) {
            $this->assertTrue(Schema::hasColumn('client_credentials', $col), "Missing column {$col}");
        }

        $folders = ArchiveFolder::ensureSystemFolders();
        $this->assertTrue($folders->has('client_credentials'));
        $this->assertSame('خزنة العملاء', $folders->get('client_credentials')->name);
    }

    public function test_vault_credentials_archive_security_no_secret_leak_and_rbca_enforcement(): void
    {
        $client = Client::create(['name' => 'عميل الخزنة السري']);
        $activeCred = ClientCredential::create([
            'client_id' => $client->id,
            'platform' => 'Instagram',
            'login_url' => 'https://instagram.com',
            'email' => 'ig@secret.test',
            'username' => 'ig_secret_user',
            'password' => 'SuperSecretPassword999!',
            'two_factor_notes' => '2FA-BACKUP-CODE-8877',
        ]);
        $targetCred = ClientCredential::create([
            'client_id' => $client->id,
            'platform' => 'Meta Business',
            'login_url' => 'https://business.facebook.com',
            'email' => 'meta@secret.test',
            'username' => 'meta_secret_user',
            'password' => 'UltraHiddenPass777!',
            'two_factor_notes' => 'TOP-SECRET-2FA-NOTE',
        ]);

        // 1. Non-vault employee CANNOT archive client_credentials (403)
        $this->actingAs($this->archiveOnlyEmployee);
        $deniedArchive = $this->postJson('/api/archive/items/archive', [
            'module_key' => 'client_credentials',
            'id' => $targetCred->id,
        ]);
        $deniedArchive->assertStatus(403);

        // 2. Manager archives the credential cleanly
        $this->actingAs($this->manager);
        $okArchive = $this->postJson('/api/archive/items/archive', [
            'module_key' => 'client_credentials',
            'id' => $targetCred->id,
            'reason' => 'انتهاء إدارة حساب ميتا',
        ]);
        $okArchive->assertOk();
        $this->assertSame(1, $okArchive->json('archived_count'));

        // 3. Archive browse as manager does NOT leak password, 2FA, username, or email
        $vaultFolder = ArchiveFolder::where('module_key', 'client_credentials')->where('is_system', true)->firstOrFail();
        $browseResp = $this->getJson("/api/archive/browse?folder_id={$vaultFolder->id}");
        $browseResp->assertOk();
        $rawJson = $browseResp->getContent();
        $this->assertStringNotContainsString('UltraHiddenPass777!', $rawJson);
        $this->assertStringNotContainsString('TOP-SECRET-2FA-NOTE', $rawJson);
        $this->assertStringNotContainsString('meta_secret_user', $rawJson);
        $this->assertStringNotContainsString('meta@secret.test', $rawJson);

        $item = collect($browseResp->json('items'))->firstWhere('uid', "client_credentials:{$targetCred->id}");
        $this->assertNotNull($item);
        $this->assertSame('Meta Business — عميل الخزنة السري', $item['title']);

        // 4. Non-vault employee browsing vault folder sees ZERO credential rows and CANNOT restore
        $this->actingAs($this->archiveOnlyEmployee);
        $nonVaultBrowse = $this->getJson("/api/archive/browse?folder_id={$vaultFolder->id}");
        $nonVaultBrowse->assertOk();
        $this->assertCount(0, $nonVaultBrowse->json('items'));

        $deniedRestore = $this->postJson('/api/archive/items/restore', [
            'module_key' => 'client_credentials',
            'id' => $targetCred->id,
        ]);
        $deniedRestore->assertStatus(403);

        // 5. Unlocked Vault index + Excel export exclude archived credentials
        $this->actingAs($this->manager);
        $vaultIndex = $this->withHeaders(['X-Vault-Pin' => '4321'])->getJson('/api/vault/clients');
        $vaultIndex->assertOk();
        $this->assertTrue((bool) $vaultIndex->json('encrypted'));

        $key = env('VAULT_SECRET_KEY', 'OctoSpaceSecureVaultKey2026!@#$*');
        $decryptedJson = openssl_decrypt(
            base64_decode((string) $vaultIndex->json('payload')),
            'aes-256-cbc',
            $key,
            OPENSSL_RAW_DATA,
            base64_decode((string) $vaultIndex->json('iv'))
        );
        $vaultClients = collect(json_decode((string) $decryptedJson, true));
        $vaultClientRow = $vaultClients->firstWhere('id', $client->id);
        $this->assertNotNull($vaultClientRow);
        $vaultCredIds = collect($vaultClientRow['credentials'] ?? [])->pluck('id')->all();
        $this->assertContains($activeCred->id, $vaultCredIds);
        $this->assertNotContains($targetCred->id, $vaultCredIds);

        $exportService = app(ClientVaultExcelExportService::class);
        $built = $exportService->buildWorkbook([
            'scope' => ExportClientVaultRequest::SCOPE_CLIENTS,
            'client_ids' => [$client->id],
        ], $this->manager);
        $this->assertSame(1, $built['meta']['credentials_count']);
        $sheetRowsJson = json_encode($built['spreadsheet']->getActiveSheet()->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Instagram', $sheetRowsJson);
        $this->assertStringNotContainsString('Meta Business', $sheetRowsJson);

        // 6. Manager restores credential -> appears back in Vault index & Excel export
        $restoreResp = $this->postJson('/api/archive/items/restore', [
            'module_key' => 'client_credentials',
            'id' => $targetCred->id,
        ]);
        $restoreResp->assertOk();
        $this->assertSame(1, $restoreResp->json('restored_count'));
        $this->assertFalse($targetCred->fresh()->isArchived());

        $rebuilt = $exportService->buildWorkbook([
            'scope' => ExportClientVaultRequest::SCOPE_CLIENTS,
            'client_ids' => [$client->id],
        ], $this->manager);
        $this->assertSame(2, $rebuilt['meta']['credentials_count']);
        $reSheetRowsJson = json_encode($rebuilt['spreadsheet']->getActiveSheet()->toArray(), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Instagram', $reSheetRowsJson);
        $this->assertStringContainsString('Meta Business', $reSheetRowsJson);
    }
}
