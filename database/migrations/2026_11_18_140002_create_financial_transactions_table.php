<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_transactions', function (Blueprint $table) {
            $table->id();
            $table->string('transaction_number', 40)->unique();
            $table->string('type', 20)->index(); // income, expense
            
            $table->foreignId('category_id')->constrained('financial_categories')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('financial_accounts')->restrictOnDelete();
            
            // Financial precision: maximum 999,999,999,999.99
            $table->decimal('amount', 15, 2)->unsigned();
            $table->string('currency', 3)->default('EGP');
            $table->decimal('exchange_rate', 10, 4)->default(1.0000);
            $table->decimal('amount_in_base_currency', 15, 2)->unsigned();
            
            $table->string('payment_method', 30)->default('cash');
            $table->string('reference_number', 100)->nullable();
            $table->string('status', 20)->default('completed')->index(); // completed, pending, voided
            
            // Flexible / Polymorphic Entity linking (User, Client, or External)
            $table->string('entity_type', 100)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('beneficiary_name', 191); // Auto-populated or manually entered
            
            // Contextual domain fields
            $table->string('revenue_nature', 30)->nullable(); // recurring_retainer, project_milestone, consultation, other
            $table->unsignedBigInteger('project_id')->nullable();
            $table->string('salary_month', 7)->nullable(); // YYYY-MM (e.g. 2026-10)
            
            // Transaction timing & Audit
            $table->date('transaction_date')->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            
            // Details & Attachments
            $table->text('description')->nullable();
            $table->string('attachment_path', 255)->nullable();
            $table->json('metadata')->nullable();
            
            $table->timestamps();
            $table->softDeletes();

            // High performance reporting indexes
            $table->index(['type', 'transaction_date']);
            $table->index(['category_id', 'transaction_date']);
            $table->index(['account_id', 'transaction_date']);
            $table->index(['entity_type', 'entity_id']);
            $table->index(['salary_month', 'entity_id']);
            $table->index(['status', 'transaction_date']);
            $table->index(['project_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_transactions');
    }
};
