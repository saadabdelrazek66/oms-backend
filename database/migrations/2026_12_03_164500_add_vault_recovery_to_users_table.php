<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('vault_recovery_codes')->nullable()->after('vault_pin');
            $table->timestamp('vault_pin_updated_at')->nullable()->after('vault_recovery_codes');
            $table->timestamp('vault_recovery_codes_generated_at')->nullable()->after('vault_pin_updated_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'vault_recovery_codes',
                'vault_pin_updated_at',
                'vault_recovery_codes_generated_at',
            ]);
        });
    }
};
