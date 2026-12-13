<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Archive\Models\ArchiveFolder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ArchiveFileManagerStep1Test extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $archiveManagerOnly;
    private User $plainEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        } else {
            $this->seed(\App\Modules\Archive\Database\Seeders\ArchivePermissionSeeder::class);
        }

        ArchiveFolder::ensureSystemFolders();

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'fm-manager@octomedia.test',
        ]);

        $this->archiveManagerOnly = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'email' => 'fm-archive-manage@octomedia.test',
            'has_custom_permissions' => true,
        ]);
        $managePermId = Permission::where('code', 'archive.manage')->value('id');
        if ($managePermId) {
            $this->archiveManagerOnly->permissions()->sync([$managePermId]);
        }

        $this->plainEmployee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'email' => 'fm-plain@octomedia.test',
            'has_custom_permissions' => true,
        ]);
        $this->plainEmployee->permissions()->sync([]);
    }

    public function test_tree_returns_recursive_item_counts_default_folders_and_breadcrumbs(): void
    {
        Sanctum::actingAs($this->manager);

        $clientsRoot = ArchiveFolder::where('module_key', 'clients')
            ->where('is_system', true)
            ->firstOrFail();

        $level1 = $this->postJson('/api/archive/folders', [
            'name' => 'قطاع العقارات',
            'parent_id' => $clientsRoot->id,
        ])->assertCreated();
        $level1Id = (int) $level1->json('data.id');

        $level2 = $this->postJson('/api/archive/folders', [
            'name' => 'عملاء 2026',
            'parent_id' => $level1Id,
        ])->assertCreated();
        $level2Id = (int) $level2->json('data.id');
        $this->assertCount(3, $level2->json('data.breadcrumbs'));

        $client = Client::create(['name' => 'شركة النخيل العقارية']);

        $archiveRes = $this->postJson('/api/archive/items/archive', [
            'module_key' => 'clients',
            'id' => $client->id,
            'folder_id' => $level2Id,
            'reason' => 'أرشفة في مجلد فرعي مخصص',
        ])->assertOk();

        $archiveRes->assertJsonPath('archived_count', 1)
            ->assertJsonPath('folder_id', $level2Id)
            ->assertJsonPath('folder.id', $level2Id)
            ->assertJsonPath('folder.name', 'عملاء 2026');
        $this->assertCount(3, $archiveRes->json('folder.breadcrumbs'));

        $treeRes = $this->getJson('/api/archive/tree')->assertOk();
        $this->assertTrue((bool) $treeRes->json('can_create_folders'));
        $this->assertSame($clientsRoot->id, (int) $treeRes->json('default_folders.clients'));

        $clientsNode = collect($treeRes->json('tree'))->firstWhere('id', $clientsRoot->id);
        $this->assertNotNull($clientsNode);
        $this->assertSame(0, (int) $clientsNode['direct_items_count']);
        $this->assertGreaterThanOrEqual(1, (int) $clientsNode['total_items_count']);

        $level1Node = collect($clientsNode['children'])->firstWhere('id', $level1Id);
        $this->assertNotNull($level1Node);
        $this->assertSame(0, (int) $level1Node['direct_items_count']);
        $this->assertSame(1, (int) $level1Node['total_items_count']);

        $level2Node = collect($level1Node['children'])->firstWhere('id', $level2Id);
        $this->assertNotNull($level2Node);
        $this->assertSame(1, (int) $level2Node['direct_items_count']);
        $this->assertSame(1, (int) $level2Node['total_items_count']);

        $browseRoot = $this->getJson("/api/archive/browse?folder_id={$clientsRoot->id}")->assertOk();
        $browseLevel1 = collect($browseRoot->json('folders'))->firstWhere('id', $level1Id);
        $this->assertNotNull($browseLevel1);
        $this->assertSame(1, (int) $browseLevel1['items_count']);

        $browseLeaf = $this->getJson("/api/archive/browse?folder_id={$level2Id}")->assertOk();
        $this->assertCount(0, $browseLeaf->json('virtual_folders'));
        $this->assertTrue(collect($browseLeaf->json('items'))->contains('id', $client->id));
    }

    public function test_duplicate_sibling_folder_names_are_rejected_while_nested_same_name_allowed(): void
    {
        Sanctum::actingAs($this->manager);

        $clientsRoot = ArchiveFolder::where('module_key', 'clients')->where('is_system', true)->firstOrFail();
        $projectsRoot = ArchiveFolder::where('module_key', 'projects')->where('is_system', true)->firstOrFail();

        $firstId = $this->postJson('/api/archive/folders', [
            'name' => 'عملاء VIP',
            'parent_id' => $clientsRoot->id,
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/archive/folders', [
            'name' => '  عملاء vip ',
            'parent_id' => $clientsRoot->id,
        ])->assertStatus(422);

        $secondId = $this->postJson('/api/archive/folders', [
            'name' => 'حسابات خاصة',
            'parent_id' => $clientsRoot->id,
        ])->assertCreated()->json('data.id');

        $this->putJson("/api/archive/folders/{$secondId}", [
            'name' => 'عملاء VIP',
            'parent_id' => $clientsRoot->id,
        ])->assertStatus(422);

        // Same name under a different parent folder is permitted
        $this->postJson('/api/archive/folders', [
            'name' => 'عملاء VIP',
            'parent_id' => $projectsRoot->id,
        ])->assertCreated();

        $this->assertNotSame($firstId, $secondId);
    }

    public function test_archive_manage_employee_can_fetch_tree_and_archive_to_subfolder(): void
    {
        Sanctum::actingAs($this->manager);
        $clientsRoot = ArchiveFolder::where('module_key', 'clients')->where('is_system', true)->firstOrFail();
        $subId = $this->postJson('/api/archive/folders', [
            'name' => 'مجلد أرشفة الموظف',
            'parent_id' => $clientsRoot->id,
        ])->assertCreated()->json('data.id');

        $client = Client::create(['name' => 'Client For Manage Perm']);

        Sanctum::actingAs($this->archiveManagerOnly);
        $treeRes = $this->getJson('/api/archive/tree')->assertOk();
        $this->assertFalse((bool) $treeRes->json('can_create_folders'));

        $this->postJson('/api/archive/folders', [
            'name' => 'غير مصرح',
            'parent_id' => $clientsRoot->id,
        ])->assertStatus(403);

        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'clients',
            'id' => $client->id,
            'folder_id' => $subId,
        ])->assertOk()->assertJsonPath('folder_id', $subId);

        Sanctum::actingAs($this->plainEmployee);
        $this->getJson('/api/archive/tree')->assertStatus(403);
    }
}
