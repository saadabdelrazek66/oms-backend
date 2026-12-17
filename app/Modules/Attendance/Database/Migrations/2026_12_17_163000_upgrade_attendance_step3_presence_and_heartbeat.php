<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_presence_checks', function (Blueprint $table) {
            if (!Schema::hasColumn('attendance_presence_checks', 'failed_attempts')) {
                $table->unsignedSmallInteger('failed_attempts')->default(0)->after('status');
            }
            if (!Schema::hasColumn('attendance_presence_checks', 'challenge_payload')) {
                $table->json('challenge_payload')->nullable()->after('failed_attempts');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendance_presence_checks', function (Blueprint $table) {
            foreach (['challenge_payload', 'failed_attempts'] as $col) {
                if (Schema::hasColumn('attendance_presence_checks', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
