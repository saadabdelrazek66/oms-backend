<?php

namespace Tests\Feature\Pricing;

use App\Enums\Role;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Pricing\Database\Seeders\PricingPermissionSeeder;
use App\Modules\Pricing\Enums\PriceAdjustmentType;
use App\Modules\Pricing\Enums\RoundingMode;
use App\Modules\Pricing\Enums\ServiceBillingType;
use App\Modules\Pricing\Models\PricingAdjustmentLog;
use App\Modules\Pricing\Models\PricingCategory;
use App\Modules\Pricing\Models\PricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PricingBulkAdjustmentTest extends TestCase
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

        if (Permission::where('code', 'pricing.bulk_adjust')->doesntExist()) {
            $this->seed(PricingPermissionSeeder::class);
        }
    }

    public function test_preview_and_apply_15_percent_increase_across_active_services(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $cat = PricingCategory::create([
            'name' => 'التصميم والموشن',
            'slug' => 'design-motion',
            'is_active' => true,
        ]);

        $srv1 = PricingService::create([
            'category_id' => $cat->id,
            'code' => 'SRV-BULK-1',
            'name' => 'تصميم هوية بصرية',
            'deliverables' => ['شعار رسمي', 'دليل ألوان وخطوط'],
            'billing_type' => ServiceBillingType::FIXED,
            'unit_price' => 1000.00,
            'currency' => 'EGP',
            'is_active' => true,
        ]);

        $srv2 = PricingService::create([
            'category_id' => $cat->id,
            'code' => 'SRV-BULK-2',
            'name' => 'إنتاج فيديو موشن جرافيك',
            'deliverables' => ['كتابة سكريبت', 'تعليق صوتي', 'تحريك 60 ثانية'],
            'billing_type' => ServiceBillingType::FIXED,
            'unit_price' => 2500.00,
            'currency' => 'EGP',
            'is_active' => true,
        ]);

        $inactiveSrv = PricingService::create([
            'category_id' => $cat->id,
            'code' => 'SRV-INACTIVE',
            'name' => 'خدمة متوقفة',
            'deliverables' => ['بند أرشيفي'],
            'billing_type' => ServiceBillingType::FIXED,
            'unit_price' => 500.00,
            'currency' => 'EGP',
            'is_active' => false,
        ]);

        // Warm options cache
        $this->getJson('/api/pricing/services/options')->assertOk();
        $this->assertTrue(Cache::has(config('pricing.cache.options_key')));

        // 1. Preview +15%
        $previewRes = $this->postJson('/api/pricing/adjustments/preview', [
            'adjustment_type' => PriceAdjustmentType::PERCENTAGE_INCREASE->value,
            'adjustment_value' => 15,
            'rounding_mode' => RoundingMode::NONE->value,
            'scope_type' => 'all',
        ]);

        $previewRes->assertOk()
            ->assertJsonPath('data.summary.affected_count', 2)
            ->assertJsonPath('data.summary.changed_count', 2);

        $previewItems = collect($previewRes->json('data.items'))->keyBy('id');
        $this->assertEquals('1150.00', $previewItems[$srv1->id]['new_price_decimal']);
        $this->assertEquals('2875.00', $previewItems[$srv2->id]['new_price_decimal']);

        // Ensure DB was NOT mutated during preview
        $this->assertEquals('1000.00', number_format((float) $srv1->fresh()->unit_price, 2, '.', ''));
        $this->assertEquals(0, PricingAdjustmentLog::count());

        // 2. Apply +15%
        $applyRes = $this->postJson('/api/pricing/adjustments/apply', [
            'adjustment_type' => PriceAdjustmentType::PERCENTAGE_INCREASE->value,
            'adjustment_value' => 15,
            'rounding_mode' => RoundingMode::NONE->value,
            'scope_type' => 'all',
            'reason' => 'تحديث التسعير السنوي بنسبة 15%',
        ]);

        $applyRes->assertOk()
            ->assertJsonPath('data.affected_count', 2);

        $this->assertEquals('1150.00', number_format((float) $srv1->fresh()->unit_price, 2, '.', ''));
        $this->assertEquals('2875.00', number_format((float) $srv2->fresh()->unit_price, 2, '.', ''));
        $this->assertEquals('500.00', number_format((float) $inactiveSrv->fresh()->unit_price, 2, '.', ''));
        $this->assertEquals(1, PricingAdjustmentLog::count());
        $this->assertFalse(Cache::has(config('pricing.cache.options_key')));

        // 3. Check logs endpoint
        $this->getJson('/api/pricing/adjustments/logs')
            ->assertOk()
            ->assertJsonPath('data.total', 1);
    }

    public function test_rounding_and_validation_guards_work_properly(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $srv = PricingService::create([
            'code' => 'SRV-ROUND-1',
            'name' => 'حملة إعلانية ممولة',
            'deliverables' => ['إعداد الحملة', 'تحسين النتائج'],
            'billing_type' => ServiceBillingType::MONTHLY,
            'unit_price' => 1120.00,
            'currency' => 'EGP',
            'is_active' => true,
        ]);

        // Test nearest 50 rounding with +10% (1120 * 1.1 = 1232 -> nearest 50 = 1250)
        $previewRes = $this->postJson('/api/pricing/adjustments/preview', [
            'adjustment_type' => PriceAdjustmentType::PERCENTAGE_INCREASE->value,
            'adjustment_value' => 10,
            'rounding_mode' => RoundingMode::NEAREST_50->value,
            'scope_type' => 'selected',
            'service_ids' => [$srv->id],
        ]);
        $previewRes->assertOk();
        $this->assertEquals('1250.00', $previewRes->json('data.items.0.new_price_decimal'));

        // Reject >= 100% decrease
        $this->postJson('/api/pricing/adjustments/preview', [
            'adjustment_type' => PriceAdjustmentType::PERCENTAGE_DECREASE->value,
            'adjustment_value' => 100,
            'scope_type' => 'all',
        ])->assertStatus(422)->assertJsonValidationErrors(['adjustment_value']);

        // Reject fixed decrease that drives price to zero/negative
        $this->postJson('/api/pricing/adjustments/apply', [
            'adjustment_type' => PriceAdjustmentType::FIXED_DECREASE->value,
            'adjustment_value' => 1500,
            'scope_type' => 'selected',
            'service_ids' => [$srv->id],
        ])->assertStatus(422)->assertJsonValidationErrors(['adjustment_value']);

        // Permission check
        $emp = User::factory()->create(['role' => Role::EMPLOYEE, 'has_custom_permissions' => true]);
        Sanctum::actingAs($emp);
        $this->postJson('/api/pricing/adjustments/preview', [])->assertForbidden();
    }
}
