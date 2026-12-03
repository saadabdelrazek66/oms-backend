<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->foreignId('pricing_service_id')->nullable()->constrained('pricing_services')->nullOnDelete();
            $table->string('service_name', 191);
            $table->string('service_code', 40)->nullable();
            $table->string('billing_type', 30)->default('fixed');
            $table->text('description')->nullable();
            $table->json('deliverables')->nullable();
            $table->decimal('quantity', 10, 2)->default(1);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('line_total', 15, 2);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['quotation_id', 'sort_order'], 'qi_quote_sort_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quotation_items');
    }
};
