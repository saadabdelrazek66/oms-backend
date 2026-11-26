<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 191);
            $table->string('category', 50)->index();
            $table->string('provider_name', 191);
            $table->string('domain_or_identifier', 191)->nullable();
            $table->string('management_url', 500)->nullable();
            $table->string('account_email', 191)->nullable();

            $table->decimal('amount', 15, 2)->default(0);
            $table->string('currency', 3)->default('USD');
            $table->string('billing_cycle', 30)->default('annual')->index();
            $table->unsignedSmallInteger('custom_cycle_days')->nullable();

            $table->date('start_date');
            $table->date('next_expiry_date')->index();
            $table->timestamp('last_renewed_at')->nullable();

            $table->boolean('auto_renew')->default(false);
            $table->string('status', 30)->default('active')->index();
            $table->unsignedSmallInteger('grace_period_days')->default(7);

            $table->json('channels');
            $table->json('reminder_days_before');
            $table->json('notify_user_ids')->nullable();
            $table->json('notify_emails')->nullable();

            $table->text('notes')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'next_expiry_date'], 'sub_status_expiry_idx');
            $table->index(['category', 'status'], 'sub_cat_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
