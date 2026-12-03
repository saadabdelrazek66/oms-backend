<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_adjustment_logs', function (Blueprint $table) {
            $table->id();
            $table->string('adjustment_type', 30);
            $table->decimal('adjustment_value', 15, 2);
            $table->string('rounding_mode', 20)->default('none');
            $table->string('scope_type', 30)->default('all'); // all, category, selected
            $table->foreignId('category_id')->nullable()->constrained('pricing_categories')->nullOnDelete();
            $table->unsignedInteger('affected_count')->default(0);
            $table->string('reason', 500)->nullable();
            $table->json('changes_snapshot');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['scope_type', 'created_at'], 'pal_scope_created_idx');
            $table->index('created_at', 'pal_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_adjustment_logs');
    }
};
