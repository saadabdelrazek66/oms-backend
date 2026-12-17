<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->smallInteger('webauthn_public_key_alg')->nullable()->after('webauthn_public_key');
            $table->unsignedBigInteger('webauthn_sign_count')->default(0)->after('webauthn_public_key_alg');
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->foreignId('check_out_device_id')
                ->nullable()
                ->after('device_id')
                ->constrained('attendance_devices')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropConstrainedForeignId('check_out_device_id');
        });

        Schema::table('attendance_devices', function (Blueprint $table) {
            $table->dropColumn(['webauthn_public_key_alg', 'webauthn_sign_count']);
        });
    }
};
