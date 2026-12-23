<?php

use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ensure all core and module permissions exist in production after deploy/migrate.
     */
    public function up(): void
    {
        if (!Schema::hasTable('permissions')) {
            return;
        }

        app(PermissionSeeder::class)->run();
    }

    /**
     * Non-destructive reverse: keep permissions intact.
     */
    public function down(): void
    {
        // Intentionally left empty to avoid dropping active user permissions.
    }
};
