<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('clients')) {
            return;
        }

        Schema::table('clients', function (Blueprint $table) {
            if (!Schema::hasColumn('clients', 'archived_at')) {
                $table->timestamp('archived_at')->nullable()->index();
            }
            if (!Schema::hasColumn('clients', 'archived_by')) {
                $table->foreignId('archived_by')->nullable()->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('clients', 'archive_reason')) {
                $table->string('archive_reason', 500)->nullable();
            }
            if (!Schema::hasColumn('clients', 'is_auto_archived')) {
                $table->boolean('is_auto_archived')->default(false);
            }
            if (!Schema::hasColumn('clients', 'archive_folder_id')) {
                $table->foreignId('archive_folder_id')->nullable()->constrained('archive_folders')->nullOnDelete();
            }

            $table->index(['archived_at', 'archive_folder_id'], 'clients_archive_lookup_idx');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('clients')) {
            return;
        }

        Schema::table('clients', function (Blueprint $table) {
            if (Schema::hasColumn('clients', 'archive_folder_id')) {
                $table->dropIndex('clients_archive_lookup_idx');
                $table->dropConstrainedForeignId('archive_folder_id');
            }
            if (Schema::hasColumn('clients', 'archived_by')) {
                $table->dropConstrainedForeignId('archived_by');
            }

            $cols = array_filter(
                ['archived_at', 'archive_reason', 'is_auto_archived'],
                fn ($c) => Schema::hasColumn('clients', $c)
            );
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
