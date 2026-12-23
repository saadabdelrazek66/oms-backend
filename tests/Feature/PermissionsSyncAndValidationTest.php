<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Permission;
use App\Models\User;
use App\Services\PermissionPresetService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PermissionsSyncAndValidationTest extends TestCase
{
    use DatabaseTransactions;

    public function test_updating_permissions_succeeds_even_when_newer_module_permissions_were_unseeded_in_db(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $accountManager = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Account Manager',
            'has_custom_permissions' => false,
        ]);

        // Simulate production DB before module seeders were re-run (remove newer module rows such as performance.view_own at index 33)
        Permission::whereIn('code', ['performance.view_own', 'leaves.apply', 'attendance.clock', 'archive.view'])->delete();

        Sanctum::actingAs($manager);

        // 1. Stale client payload matching preset with index 33 previously unseeded -> auto-heals and saves cleanly
        $amPresetCodes = PermissionPresetService::getPresets()['account_manager']['permissions'];
        $withoutPlansView = array_values(array_diff($amPresetCodes, ['plans.view']));

        $this->postJson("/api/permissions/users/{$accountManager->id}", [
            'permission_codes' => $withoutPlansView,
        ])->assertOk();

        $fresh = $accountManager->fresh();
        $this->assertTrue((bool) $fresh->has_custom_permissions);
        $this->assertFalse($fresh->hasPermission('plans.view'));
        $this->assertTrue($fresh->hasPermission('performance.view_own'));
    }

    public function test_permissions_endpoints_return_all_modules_with_arabic_labels_and_reject_bogus_codes(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'job_title' => 'Team Leader',
            'has_custom_permissions' => false,
        ]);

        Sanctum::actingAs($manager);

        $indexRes = $this->getJson('/api/permissions')
            ->assertOk();

        $modules = collect($indexRes->json('modules'));
        $performanceModule = $modules->firstWhere('module', 'performance');
        $this->assertNotNull($performanceModule);
        $this->assertSame('النقاط والتقييم التلقائي', $performanceModule['module_label']);

        $userPermsRes = $this->getJson("/api/permissions/users/{$employee->id}")
            ->assertOk();
        $this->assertContains('performance.view_own', $userPermsRes->json('permission_codes'));

        // Truly non-existent arbitrary codes must still be rejected
        $this->postJson("/api/permissions/users/{$employee->id}", [
            'permission_codes' => ['plans.view', 'invalid.nonexistent_code'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['permission_codes.1']);
    }
}
