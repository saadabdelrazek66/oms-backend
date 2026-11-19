<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. جدول مهام المشاريع (tasks)
        Schema::table('tasks', function (Blueprint $table) {
            if (!Schema::hasColumn('tasks', 'task_cost')) {
                $table->decimal('task_cost', 10, 2)->nullable()->after('estimated_hours');
            }
            if (!Schema::hasColumn('tasks', 'settlement_status')) {
                $table->string('settlement_status', 30)->default('unpaid')->index()->after('task_cost');
            }
            if (!Schema::hasColumn('tasks', 'settled_at')) {
                $table->timestamp('settled_at')->nullable()->after('settlement_status');
            }
            if (!Schema::hasColumn('tasks', 'financial_transaction_id')) {
                $table->foreignId('financial_transaction_id')
                    ->nullable()
                    ->after('settled_at')
                    ->constrained('financial_transactions')
                    ->nullOnDelete();
            }
        });

        // 2. جدول المهام السريعة (quick_tasks)
        Schema::table('quick_tasks', function (Blueprint $table) {
            if (!Schema::hasColumn('quick_tasks', 'task_cost')) {
                $table->decimal('task_cost', 10, 2)->nullable()->after('estimated_hours');
            }
            if (!Schema::hasColumn('quick_tasks', 'settlement_status')) {
                $table->string('settlement_status', 30)->default('unpaid')->index()->after('task_cost');
            }
            if (!Schema::hasColumn('quick_tasks', 'settled_at')) {
                $table->timestamp('settled_at')->nullable()->after('settlement_status');
            }
            if (!Schema::hasColumn('quick_tasks', 'financial_transaction_id')) {
                $table->foreignId('financial_transaction_id')
                    ->nullable()
                    ->after('settled_at')
                    ->constrained('financial_transactions')
                    ->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            if (Schema::hasColumn('tasks', 'financial_transaction_id')) {
                $table->dropForeign(['financial_transaction_id']);
            }
            $table->dropColumn(['task_cost', 'settlement_status', 'settled_at', 'financial_transaction_id']);
        });

        Schema::table('quick_tasks', function (Blueprint $table) {
            if (Schema::hasColumn('quick_tasks', 'financial_transaction_id')) {
                $table->dropForeign(['financial_transaction_id']);
            }
            $table->dropColumn(['task_cost', 'settlement_status', 'settled_at', 'financial_transaction_id']);
        });
    }
};

