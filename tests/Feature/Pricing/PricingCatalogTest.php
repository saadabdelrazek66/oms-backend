<?php

namespace Tests\Feature\Pricing;

use App\Enums\Role;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Pricing\Database\Seeders\PricingPermissionSeeder;
use App\Modules\Pricing\Enums\ServiceBillingType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PricingCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $pdo = DB::connection()->getPdo();
            if (method_exists($pdo, 'sqliteCreateFunction')) {
                $pdo->sqliteCreateFunction('NOW', fn () => date('Y-m-d H:i:s'), 0);
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (Permission::where('code', 'pricing.view')->doesntExist()) {
            $this->seed(PricingPermissionSeeder::class);
        }
    }

    public function test_manager_can_create_update_and_delete_categories_and_services_with_deliverables(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        // 1. Create Category (including pure Arabic name slug fallback)
        $catRes = $this->postJson('/api/pricing/categories', [
            'name' => 'التسويق الرقمي وإدارة المنصات',
            'color' => '#0f172a',
            'description' => 'خدمات إدارة السوشيال ميديا والحملات',
        ]);

        $catRes->assertCreated()
            ->assertJsonPath('data.name', 'التسويق الرقمي وإدارة المنصات');

        $categoryId = $catRes->json('data.id');

        // 2. Create Service with bullet deliverables
        $srvRes = $this->postJson('/api/pricing/services', [
            'category_id' => $categoryId,
            'name' => 'باقة إدارة السوشيال ميديا الشهرية',
            'summary' => 'إدارة كاملة لحسابات التواصل الاجتماعي مع تقارير أداء شهرية',
            'deliverables' => [
                '  كتابة 15 منشوراً احترافياً شهرياً  ',
                'تصميم 15 جرافيك متوافق مع الهوية البصرية',
                'إدارة الردود والرسائل الأساسية',
            ],
            'billing_type' => ServiceBillingType::MONTHLY->value,
            'unit_price' => 12500.50,
            'currency' => 'EGP',
        ]);

        $srvRes->assertCreated()
            ->assertJsonPath('data.name', 'باقة إدارة السوشيال ميديا الشهرية')
            ->assertJsonPath('data.deliverables_count', 3)
            ->assertJsonPath('data.deliverables.0', 'كتابة 15 منشوراً احترافياً شهرياً')
            ->assertJsonPath('data.unit_price_decimal', '12500.50');

        $serviceId = $srvRes->json('data.id');
        $serviceCode = $srvRes->json('data.code');
        $this->assertNotEmpty($serviceCode);

        // 3. Verify /options caches active services cleanly and invalidates on update
        $optionsRes = $this->getJson('/api/pricing/services/options');
        $optionsRes->assertOk();
        $this->assertTrue(Cache::has(config('pricing.cache.options_key')));
        $this->assertNotEmpty(collect($optionsRes->json('data'))->firstWhere('id', $serviceId));

        $updateRes = $this->putJson("/api/pricing/services/{$serviceId}", [
            'unit_price' => 14000,
            'deliverables' => [
                'كتابة 20 منشوراً احترافياً شهرياً',
                'تصميم 20 جرافيك متوافق مع الهوية البصرية',
            ],
        ]);
        $updateRes->assertOk()
            ->assertJsonPath('data.unit_price_decimal', '14000.00')
            ->assertJsonPath('data.deliverables_count', 2);

        $this->assertFalse(Cache::has(config('pricing.cache.options_key')));

        // 4. Category cannot be deleted while services are attached
        $deleteCatFail = $this->deleteJson("/api/pricing/categories/{$categoryId}");
        $deleteCatFail->assertStatus(422);

        // 5. Soft delete service then delete category succeeds
        $this->deleteJson("/api/pricing/services/{$serviceId}")->assertOk();
        $this->assertSoftDeleted('pricing_services', ['id' => $serviceId]);

        $this->deleteJson("/api/pricing/categories/{$categoryId}")->assertOk();
        $this->assertSoftDeleted('pricing_categories', ['id' => $categoryId]);
    }

    public function test_strict_validation_rejects_invalid_service_payloads(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $res = $this->postJson('/api/pricing/services', [
            'name' => 'A', // too short
            'code' => 'BAD CODE WITH SPACES!',
            'deliverables' => ['   ', ''], // empty after trim
            'billing_type' => 'invalid_type',
            'unit_price' => -100,
            'currency' => 'XYZ',
        ]);

        $res->assertStatus(422)
            ->assertJsonValidationErrors([
                'name',
                'code',
                'deliverables',
                'billing_type',
                'unit_price',
                'currency',
            ]);
    }

    public function test_permission_boundaries_for_pricing_catalog(): void
    {
        $employeeWithoutPerm = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'has_custom_permissions' => true,
        ]);
        Sanctum::actingAs($employeeWithoutPerm);

        $this->getJson('/api/pricing/services')->assertForbidden();
        $this->postJson('/api/pricing/services', [])->assertForbidden();
    }
}
