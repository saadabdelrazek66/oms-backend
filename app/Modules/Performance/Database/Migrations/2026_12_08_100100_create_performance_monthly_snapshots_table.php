<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_monthly_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('month', 7);
            $table->integer('net_points')->default(0);
            $table->integer('earned_points')->default(0);
            $table->integer('deducted_points')->default(0);
            $table->integer('waived_points')->default(0);
            $table->unsignedInteger('entries_count')->default(0);
            $table->unsignedInteger('on_time_count')->default(0);
            $table->unsignedInteger('late_count')->default(0);
            $table->unsignedTinyInteger('on_time_rate')->default(100);
            $table->unsignedInteger('displaced_protected_count')->default(0);
            $table->integer('lifetime_points')->default(0);
            $table->unsignedSmallInteger('rank')->default(0);
            $table->string('tier_key', 32)->default('neutral');
            $table->string('tier_label', 64)->default('بدون تقييمات بعد');
            $table->boolean('is_locked')->default(false);
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'month'], 'perf_snapshots_user_month_unique');
            $table->index(['month', 'rank'], 'perf_snapshots_month_rank_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_monthly_snapshots');
    }
};
