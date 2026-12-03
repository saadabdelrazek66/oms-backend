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
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class ClientVaultExportTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $pdo = DB::connection()->getPdo();
        if (DB::connection()->getDriverName() === 'sqlite' && method_exists($pdo, 'sqliteCreateFunction')) {
            $pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'), 0);
        }
    }

    private function loadWorkbookFromBinary(string $binary): Spreadsheet
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'vault_export_test_') . '.xlsx';
        file_put_contents($tmpPath, $binary);

        try {
            return IOFactory::load($tmpPath);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_export_enforces_permissions_pin_and_validation_rules(): void
    {
        $employee = User::factory()->create(['role' => Role::EMPLOYEE]);
        Sanctum::actingAs($employee);
        $this->postJson('/api/vault/export-excel', ['scope' => 'all'])->assertForbidden();

        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('2468'),
        ]);
        Sanctum::actingAs($manager);

        $emptyClient = Client::create(['name' => 'No Credentials Client']);

        // Missing PIN header fails 403
        $this->postJson('/api/vault/export-excel', ['scope' => 'all'])->assertForbidden();

        // Wrong PIN header fails 403
        $this->withHeaders(['X-Vault-Pin' => '0000'])
            ->postJson('/api/vault/export-excel', ['scope' => 'all'])
            ->assertForbidden();

        // No credentials in DB -> 422
        $this->withHeaders(['X-Vault-Pin' => '2468'])
            ->postJson('/api/vault/export-excel', ['scope' => 'all'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['scope']);

        // Selected client has 0 credentials -> 422
        $this->withHeaders(['X-Vault-Pin' => '2468'])
            ->postJson('/api/vault/export-excel', [
                'scope' => 'clients',
                'client_ids' => [$emptyClient->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['client_ids']);

        // Credential does not belong to specified client_id -> 422
        $otherClient = Client::create(['name' => 'Other Client']);
        $otherCred = $otherClient->credentials()->create([
            'platform' => 'Facebook',
            'email' => 'fb@other.test',
            'password' => 'Pass1234',
        ]);

        $this->withHeaders(['X-Vault-Pin' => '2468'])
            ->postJson('/api/vault/export-excel', [
                'scope' => 'credentials',
                'client_id' => $emptyClient->id,
                'credential_ids' => [$otherCred->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credential_ids']);
    }

    public function test_export_all_selected_clients_and_selected_credentials_produce_clean_structured_excel(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('1357'),
        ]);
        Sanctum::actingAs($manager);

        $clientA = Client::create([
            'name' => 'شركة ألفا للتجارة',
            'phones' => [['number' => '01025361445', 'has_whatsapp' => false]],
            'emails' => ['contact@alpha.test'],
        ]);
        $credA1 = $clientA->credentials()->create([
            'platform' => 'Facebook',
            'login_url' => 'https://business.facebook.com',
            'email' => 'fb@alpha.test',
            'username' => 'alpha_fb',
            'phone' => '01099887766',
            'backup_email' => 'recovery@alpha.test',
            'password' => '=1+1@Pass007', // Formula-like password must remain explicit literal string
            'two_factor_notes' => 'Authenticator App',
        ]);
        $credA2 = $clientA->credentials()->create([
            'platform' => 'Instagram',
            'username' => 'alpha_ig',
            'password' => 'IgPass#99',
        ]);

        $clientB = Client::create([
            'name' => 'مؤسسة بيتا الرقمية',
            'phones' => ['01122334455'],
            'emails' => ['hello@beta.test'],
        ]);
        $clientB->credentials()->create([
            'platform' => 'Hostinger',
            'email' => 'host@beta.test',
            'password' => 'Host!Pass',
        ]);

        // 1. Export ALL clients in one workbook -> 2 sheets (Unified Master Sheet + Summary Sheet)
        $resAll = $this->withHeaders(['X-Vault-Pin' => '1357'])
            ->post('/api/vault/export-excel', ['scope' => 'all']);

        $resAll->assertOk();
        $this->assertStringContainsString(
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            (string) $resAll->headers->get('Content-Type')
        );

        $wbAll = $this->loadWorkbookFromBinary($resAll->streamedContent());
        $this->assertSame(['سجل الحسابات الموحد', 'ملخص العملاء والمنصات'], $wbAll->getSheetNames());

        $master = $wbAll->getSheet(0);
        // Header row 8 -> ordered by client name: 'شركة ألفا للتجارة' (rows 9-10), 'مؤسسة بيتا الرقمية' (row 11)
        $this->assertSame('شركة ألفا للتجارة', $master->getCell('B9')->getValue());
        $this->assertSame('شركة ألفا للتجارة', $master->getCell('B10')->getValue());
        $this->assertSame('مؤسسة بيتا الرقمية', $master->getCell('B11')->getValue());
        $this->assertStringContainsString('01025361445', (string) $master->getCell('C9')->getValue());
        $this->assertStringNotContainsString('has_whatsapp', (string) $master->getCell('C9')->getValue());

        // Formula injection protection & preserved leading zero phone
        $this->assertSame('01099887766', $master->getCell('H9')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $master->getCell('H9')->getDataType());
        $this->assertSame('=1+1@Pass007', $master->getCell('J9')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $master->getCell('J9')->getDataType());

        // Summary sheet row counts (Alpha = row 5 -> 2 accounts, Beta = row 6 -> 1 account)
        $summarySheet = $wbAll->getSheet(1);
        $this->assertSame('2', (string) $summarySheet->getCell('E5')->getValue());
        $this->assertSame('1', (string) $summarySheet->getCell('E6')->getValue());

        // Audit log must exist and NEVER store plaintext passwords
        $audit = Activity::where('log_name', 'ClientVaultExport')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame(2, $audit->properties['clients_count']);
        $this->assertSame(3, $audit->properties['credentials_count']);
        $this->assertStringNotContainsString('=1+1@Pass007', json_encode($audit->toArray()));

        // 2. Export SINGLE selected client -> 1 dedicated sheet containing only that client
        $resSingle = $this->withHeaders(['X-Vault-Pin' => '1357'])
            ->post('/api/vault/export-excel', [
                'scope' => 'clients',
                'client_ids' => [$clientB->id],
            ]);
        $resSingle->assertOk();
        $wbSingle = $this->loadWorkbookFromBinary($resSingle->streamedContent());
        $this->assertSame(['حسابات العميل'], $wbSingle->getSheetNames());
        $this->assertSame('Hostinger', $wbSingle->getSheet(0)->getCell('B9')->getValue());
        $this->assertNull($wbSingle->getSheet(0)->getCell('B10')->getValue());

        // 3. Export SELECTED CREDENTIALS of Client A (only credA1, excluding credA2)
        $resCreds = $this->withHeaders(['X-Vault-Pin' => '1357'])
            ->post('/api/vault/export-excel', [
                'scope' => 'credentials',
                'client_id' => $clientA->id,
                'credential_ids' => [$credA1->id],
            ]);
        $resCreds->assertOk();
        $wbCreds = $this->loadWorkbookFromBinary($resCreds->streamedContent());
        $this->assertSame(['حسابات العميل'], $wbCreds->getSheetNames());
        $this->assertSame('Facebook', $wbCreds->getSheet(0)->getCell('B9')->getValue());
        $this->assertSame('recovery@alpha.test', $wbCreds->getSheet(0)->getCell('G9')->getValue());
        $this->assertNull($wbCreds->getSheet(0)->getCell('B10')->getValue());
    }
}
