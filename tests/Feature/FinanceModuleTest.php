<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use Tests\TestCase;

class FinanceModuleTest extends TestCase
{
    protected ?User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::first();
    }

    public function test_can_list_financial_accounts(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/finance/accounts');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'message',
                'data' => [
                    'accounts',
                    'liquidity_summary',
                ],
            ]);
    }

    public function test_can_list_categories(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/finance/categories');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'message',
                'data',
            ]);
    }

    public function test_can_create_and_void_transaction(): void
    {
        $account = FinancialAccount::first();
        $category = FinancialCategory::where('type', 'income')->first();

        $createResponse = $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/finance/transactions', [
                'account_id' => $account->id,
                'category_id' => $category->id,
                'type' => 'income',
                'amount' => 1250.00,
                'currency' => 'EGP',
                'payment_method' => 'cash',
                'transaction_date' => now()->toDateString(),
                'reference_number' => 'TEST-PHPUNIT-01',
                'notes' => 'اختبار مالي عبر اختبارات الوحدة',
                'beneficiary_name' => 'عميل اختبار',
                'revenue_nature' => 'other',
            ]);

        $createResponse->assertStatus(201)
            ->assertJsonPath('status', true);

        $transactionId = $createResponse->json('data.id');

        // Void the transaction
        $voidResponse = $this->actingAs($this->user, 'sanctum')
            ->postJson("/api/finance/transactions/{$transactionId}/void", [
                'reason' => 'إلغاء المعاملة لاختبار استعادة الأثر المالي',
            ]);

        $voidResponse->assertStatus(200)
            ->assertJsonPath('data.status', 'voided');
    }

    public function test_profit_and_loss_report(): void
    {
        $response = $this->actingAs($this->user, 'sanctum')
            ->getJson('/api/finance/reports/profit-and-loss');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'status',
                'data' => [
                    'period',
                    'summary' => [
                        'total_income',
                        'total_expense',
                        'net_profit',
                        'profit_margin_percentage',
                    ],
                ],
            ]);
    }
}
