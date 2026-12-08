<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_point_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('rule_id')->nullable()->constrained('performance_point_rules')->nullOnDelete();
            $table->string('rule_code', 64)->nullable();
            $table->string('idempotency_key', 140)->unique();
            $table->string('source_type', 32);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('stage', 40)->default('delivery');
            $table->integer('points');
            $table->string('status', 20)->default('applied');
            $table->date('work_date');
            $table->timestamp('planned_deadline')->nullable();
            $table->timestamp('effective_deadline')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->integer('delay_minutes')->default(0);
            $table->boolean('is_displaced_snapshot')->default(false);
            $table->string('shift_notes', 255)->nullable();
            $table->string('reason_ar', 500);
            $table->json('meta')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('waived_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('waived_reason', 500)->nullable();
            $table->timestamp('waived_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'work_date', 'status'], 'perf_entries_user_work_status_idx');
            $table->index(['source_type', 'source_id'], 'perf_entries_source_idx');
            $table->index(['status', 'work_date'], 'perf_entries_status_work_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_point_entries');
    }
};
