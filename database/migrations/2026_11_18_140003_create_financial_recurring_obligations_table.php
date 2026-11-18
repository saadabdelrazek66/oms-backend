<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_recurring_obligations', function (Blueprint $table) {
            $table->id();
            $table->string('name', 191);
            $table->string('type', 20)->index(); // income, expense
            
            $table->foreignId('category_id')->constrained('financial_categories')->restrictOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('financial_accounts')->nullOnDelete();
            
            $table->decimal('amount', 15, 2)->unsigned();
            $table->string('currency', 3)->default('EGP');
            $table->string('frequency', 20)->default('monthly'); // monthly, quarterly, yearly
            
            // Entity reference
            $table->string('entity_type', 100)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('beneficiary_name', 191)->nullable();
            
            // Dates
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_due_date')->index();
            $table->date('last_recorded_date')->nullable();
            
            $table->boolean('auto_record')->default(false); // auto generate transaction on due date
            $table->boolean('is_active')->default(true)->index();
            $table->text('notes')->nullable();
            
            $table->timestamps();
            $table->softDeletes();

            $table->index(['type', 'is_active', 'next_due_date'], 'rec_obligations_due_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_recurring_obligations');
    }
};
