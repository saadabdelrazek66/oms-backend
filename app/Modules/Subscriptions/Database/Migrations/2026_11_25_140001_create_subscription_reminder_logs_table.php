<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_reminder_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained('subscriptions')->cascadeOnDelete();

            $table->date('target_expiry_date');
            $table->smallInteger('days_before');
            $table->string('channel', 30);
            $table->string('recipient', 191);
            $table->string('urgency_level', 30)->default('normal');

            $table->string('status', 20)->default('sent')->index();
            $table->boolean('is_test')->default(false)->index();
            $table->text('error_message')->nullable();
            $table->json('payload_snapshot')->nullable();
            $table->timestamp('sent_at')->nullable();

            $table->timestamps();

            $table->index(
                ['subscription_id', 'target_expiry_date', 'days_before', 'channel', 'is_test'],
                'sub_rem_idempotency_idx'
            );
            $table->index(['subscription_id', 'created_at'], 'sub_rem_history_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_reminder_logs');
    }
};
