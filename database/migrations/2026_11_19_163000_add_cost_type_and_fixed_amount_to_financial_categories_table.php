<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_categories', function (Blueprint $table) {
            $table->string('cost_type', 20)->default('variable')->after('type'); // fixed, variable
            $table->decimal('fixed_amount', 15, 2)->nullable()->after('cost_type');
        });

        // ترقية وتثبيت قسم إيجار المقر كقسم أساسي للنظام بنوع مصروف ثابت
        DB::table('financial_categories')
            ->where('slug', 'office_rent')
            ->update([
                'is_system' => true,
                'cost_type' => 'fixed',
            ]);
    }

    public function down(): void
    {
        Schema::table('financial_categories', function (Blueprint $table) {
            $table->dropColumn(['cost_type', 'fixed_amount']);
        });
    }
};

