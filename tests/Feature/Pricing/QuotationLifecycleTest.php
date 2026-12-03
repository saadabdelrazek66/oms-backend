<?php

namespace Tests\Feature\Pricing;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Permission;
use App\Models\SystemSetting;
use App\Models\User;
use App\Modules\Pricing\Database\Seeders\PricingPermissionSeeder;
use App\Modules\Pricing\Enums\DiscountType;
use App\Modules\Pricing\Enums\DocumentType;
use App\Modules\Pricing\Enums\PriceAdjustmentType;
use App\Modules\Pricing\Enums\QuotationStatus;
use App\Modules\Pricing\Enums\ServiceBillingType;
use App\Modules\Pricing\Models\PricingService;
use App\Services\SettingService;
use Database\Seeders\SystemSettingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class QuotationLifecycleTest extends TestCase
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

        if (Permission::where('code', 'quotations.create')->doesntExist()) {
            $this->seed(PricingPermissionSeeder::class);
        }
        if (SystemSetting::where('key', 'commercial_reg')->doesntExist()) {
            $this->seed(SystemSettingSeeder::class);
        }
    }

    public function test_quotation_for_registered_client_with_discount_tax_company_identity_and_immutability(): void
    {
        SettingService::setBatch([
            'commercial_reg' => 'CR-998877',
            'tax_number' => 'TAX-112233',
            'company_address' => 'القاهرة - مدينة نصر',
        ]);

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $client = Client::create([
            'name' => 'شركة النور للتطوير العقاري',
            'phones' => ['01055566677'],
            'emails' => ['info@alnour.example'],
        ]);

        $service = PricingService::create([
            'code' => 'SRV-WEB-1',
            'name' => 'تطوير موقع شركة متكامل',
            'summary' => 'موقع تعريفي ولوحة تحكم',
            'deliverables' => [
                'تصميم واجهات UI/UX مخصصة',
                'برمجة لوحة تحكم ديناميكية',
                'تهيئة SEO الأساسية وربط النطاق',
            ],
            'billing_type' => ServiceBillingType::FIXED,
            'unit_price' => 20000.00,
            'currency' => 'EGP',
            'is_active' => true,
        ]);

        // Subtotal = (1 * 20000) + (2 * 2500) = 25000.00
        // Discount 10% = 2500.00 -> After Discount = 22500.00
        // Tax 14% = 3150.00 -> Total = 25650.00
        $res = $this->postJson('/api/pricing/quotations', [
            'document_type' => DocumentType::QUOTATION->value,
            'status' => QuotationStatus::SENT->value,
            'title' => 'عرض سعر التحول الرقمي',
            'client_id' => $client->id,
            'issue_date' => '2026-12-03',
            'valid_until' => '2026-12-17',
            'currency' => 'EGP',
            'discount_type' => DiscountType::PERCENTAGE->value,
            'discount_value' => 10,
            'tax_rate' => 14,
            'notes' => 'الأسعار شاملة التدريب الفني',
            'terms_and_conditions' => 'دفعة تعاقد 50% عند التوقيع',
            'items' => [
                [
                    'pricing_service_id' => $service->id,
                    'quantity' => 1,
                ],
                [
                    'service_name' => 'دعم فني وصيانة إضافية',
                    'billing_type' => ServiceBillingType::MONTHLY->value,
                    'deliverables' => ['متابعة أسبوعية', 'نسخ احتياطي يومي'],
                    'quantity' => 2,
                    'unit_price' => 2500,
                ],
            ],
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.client_name', 'شركة النور للتطوير العقاري')
            ->assertJsonPath('data.client_phone', '01055566677')
            ->assertJsonPath('data.subtotal_decimal', '25000.00')
            ->assertJsonPath('data.discount_amount_decimal', '2500.00')
            ->assertJsonPath('data.tax_amount_decimal', '3150.00')
            ->assertJsonPath('data.total_amount_decimal', '25650.00')
            ->assertJsonPath('data.company.commercial_reg', 'CR-998877')
            ->assertJsonPath('data.company.tax_number', 'TAX-112233')
            ->assertJsonPath('data.company.address', 'القاهرة - مدينة نصر');

        $quotationId = $res->json('data.id');
        $this->assertStringStartsWith('QT-', $res->json('data.quotation_number'));
        $this->assertNotEmpty($res->json('data.total_amount_words'));

        // Apply +15% bulk adjustment to catalog -> old quotation MUST stay immutable at 25650.00!
        $this->postJson('/api/pricing/adjustments/apply', [
            'adjustment_type' => PriceAdjustmentType::PERCENTAGE_INCREASE->value,
            'adjustment_value' => 15,
            'scope_type' => 'all',
        ])->assertOk();

        $this->assertEquals('23000.00', number_format((float) $service->fresh()->unit_price, 2, '.', ''));

        $showRes = $this->getJson("/api/pricing/quotations/{$quotationId}");
        $showRes->assertOk()
            ->assertJsonPath('data.total_amount_decimal', '25650.00')
            ->assertJsonPath('data.items.0.unit_price_decimal', '20000.00');
    }

    public function test_external_prospect_quotation_duplicate_and_convert_to_invoice(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        // External client (no client_id) with fixed discount
        // Subtotal = 10000.00, fixed discount = 1500.00 -> Total = 8500.00
        $res = $this->postJson('/api/pricing/quotations', [
            'document_type' => DocumentType::QUOTATION->value,
            'client_name' => 'أحمد محمود',
            'client_company' => 'مؤسسة الأفق التجارية',
            'client_phone' => '01234567890',
            'client_email' => 'ahmed@horizon.example',
            'client_address' => 'الإسكندرية - سموحة',
            'issue_date' => '2026-12-03',
            'currency' => 'EGP',
            'discount_type' => DiscountType::FIXED->value,
            'discount_value' => 1500,
            'tax_rate' => 0,
            'items' => [
                [
                    'service_name' => 'باقة إطلاق متجر إلكتروني',
                    'deliverables' => ['إعداد المتجر', 'ربط بوابات الدفع'],
                    'quantity' => 1,
                    'unit_price' => 10000,
                ],
            ],
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.is_registered_client', false)
            ->assertJsonPath('data.total_amount_decimal', '8500.00');

        $quotationId = $res->json('data.id');

        // Duplicate quotation
        $dupRes = $this->postJson("/api/pricing/quotations/{$quotationId}/duplicate");
        $dupRes->assertCreated()
            ->assertJsonPath('data.status', QuotationStatus::DRAFT->value)
            ->assertJsonPath('data.total_amount_decimal', '8500.00');

        // Convert original quotation in-place on the same row (no duplicate record, no double counting!)
        $countBefore = \App\Modules\Pricing\Models\Quotation::count();
        $invRes = $this->postJson("/api/pricing/quotations/{$quotationId}/convert-to-invoice");
        $invRes->assertOk()
            ->assertJsonPath('data.id', $quotationId)
            ->assertJsonPath('data.document_type', DocumentType::INVOICE->value)
            ->assertJsonPath('data.status', QuotationStatus::APPROVED->value)
            ->assertJsonPath('data.total_amount_decimal', '8500.00');

        $this->assertEquals($countBefore, \App\Modules\Pricing\Models\Quotation::count());
        $this->assertStringStartsWith('INV-', $invRes->json('data.quotation_number'));

        // List summary must NOT double count the converted document (2 records total: original + duplicate = 17000.00)
        $listRes = $this->getJson('/api/pricing/quotations')->assertOk();
        $listRes->assertJsonPath('data.summary.total_count', 2)
            ->assertJsonPath('data.summary.quotations_count', 1)
            ->assertJsonPath('data.summary.invoices_count', 1)
            ->assertJsonPath('data.summary.active_total_amount', '17000.00');

        // Re-converting an already converted invoice must fail with 422
        $this->postJson("/api/pricing/quotations/{$quotationId}/convert-to-invoice")->assertStatus(422);
    }

    public function test_quotation_validation_rejects_invalid_inputs_and_enforces_permissions(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        // Missing client, invalid dates, discount exceeding subtotal, tax > 100
        $res = $this->postJson('/api/pricing/quotations', [
            'document_type' => DocumentType::QUOTATION->value,
            'issue_date' => '2026-12-10',
            'valid_until' => '2026-12-01',
            'discount_type' => DiscountType::FIXED->value,
            'discount_value' => 5000,
            'tax_rate' => 150,
            'items' => [
                [
                    'service_name' => 'خدمة استشارية',
                    'quantity' => 1,
                    'unit_price' => 1000,
                ],
            ],
        ]);

        $res->assertStatus(422)
            ->assertJsonValidationErrors([
                'client_name',
                'valid_until',
                'discount_value',
                'tax_rate',
            ]);

        $emp = User::factory()->create(['role' => Role::EMPLOYEE, 'has_custom_permissions' => true]);
        Sanctum::actingAs($emp);
        $this->getJson('/api/pricing/quotations')->assertForbidden();
        $this->postJson('/api/pricing/quotations', [])->assertForbidden();
    }
}
