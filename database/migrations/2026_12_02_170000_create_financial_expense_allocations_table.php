<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_categories', function (Blueprint $table) {
            $table->string('default_expense_cycle', 30)->default('unscheduled')->after('fixed_amount');
            $table->unsignedSmallInteger('default_allocation_months')->default(1)->after('default_expense_cycle');
        });

        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->string('expense_cycle', 30)->nullable()->index()->after('salary_month');
            $table->unsignedSmallInteger('allocation_months')->default(1)->after('expense_cycle');
            $table->string('allocation_start_month', 7)->nullable()->index()->after('allocation_months');
        });

        Schema::create('financial_expense_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transaction_id')->constrained('financial_transactions')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('financial_categories')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('financial_accounts')->restrictOnDelete();
            $table->string('allocation_month', 7)->index();
            $table->date('installment_date')->index();
            $table->unsignedSmallInteger('installment_number');
            $table->unsignedSmallInteger('total_installments');
            $table->string('currency', 10)->default('EGP');
            $table->decimal('allocated_amount', 15, 2);
            $table->decimal('amount_in_base_currency', 15, 2);
            $table->string('status', 20)->default('completed')->index();
            $table->timestamps();

            $table->unique(['transaction_id', 'installment_number'], 'fea_trx_inst_unique');
            $table->index(['allocation_month', 'status'], 'fea_month_status_idx');
            $table->index(['installment_date', 'status'], 'fea_date_status_idx');
            $table->index(['category_id', 'allocation_month', 'status'], 'fea_cat_month_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_expense_allocations');

        Schema::table('financial_transactions', function (Blueprint $table) {
            $table->dropColumn(['expense_cycle', 'allocation_months', 'allocation_start_month']);
        });

        Schema::table('financial_categories', function (Blueprint $table) {
            $table->dropColumn(['default_expense_cycle', 'default_allocation_months']);
        });
    }
};
