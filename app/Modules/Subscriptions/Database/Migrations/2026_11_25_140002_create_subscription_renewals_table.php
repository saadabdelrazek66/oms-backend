<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('subscriptions')->cascadeOnDelete();

            $table->date('previous_expiry_date');
            $table->date('new_expiry_date');
            $table->decimal('amount_paid', 15, 2)->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('billing_cycle', 30);
            $table->string('invoice_reference', 191)->nullable();

            $table->foreignId('renewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('renewed_at');
            $table->text('notes')->nullable();

            $table->timestamps();

            $table->index(['subscription_id', 'renewed_at'], 'sub_renewals_hist_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_renewals');
    }
};
