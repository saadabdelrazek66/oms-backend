<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialExpenseAllocation;
use App\Modules\Finance\Services\TransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ExpenseAmortizationStep2Test extends TestCase
{
    use DatabaseTransactions;

    public function test_annual_and_biennial_expenses_distribute_across_months_with_penny_exact_sum_and_single_cash_deduction(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $account = FinancialAccount::create([
            'name' => 'Step2 Treasury',
            'type' => 'bank',
            'currency' => 'EGP',
            'initial_balance' => 100000,
            'current_balance' => 100000,
            'is_active' => true,
        ]);

        $category = FinancialCategory::create([
            'name' => 'اشتراك استضافة اختباري',
            'slug' => 'hosting-step2-test',
            'type' => TransactionType::EXPENSE,
            'default_expense_cycle' => ExpenseCycle::ANNUAL,
            'default_allocation_months' => 12,
        ]);

        // 1. Annual expense of 1000.00 (indivisible by 12 -> penny-exact distribution) on Jan 31 (no month-overflow bug)
        $annualRes = $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $category->id,
            'account_id' => $account->id,
            'amount' => 1000,
            'beneficiary_name' => 'Cloud Provider',
            'transaction_date' => '2026-01-31',
            // omit expense_cycle to verify inheritance from category default (annual = 12)
        ]);
        $annualRes->assertCreated()
            ->assertJsonPath('data.expense_cycle', 'annual')
            ->assertJsonPath('data.allocation_months', 12)
            ->assertJsonPath('data.allocation_start_month', '2026-01')
            ->assertJsonPath('data.is_distributed_expense', true);

        $annualTrxId = $annualRes->json('data.id');
        $allocs = FinancialExpenseAllocation::where('transaction_id', $annualTrxId)
            ->orderBy('installment_number')
            ->get();

        $this->assertCount(12, $allocs);
        $this->assertSame('2026-01', $allocs[0]->allocation_month);
        $this->assertSame('2026-02', $allocs[1]->allocation_month); // Jan 31 + 1 month MUST stay Feb (not March)
        $this->assertSame('2026-12', $allocs[11]->allocation_month);
        $this->assertSame('83.33', (string) $allocs[0]->amount_in_base_currency);
        $this->assertSame('83.37', (string) $allocs[11]->amount_in_base_currency);

        $sumBase = $allocs->reduce(fn ($carry, $item) => bcadd($carry, (string) $item->amount_in_base_currency, 2), '0.00');
        $this->assertSame('1000.00', $sumBase);

        // Bank balance dropped ONCE by full 1000.00
        $this->assertSame('99000.00', (string) $account->fresh()->current_balance);

        // 2. Biennial expense of 24000.00 -> 24 months x 1000.00
        $biennialRes = $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $category->id,
            'account_id' => $account->id,
            'amount' => 24000,
            'beneficiary_name' => '2-Year Server Contract',
            'transaction_date' => '2026-12-02',
            'expense_cycle' => 'biennial',
        ]);
        $biennialRes->assertCreated()
            ->assertJsonPath('data.allocation_months', 24);

        $biennialTrxId = $biennialRes->json('data.id');
        $biennialAllocs = FinancialExpenseAllocation::where('transaction_id', $biennialTrxId)
            ->orderBy('installment_number')
            ->get();
        $this->assertCount(24, $biennialAllocs);
        $this->assertSame('2026-12', $biennialAllocs->first()->allocation_month);
        $this->assertSame('2028-11', $biennialAllocs->last()->allocation_month);
        $this->assertSame('1000.00', (string) $biennialAllocs->first()->amount_in_base_currency);
        $this->assertSame('75000.00', (string) $account->fresh()->current_balance);
    }

    public function test_unscheduled_repeated_expenses_in_same_month_and_update_and_void_sync_allocations(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        Sanctum::actingAs($manager);

        $account = FinancialAccount::create([
            'name' => 'Step2 Cash',
            'type' => 'cash',
            'currency' => 'EGP',
            'initial_balance' => 20000,
            'current_balance' => 20000,
            'is_active' => true,
        ]);

        $electricityCat = FinancialCategory::create([
            'name' => 'كهرباء ومرافق اختبارية',
            'slug' => 'electricity-step2-test',
            'type' => TransactionType::EXPENSE,
            'default_expense_cycle' => ExpenseCycle::UNSCHEDULED,
            'default_allocation_months' => 1,
        ]);

        // Repeated unscheduled expenses in the exact same month are both allowed
        $bill1 = $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $electricityCat->id,
            'account_id' => $account->id,
            'amount' => 600,
            'beneficiary_name' => 'شركة الكهرباء - فاتورة 1',
            'transaction_date' => '2026-12-05',
            'expense_cycle' => 'unscheduled',
        ]);
        $bill2 = $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $electricityCat->id,
            'account_id' => $account->id,
            'amount' => 450,
            'beneficiary_name' => 'شركة الكهرباء - شحن عداد إضافي',
            'transaction_date' => '2026-12-20',
            'expense_cycle' => 'unscheduled',
        ]);
        $bill1->assertCreated();
        $bill2->assertCreated();

        $bill1Id = $bill1->json('data.id');
        $this->assertSame(1, FinancialExpenseAllocation::where('transaction_id', $bill1Id)->count());
        $this->assertSame(1, FinancialExpenseAllocation::where('transaction_id', $bill2->json('data.id'))->count());

        // Custom cycle validation rejects custom without allocation_months
        $this->postJson('/api/finance/transactions', [
            'type' => 'expense',
            'category_id' => $electricityCat->id,
            'account_id' => $account->id,
            'amount' => 1200,
            'beneficiary_name' => 'Custom Missing Months',
            'transaction_date' => '2026-12-10',
            'expense_cycle' => 'custom',
        ])->assertStatus(422)->assertJsonValidationErrors(['allocation_months']);

        // Updating bill1 to quarterly 3 months x 200 recalculates allocations atomically
        $updateRes = $this->putJson("/api/finance/transactions/{$bill1Id}", [
            'expense_cycle' => 'quarterly',
            'amount' => 600,
        ]);
        $updateRes->assertOk()
            ->assertJsonPath('data.expense_cycle', 'quarterly')
            ->assertJsonPath('data.allocation_months', 3);

        $updatedAllocs = FinancialExpenseAllocation::where('transaction_id', $bill1Id)
            ->orderBy('installment_number')
            ->get();
        $this->assertCount(3, $updatedAllocs);
        $this->assertSame('200.00', (string) $updatedAllocs[0]->amount_in_base_currency);

        // Voiding bill1 marks all 3 allocations as voided and refunds 600 to cash account
        app(TransactionService::class)->voidTransaction(
            \App\Modules\Finance\Models\FinancialTransaction::findOrFail($bill1Id),
            'اختبار الإلغاء',
            $manager
        );

        $this->assertSame(
            0,
            FinancialExpenseAllocation::where('transaction_id', $bill1Id)
                ->where('status', TransactionStatus::COMPLETED->value)
                ->count()
        );
        $this->assertSame(
            3,
            FinancialExpenseAllocation::where('transaction_id', $bill1Id)
                ->where('status', TransactionStatus::VOIDED->value)
                ->count()
        );
        // Only bill2 (450) remains deducted from 20000 => 19550.00
        $this->assertSame('19550.00', (string) $account->fresh()->current_balance);
    }
}
