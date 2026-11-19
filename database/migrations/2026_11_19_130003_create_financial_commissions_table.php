<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('financial_commissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->foreignId('source_transaction_id')->nullable()->constrained('financial_transactions')->nullOnDelete();
            $table->decimal('revenue_amount', 15, 2)->unsigned();
            $table->string('commission_type', 30)->default('percentage'); // percentage | fixed
            $table->decimal('commission_rate', 10, 2);
            $table->decimal('commission_amount', 15, 2)->unsigned();
            $table->string('status', 30)->default('pending')->index(); // pending | approved | paid | cancelled
            $table->foreignId('paid_transaction_id')->nullable()->constrained('financial_transactions')->nullOnDelete();
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('financial_commissions');
    }
};

