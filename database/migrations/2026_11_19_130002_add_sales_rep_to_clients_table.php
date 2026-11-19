<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            if (!Schema::hasColumn('clients', 'sales_rep_id')) {
                $table->foreignId('sales_rep_id')
                    ->nullable()
                    ->after('name')
                    ->constrained('users')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('clients', 'custom_commission_rate')) {
                $table->decimal('custom_commission_rate', 10, 2)
                    ->nullable()
                    ->after('sales_rep_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            if (Schema::hasColumn('clients', 'sales_rep_id')) {
                $table->dropForeign(['sales_rep_id']);
            }
            $table->dropColumn(['sales_rep_id', 'custom_commission_rate']);
        });
    }
};

