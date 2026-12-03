<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_credentials', function (Blueprint $table) {
            $table->string('email', 255)->nullable()->after('login_url');
            $table->string('backup_email', 255)->nullable()->after('username');
            $table->string('phone', 50)->nullable()->after('backup_email');
            $table->string('username', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('client_credentials', function (Blueprint $table) {
            $table->dropColumn(['email', 'backup_email', 'phone']);
        });
    }
};
