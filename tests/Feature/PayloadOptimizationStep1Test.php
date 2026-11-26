<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PayloadOptimizationStep1Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        }
    }

    public function test_login_and_current_user_include_permission_codes(): void
    {
        $password = 'Secret1234!';
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'step1-manager-' . uniqid() . '@gmail.com',
            'password' => Hash::make($password),
        ]);

        $loginRes = $this->postJson('/api/login', [
            'email' => $manager->email,
            'password' => $password,
        ]);

        $loginRes->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'token',
                    'user' => ['id', 'name', 'email', 'permission_codes'],
                ],
            ]);

        $this->assertNotEmpty($loginRes->json('data.user.permission_codes'));

        Sanctum::actingAs($manager);
        $meRes = $this->getJson('/api/user');
        $meRes->assertOk()
            ->assertJsonStructure(['id', 'name', 'email', 'permission_codes']);
        $this->assertNotEmpty($meRes->json('permission_codes'));
    }

    public function test_users_list_excludes_permission_codes_while_rbac_checks_remain_intact(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'step1-rbac-mgr@octomedia.test',
        ]);

        $employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'email' => 'step1-rbac-emp@octomedia.test',
            'has_custom_permissions' => true,
        ]);

        $viewPerm = Permission::where('code', 'users.view')->first();
        if ($viewPerm) {
            $employee->permissions()->sync([$viewPerm->id]);
        }

        $this->assertTrue($employee->fresh()->hasPermission('users.view'));

        Sanctum::actingAs($manager);
        $listRes = $this->getJson('/api/users?per_page=10');
        $listRes->assertOk();

        $rows = $listRes->json('data');
        $this->assertNotEmpty($rows);
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('permission_codes', $row);
        }

        $permRes = $this->getJson("/api/permissions/users/{$employee->id}");
        $permRes->assertOk()
            ->assertJsonPath('permission_codes', $employee->fresh()->permissions->pluck('code')->toArray());
    }
}
