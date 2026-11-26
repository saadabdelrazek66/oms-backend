<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_workload_allocations', function (Blueprint $table) {
            if (!Schema::hasColumn('task_workload_allocations', 'shift_source')) {
                $table->string('shift_source', 20)->default('manual')->after('is_shifted');
            }
            if (!Schema::hasColumn('task_workload_allocations', 'cascade_source_type')) {
                $table->string('cascade_source_type', 50)->nullable()->after('shift_reason');
            }
            if (!Schema::hasColumn('task_workload_allocations', 'cascade_source_id')) {
                $table->unsignedBigInteger('cascade_source_id')->nullable()->after('cascade_source_type');
            }

            $table->index(['cascade_source_type', 'cascade_source_id'], 'workload_cascade_source_idx');
        });
    }

    public function down(): void
    {
        Schema::table('task_workload_allocations', function (Blueprint $table) {
            $table->dropIndex('workload_cascade_source_idx');
            $cols = array_filter(
                ['shift_source', 'cascade_source_type', 'cascade_source_id'],
                fn ($c) => Schema::hasColumn('task_workload_allocations', $c)
            );
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
