<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tasks') && !Schema::hasColumn('tasks', 'completed_at')) {
            Schema::table('tasks', function (Blueprint $table) {
                $table->timestamp('completed_at')->nullable()->after('due_date');
                $table->index('completed_at', 'tasks_completed_at_idx');
            });

            DB::table('tasks')
                ->where('status', 'completed')
                ->whereNull('completed_at')
                ->update(['completed_at' => DB::raw('updated_at')]);
        }

        if (Schema::hasTable('quick_tasks') && !Schema::hasColumn('quick_tasks', 'completed_at')) {
            Schema::table('quick_tasks', function (Blueprint $table) {
                $table->timestamp('completed_at')->nullable()->after('deadline');
                $table->index('completed_at', 'quick_tasks_completed_at_idx');
            });

            DB::table('quick_tasks')
                ->where('status', 'completed')
                ->whereNull('completed_at')
                ->update(['completed_at' => DB::raw('updated_at')]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tasks') && Schema::hasColumn('tasks', 'completed_at')) {
            Schema::table('tasks', function (Blueprint $table) {
                $table->dropIndex('tasks_completed_at_idx');
                $table->dropColumn('completed_at');
            });
        }

        if (Schema::hasTable('quick_tasks') && Schema::hasColumn('quick_tasks', 'completed_at')) {
            Schema::table('quick_tasks', function (Blueprint $table) {
                $table->dropIndex('quick_tasks_completed_at_idx');
                $table->dropColumn('completed_at');
            });
        }
    }
};
