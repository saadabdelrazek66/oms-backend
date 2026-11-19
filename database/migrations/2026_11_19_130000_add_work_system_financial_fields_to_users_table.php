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
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'default_task_rate')) {
                $table->decimal('default_task_rate', 10, 2)->nullable()->after('salary');
            }
            if (!Schema::hasColumn('users', 'commission_type')) {
                $table->string('commission_type', 30)->nullable()->after('default_task_rate');
            }
            if (!Schema::hasColumn('users', 'commission_rate')) {
                $table->decimal('commission_rate', 10, 2)->nullable()->after('commission_type');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['default_task_rate', 'commission_type', 'commission_rate']);
        });
    }
};

