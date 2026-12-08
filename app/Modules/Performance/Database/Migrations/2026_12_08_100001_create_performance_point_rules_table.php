<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_point_rules', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name_ar', 120);
            $table->string('description_ar', 500)->nullable();
            $table->string('category', 32)->default('timeliness');
            $table->integer('points');
            $table->unsignedInteger('grace_minutes')->default(30);
            $table->unsignedInteger('min_delay_minutes')->nullable();
            $table->unsignedInteger('max_delay_minutes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['category', 'is_active'], 'perf_rules_cat_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_point_rules');
    }
};
