<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $tables = ['projects', 'content_plans', 'plan_posts', 'quick_tasks'];

    public function up(): void
    {
        foreach ($this->tables as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (!Schema::hasColumn($tableName, 'archived_at')) {
                    $table->timestamp('archived_at')->nullable()->index();
                }
                if (!Schema::hasColumn($tableName, 'archived_by')) {
                    $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
                }
                if (!Schema::hasColumn($tableName, 'archive_reason')) {
                    $table->string('archive_reason', 500)->nullable();
                }
                if (!Schema::hasColumn($tableName, 'is_auto_archived')) {
                    $table->boolean('is_auto_archived')->default(false);
                }
                if (!Schema::hasColumn($tableName, 'archive_folder_id')) {
                    $table->foreignId('archive_folder_id')->nullable()->constrained('archive_folders')->nullOnDelete();
                }

                $table->index(['archived_at', 'archive_folder_id'], "{$tableName}_archive_lookup_idx");
            });
        }
    }

    public function down(): void
    {
        foreach ($this->tables as $tableName) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (Schema::hasColumn($tableName, 'archive_folder_id')) {
                    $table->dropIndex("{$tableName}_archive_lookup_idx");
                    $table->dropConstrainedForeignId('archive_folder_id');
                }
                if (Schema::hasColumn($tableName, 'archived_by')) {
                    $table->dropConstrainedForeignId('archived_by');
                }
                $cols = array_filter(
                    ['archived_at', 'archive_reason', 'is_auto_archived'],
                    fn ($c) => Schema::hasColumn($tableName, $c)
                );
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
