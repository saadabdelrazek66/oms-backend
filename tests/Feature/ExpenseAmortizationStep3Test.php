<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Services\FinancialExcelExportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExpenseAmortizationStep3Test extends TestCase
{
    use DatabaseTransactions;

    public function test_next_month_transactions_pnl_and_excel_automatically_reflect_monthly_installments(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $account = FinancialAccount::create([
            'name' => 'Step3 Bank',
            'type' => 'bank',
            'currency' => 'EGP',
            'initial_balance' => 60000,
            'current_balance' => 60000,
            'is_active' => true,
        ]);

        $serverCat = FinancialCategory::create([
            'name' => 'سيرفرات سنوية خطوة 3',
            'slug' => 'servers-step3-test',
            'type' => TransactionType::EXPENSE,
            'default_expense_cycle' => ExpenseCycle::ANNUAL,
            'default_allocation_months' => 12,
        ]);

        $incomeCat = FinancialCategory::create([
            'name' => 'إيرادات خطوة 3',
            'slug' => 'income-step3-test',
            'type' => TransactionType::INCOME,
        ]);

        // Pay 12,000 annual subscription in Dec 2026
        $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $serverCat->id,
            'account_id' => $account->id,
            'amount' => 12000,
            'beneficiary_name' => 'AWS Annual Plan',
            'transaction_date' => '2026-12-05',
            'expense_cycle' => 'annual',
        ])->assertCreated();

        // Add January 2027 income = 5,000
        $this->postJson('/api/finance/transactions', [
            'type' => 'income',
            'category_id' => $incomeCat->id,
            'account_id' => $account->id,
            'amount' => 5000,
            'beneficiary_name' => 'January Client',
            'transaction_date' => '2027-01-10',
        ])->assertCreated();

        // 1. Opening Dec 2026 in TransactionsTab shows 1/12 = 1000.00 in expenses summary + 12000 cash expense
        $decRes = $this->getJson('/api/finance/transactions?start_date=2026-12-01&end_date=2026-12-31&type=expense');
        $decRes->assertOk();
        $decRows = collect($decRes->json('data.data'));
        $decInstallment = $decRows->firstWhere('category_id', $serverCat->id);
        $this->assertNotNull($decInstallment);
        $this->assertTrue($decInstallment['is_amortized_installment']);
        $this->assertSame(1, $decInstallment['installment_number']);
        $this->assertSame(12, $decInstallment['total_installments']);
        $this->assertSame('1000.00', $decInstallment['amount']);
        $this->assertSame('12000.00', $decInstallment['original_amount']);
        $this->assertSame('1000.00', $decRes->json('data.summary.total_expense'));
        $this->assertSame('12000.00', $decRes->json('data.summary.total_cash_expense'));

        // 2. Opening Jan 2027 automatically shows 2/12 = 1000.00 and counts it in Jan expense + net profit (5000 - 1000 = 4000)
        $janRes = $this->getJson('/api/finance/transactions?start_date=2027-01-01&end_date=2027-01-31');
        $janRes->assertOk();
        $janRows = collect($janRes->json('data.data'));
        $janInstallment = $janRows->first(fn ($r) => $r['category_id'] === $serverCat->id);
        $this->assertNotNull($janInstallment);
        $this->assertTrue($janInstallment['is_amortized_installment']);
        $this->assertSame(2, $janInstallment['installment_number']);
        $this->assertSame('2027-01-01', $janInstallment['transaction_date']);
        $this->assertSame('1000.00', $janInstallment['amount']);
        $this->assertSame('5000.00', $janRes->json('data.summary.total_income'));
        $this->assertSame('1000.00', $janRes->json('data.summary.total_expense'));
        $this->assertSame('0.00', $janRes->json('data.summary.total_cash_expense'));
        $this->assertSame('4000.00', $janRes->json('data.summary.net_profit'));

        // 3. P&L Report for Jan 2027 shows recognized expense = 1000.00 and net profit = 4000.00
        $pnlRes = $this->getJson('/api/finance/reports/profit-and-loss?start_date=2027-01-01&end_date=2027-01-31');
        $pnlRes->assertOk()
            ->assertJsonPath('data.summary.total_income', '5000.00')
            ->assertJsonPath('data.summary.total_expense', '1000.00')
            ->assertJsonPath('data.summary.cash_expense', '0.00')
            ->assertJsonPath('data.summary.net_profit', '4000.00');

        // Cash flow overview responds cleanly with amortized + cash trend keys
        $cashFlowRes = $this->getJson('/api/finance/reports/cash-flow');
        $cashFlowRes->assertOk()
            ->assertJsonStructure(['data' => ['monthly_trends' => [['month', 'income', 'expense', 'cash_expense', 'net']]]]);

        // 4. All-periods view (no dates) still shows the 1 actual 12,000 payment transaction cleanly
        $allRes = $this->getJson('/api/finance/transactions?category_id=' . $serverCat->id);
        $allRes->assertOk();
        $allRows = collect($allRes->json('data.data'));
        $this->assertCount(1, $allRows);
        $this->assertFalse($allRows->first()['is_amortized_installment']);
        $this->assertSame('12000.00', $allRows->first()['amount']);

        // 5. Partner Excel Export builds cleanly for Jan 2027 with the amortized installment
        $streamResponse = app(FinancialExcelExportService::class)->export('2027-01-01', '2027-01-31');
        $this->assertSame(200, $streamResponse->getStatusCode());
    }
}
