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
use Tests\TestCase;

class ExpenseAmortizationStep1Test extends TestCase
{
    use DatabaseTransactions;

    public function test_expense_cycle_enum_and_models_schema_work_end_to_end(): void
    {
        $this->assertSame(1, ExpenseCycle::UNSCHEDULED->defaultMonths());
        $this->assertSame(1, ExpenseCycle::MONTHLY->defaultMonths());
        $this->assertSame(3, ExpenseCycle::QUARTERLY->defaultMonths());
        $this->assertSame(6, ExpenseCycle::SEMI_ANNUAL->defaultMonths());
        $this->assertSame(12, ExpenseCycle::ANNUAL->defaultMonths());
        $this->assertSame(24, ExpenseCycle::BIENNIAL->defaultMonths());

        $manager = User::factory()->create(['role' => Role::MANAGER]);

        $account = FinancialAccount::create([
            'name' => 'Step1 Bank',
            'type' => 'bank',
            'currency' => 'EGP',
            'initial_balance' => 50000,
            'current_balance' => 50000,
            'is_active' => true,
        ]);

        $category = FinancialCategory::create([
            'name' => 'سيرفرات سنوية اختبارية',
            'slug' => 'servers-step1-test',
            'type' => TransactionType::EXPENSE,
            'default_expense_cycle' => ExpenseCycle::ANNUAL,
            'default_allocation_months' => 12,
        ]);

        $this->assertSame(ExpenseCycle::ANNUAL, $category->fresh()->default_expense_cycle);
        $this->assertSame(12, $category->fresh()->default_allocation_months);

        $trx = FinancialTransaction::create([
            'transaction_number' => 'TRX-EXP-STEP1',
            'type' => TransactionType::EXPENSE,
            'category_id' => $category->id,
            'account_id' => $account->id,
            'amount' => 24000,
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'amount_in_base_currency' => 24000,
            'payment_method' => PaymentMethod::BANK_TRANSFER,
            'status' => TransactionStatus::COMPLETED,
            'beneficiary_name' => 'AWS Cloud',
            'expense_cycle' => ExpenseCycle::BIENNIAL,
            'allocation_months' => 24,
            'allocation_start_month' => '2026-12',
            'transaction_date' => '2026-12-02',
            'created_by' => $manager->id,
        ]);

        $alloc = FinancialExpenseAllocation::create([
            'transaction_id' => $trx->id,
            'category_id' => $category->id,
            'account_id' => $account->id,
            'allocation_month' => '2026-12',
            'installment_date' => '2026-12-02',
            'installment_number' => 1,
            'total_installments' => 24,
            'currency' => 'EGP',
            'allocated_amount' => 1000,
            'amount_in_base_currency' => 1000,
            'status' => TransactionStatus::COMPLETED,
        ]);

        $this->assertSame(ExpenseCycle::BIENNIAL, $trx->fresh()->expense_cycle);
        $this->assertSame(24, $trx->fresh()->allocation_months);
        $this->assertCount(1, $trx->expenseAllocations);
        $this->assertSame('TRX-EXP-STEP1', $alloc->transaction->transaction_number);
        $this->assertSame('Step1 Bank', $alloc->account->name);
        $this->assertSame('سيرفرات سنوية اختبارية', $alloc->category->name);
    }
}
