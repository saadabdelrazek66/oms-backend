<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialExpenseAllocation;
use App\Modules\Finance\Models\FinancialTransaction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExpenseAmortizationEndToEndTest extends TestCase
{
    use DatabaseTransactions;

    public function test_legacy_unscheduled_expenses_and_idempotent_backfill_command(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $account = FinancialAccount::create([
            'name' => 'Legacy Treasury',
            'type' => 'cash',
            'currency' => 'EGP',
            'initial_balance' => 10000,
            'current_balance' => 9250,
            'is_active' => true,
        ]);

        $utilityCat = FinancialCategory::create([
            'name' => 'كهرباء قديمة اختبار',
            'slug' => 'legacy-electric-e2e',
            'type' => TransactionType::EXPENSE,
        ]);

        $now = now();
        $legacyId = DB::table('financial_transactions')->insertGetId([
            'transaction_number' => 'FIN-LEGACY-E2E-001',
            'type' => TransactionType::EXPENSE->value,
            'category_id' => $utilityCat->id,
            'account_id' => $account->id,
            'amount' => '750.00',
            'currency' => 'EGP',
            'exchange_rate' => '1.0000',
            'amount_in_base_currency' => '750.00',
            'payment_method' => PaymentMethod::CASH->value,
            'status' => TransactionStatus::COMPLETED->value,
            'beneficiary_name' => 'Old Electricity Bill',
            'expense_cycle' => null,
            'allocation_months' => 1,
            'allocation_start_month' => null,
            'transaction_date' => '2026-10-15',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Before backfill: still appears cleanly in transactions & P&L without allocations
        $beforeRes = $this->getJson('/api/finance/transactions?start_date=2026-10-01&end_date=2026-10-31&category_id=' . $utilityCat->id);
        $beforeRes->assertOk()
            ->assertJsonPath('data.summary.total_expense', '750.00');
        $this->assertCount(1, $beforeRes->json('data.data'));
        $this->assertFalse($beforeRes->json('data.data.0.is_amortized_installment'));

        // Dry run must NOT modify the legacy row
        $this->artisan('finance:backfill-expense-allocations', ['--dry-run' => true])
            ->assertExitCode(0);
        $this->assertNull(FinancialTransaction::findOrFail($legacyId)->expense_cycle);
        $this->assertSame(0, FinancialExpenseAllocation::where('transaction_id', $legacyId)->count());

        // Real backfill populates cycle/start month and builds 1 canonical allocation row
        $this->artisan('finance:backfill-expense-allocations')
            ->assertExitCode(0);

        $legacyTrx = FinancialTransaction::findOrFail($legacyId);
        $this->assertSame(ExpenseCycle::UNSCHEDULED, $legacyTrx->expense_cycle);
        $this->assertSame(1, $legacyTrx->allocation_months);
        $this->assertSame('2026-10', $legacyTrx->allocation_start_month);
        $this->assertSame(1, FinancialExpenseAllocation::where('transaction_id', $legacyId)->count());

        // Re-running is idempotent and does not double count
        $this->artisan('finance:backfill-expense-allocations')
            ->assertExitCode(0);
        $this->assertSame(1, FinancialExpenseAllocation::where('transaction_id', $legacyId)->count());

        $afterRes = $this->getJson('/api/finance/transactions?start_date=2026-10-01&end_date=2026-10-31&category_id=' . $utilityCat->id);
        $afterRes->assertOk()
            ->assertJsonPath('data.summary.total_expense', '750.00');
        $this->assertCount(1, $afterRes->json('data.data'));
    }

    public function test_unscheduled_repeat_same_month_biennial_distribution_cash_toggle_update_and_void(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $account = FinancialAccount::create([
            'name' => 'E2E Main Bank',
            'type' => 'bank',
            'currency' => 'EGP',
            'initial_balance' => 100000,
            'current_balance' => 100000,
            'is_active' => true,
        ]);

        $elecCat = FinancialCategory::create([
            'name' => 'كهرباء متكررة E2E',
            'slug' => 'elec-unscheduled-e2e',
            'type' => TransactionType::EXPENSE,
            'default_expense_cycle' => ExpenseCycle::UNSCHEDULED,
            'default_allocation_months' => 1,
        ]);

        $infraCat = FinancialCategory::create([
            'name' => 'رخصة سنتين E2E',
            'slug' => 'biennial-e2e',
            'type' => TransactionType::EXPENSE,
            'default_expense_cycle' => ExpenseCycle::BIENNIAL,
            'default_allocation_months' => 24,
        ]);

        // 1. Two unscheduled expenses in the same month (Dec 2026) are both accepted
        $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $elecCat->id,
            'account_id' => $account->id,
            'amount' => 400,
            'beneficiary_name' => 'فاتورة كهرباء 1',
            'transaction_date' => '2026-12-03',
        ])->assertCreated();

        $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $elecCat->id,
            'account_id' => $account->id,
            'amount' => 600,
            'beneficiary_name' => 'فاتورة كهرباء 2',
            'transaction_date' => '2026-12-20',
        ])->assertCreated();

        // 2. Biennial expense (24,000 over 24 months starting Dec 2026 -> 1,000/month through Nov 2028)
        $biennialRes = $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $infraCat->id,
            'account_id' => $account->id,
            'amount' => 24000,
            'beneficiary_name' => 'Biennial Enterprise License',
            'transaction_date' => '2026-12-10',
        ]);
        $biennialRes->assertCreated();
        $biennialId = $biennialRes->json('data.id');

        // Treasury deducted once: 100,000 - 400 - 600 - 24,000 = 75,000
        $this->assertEquals('75000.00', number_format((float) $account->fresh()->current_balance, 2, '.', ''));

        // Distributed mode Dec 2026: 400 + 600 + 1000 (1/24) = 2000.00; Cash outflow = 25000.00
        $decDistributed = $this->getJson('/api/finance/transactions?start_date=2026-12-01&end_date=2026-12-31&account_id=' . $account->id);
        $decDistributed->assertOk()
            ->assertJsonPath('data.summary.total_expense', '2000.00')
            ->assertJsonPath('data.summary.total_cash_expense', '25000.00');

        // Cash mode Dec 2026 returns actual 24,000 parent transaction + 2 electricity bills = 25000.00
        $decCash = $this->getJson('/api/finance/transactions?start_date=2026-12-01&end_date=2026-12-31&view_mode=cash&account_id=' . $account->id);
        $decCash->assertOk()
            ->assertJsonPath('data.summary.total_expense', '25000.00')
            ->assertJsonPath('data.summary.total_cash_expense', '25000.00');

        // Month 24 (Nov 2028) automatically includes 24/24 installment = 1000.00
        $nov2028 = $this->getJson('/api/finance/transactions?start_date=2028-11-01&end_date=2028-11-30&category_id=' . $infraCat->id);
        $nov2028->assertOk()
            ->assertJsonPath('data.summary.total_expense', '1000.00')
            ->assertJsonPath('data.data.0.installment_number', 24)
            ->assertJsonPath('data.data.0.total_installments', 24);

        // Month 25 (Dec 2028) has zero installment
        $dec2028 = $this->getJson('/api/finance/transactions?start_date=2028-12-01&end_date=2028-12-31&category_id=' . $infraCat->id);
        $dec2028->assertOk()
            ->assertJsonPath('data.summary.total_expense', '0.00');
        $this->assertCount(0, $dec2028->json('data.data'));

        // 3. Cent-accurate custom split + update from 3-month (1000) to semi-annual (1500) + void full refund
        $customRes = $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $elecCat->id,
            'account_id' => $account->id,
            'amount' => 1000,
            'beneficiary_name' => 'Custom Split Service',
            'transaction_date' => '2027-01-05',
            'expense_cycle' => 'custom',
            'allocation_months' => 3,
        ]);
        $customRes->assertCreated();
        $customId = $customRes->json('data.id');

        $allocAmounts = FinancialExpenseAllocation::where('transaction_id', $customId)
            ->orderBy('installment_number')
            ->pluck('allocated_amount')
            ->map(fn ($v) => number_format((float) $v, 2, '.', ''))
            ->all();
        $this->assertSame(['333.33', '333.33', '333.34'], $allocAmounts);

        // Update custom -> semi_annual (6 months) and 1000 -> 1500
        $this->putJson("/api/finance/transactions/{$customId}", [
            'amount' => 1500,
            'expense_cycle' => 'semi_annual',
        ])->assertOk();

        $rebuiltAmounts = FinancialExpenseAllocation::where('transaction_id', $customId)
            ->orderBy('installment_number')
            ->pluck('allocated_amount')
            ->map(fn ($v) => number_format((float) $v, 2, '.', ''))
            ->all();
        $this->assertCount(6, $rebuiltAmounts);
        $this->assertSame(['250.00', '250.00', '250.00', '250.00', '250.00', '250.00'], $rebuiltAmounts);

        // Balance after 1500 instead of 1000 should be 75,000 - 1,500 = 73,500
        $this->assertEquals('73500.00', number_format((float) $account->fresh()->current_balance, 2, '.', ''));

        // Voiding refunds full 1,500 and voids all 6 monthly allocations
        $this->postJson("/api/finance/transactions/{$customId}/void", [
            'void_reason' => 'إلغاء تجريبي شامل للتأكد من رد الرصيد وإبطال الأقساط',
        ])->assertOk();

        $this->assertEquals('75000.00', number_format((float) $account->fresh()->current_balance, 2, '.', ''));
        $this->assertSame(
            0,
            FinancialExpenseAllocation::where('transaction_id', $customId)
                ->where('status', '!=', TransactionStatus::VOIDED->value)
                ->count()
        );

        // Future month (May 2027) shows only the biennial 1000 installment, not the voided semi-annual one
        $may2027 = $this->getJson('/api/finance/transactions?start_date=2027-05-01&end_date=2027-05-31&account_id=' . $account->id);
        $may2027->assertOk()
            ->assertJsonPath('data.summary.total_expense', '1000.00');
        $this->assertCount(1, $may2027->json('data.data'));
        $this->assertSame($biennialId, $may2027->json('data.data.0.id'));
    }
}
