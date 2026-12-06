<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->string('color', 20)->default('#38bdf8');
            $table->string('deduction_source', 20)->default('independent'); // independent, from_annual, unpaid
            $table->decimal('default_annual_days', 6, 2)->unsigned()->default(0);
            $table->unsignedSmallInteger('min_notice_days')->default(0);
            $table->unsignedSmallInteger('allow_backdated_days')->default(0);
            $table->unsignedSmallInteger('max_consecutive_days')->nullable();
            $table->boolean('requires_attachment')->default(false);
            $table->unsignedSmallInteger('attachment_after_days')->nullable();
            $table->boolean('counts_weekends')->default(false);
            $table->boolean('counts_holidays')->default(false);
            $table->boolean('allow_half_day')->default(true);
            $table->boolean('is_paid')->default(true);
            $table->json('eligible_work_types')->nullable();
            $table->boolean('is_system')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'sort_order'], 'lt_active_sort_idx');
            $table->index('deduction_source', 'lt_source_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_types');
    }
};
