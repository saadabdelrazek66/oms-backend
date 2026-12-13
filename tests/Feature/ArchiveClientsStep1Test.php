<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\User;
use App\Modules\Archive\Models\ArchiveFolder;
use App\Modules\Finance\Services\ClientLedgerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ArchiveClientsStep1Test extends TestCase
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
            'name' => 'المدير المسئول',
            'role' => Role::MANAGER,
        ]);
    }

    public function test_clients_table_has_archive_columns_and_system_folder(): void
    {
        foreach (['archived_at', 'archived_by', 'archive_reason', 'is_auto_archived', 'archive_folder_id'] as $col) {
            $this->assertTrue(Schema::hasColumn('clients', $col), "Missing column {$col} on clients");
        }

        $folders = ArchiveFolder::ensureSystemFolders();
        $this->assertTrue($folders->has('clients'));
        $this->assertSame('العملاء والشركات', $folders->get('clients')->name);
    }

    public function test_archive_and_restore_client_lifecycle_hides_from_operational_lists_while_preserving_history(): void
    {
        $this->actingAs($this->manager);

        $activeClient = Client::create([
            'name' => 'شركة الأفق النشطة',
            'phones' => ['01000000011'],
            'emails' => ['active@horizon.test'],
            'sales_rep_id' => $this->manager->id,
        ]);

        $targetClient = Client::create([
            'name' => 'شركة البدر السابقة',
            'phones' => ['01000000022'],
            'emails' => ['old@badr.test'],
            'sales_rep_id' => $this->manager->id,
        ]);

        // Historical plan tied to client before archiving
        ContentPlan::create([
            'name' => 'خطة سابقة للعميل',
            'client_id' => $targetClient->id,
            'plan_type' => 'monthly',
            'status' => 'completed',
            'planned_delivery_date' => '2026-11-25',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
        ]);

        // Prime options cache BEFORE archiving
        $preOpts = $this->getJson('/api/clients/options');
        $preOpts->assertOk();
        $preIds = collect($preOpts->json('data'))->pluck('id')->all();
        $this->assertContains($targetClient->id, $preIds);

        // 1. Archive target client
        $archiveResp = $this->postJson('/api/archive/items/archive', [
            'module_key' => 'clients',
            'id' => $targetClient->id,
            'reason' => 'انتهاء التعاقد السنوي',
        ]);
        $archiveResp->assertOk();
        $this->assertSame(1, $archiveResp->json('archived_count'));

        $targetClient->refresh();
        $this->assertTrue($targetClient->isArchived());
        $this->assertSame('انتهاء التعاقد السنوي', $targetClient->archive_reason);

        // 2. Active endpoints immediately hide archived client (cache invalidated!)
        $postOpts = $this->getJson('/api/clients/options');
        $postOpts->assertOk();
        $postOptIds = collect($postOpts->json('data'))->pluck('id')->all();
        $this->assertContains($activeClient->id, $postOptIds);
        $this->assertNotContains($targetClient->id, $postOptIds);

        $indexResp = $this->getJson('/api/clients');
        $indexResp->assertOk();
        $indexIds = collect($indexResp->json('data'))->pluck('id')->all();
        $this->assertContains($activeClient->id, $indexIds);
        $this->assertNotContains($targetClient->id, $indexIds);

        // 3. Historical ContentPlan & ClientLedger still work safely
        $this->assertSame(1, $targetClient->contentPlans()->count());
        $ledger = app(ClientLedgerService::class)->getClientLedger($targetClient->id);
        $this->assertSame($targetClient->id, $ledger['client']['id']);

        // 4. Stats & Archive browse include clients folder and serialized archived client
        $statsResp = $this->getJson('/api/archive/stats');
        $statsResp->assertOk();
        $this->assertGreaterThanOrEqual(1, (int) $statsResp->json('counts.clients'));

        $clientsFolder = ArchiveFolder::where('module_key', 'clients')->where('is_system', true)->firstOrFail();
        $browseResp = $this->getJson("/api/archive/browse?folder_id={$clientsFolder->id}&search=" . urlencode('البدر'));
        $browseResp->assertOk();
        $items = collect($browseResp->json('items'));
        $found = $items->firstWhere('uid', "clients:{$targetClient->id}");
        $this->assertNotNull($found);
        $this->assertSame('شركة البدر السابقة', $found['title']);
        $this->assertSame('client', $found['item_type']);
        $this->assertStringContainsString('01000000022', $found['subtitle']);

        // 5. Restore client -> reappears immediately in /api/clients and /api/clients/options
        $restoreResp = $this->postJson('/api/archive/items/restore', [
            'module_key' => 'clients',
            'id' => $targetClient->id,
        ]);
        $restoreResp->assertOk();
        $this->assertSame(1, $restoreResp->json('restored_count'));

        $this->assertFalse($targetClient->fresh()->isArchived());

        $restoredOpts = $this->getJson('/api/clients/options');
        $restoredIds = collect($restoredOpts->json('data'))->pluck('id')->all();
        $this->assertContains($targetClient->id, $restoredIds);
    }
}
