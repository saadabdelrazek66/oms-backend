<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained('pricing_categories')->nullOnDelete();
            $table->string('code', 40)->nullable()->unique();
            $table->string('name', 191);
            $table->text('summary')->nullable();
            $table->json('deliverables');
            $table->string('billing_type', 30)->default('fixed');
            $table->decimal('unit_price', 15, 2)->unsigned();
            $table->string('currency', 3)->default('EGP');
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['category_id', 'is_active', 'sort_order'], 'ps_cat_active_sort_idx');
            $table->index(['billing_type', 'is_active'], 'ps_billing_active_idx');
            $table->index(['is_active', 'sort_order'], 'ps_active_sort_idx');
            $table->index('name', 'ps_name_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_services');
    }
};
