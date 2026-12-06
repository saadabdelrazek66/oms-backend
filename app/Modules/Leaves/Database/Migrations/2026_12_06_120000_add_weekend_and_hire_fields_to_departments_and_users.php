<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->json('weekend_days')->nullable()->after('description');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->date('hire_date')->nullable()->after('working_days');
            $table->date('probation_ends_at')->nullable()->after('hire_date');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['hire_date', 'probation_ends_at']);
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->dropColumn('weekend_days');
        });
    }
};
