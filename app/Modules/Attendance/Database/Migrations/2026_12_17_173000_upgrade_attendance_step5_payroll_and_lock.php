<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_policies', function (Blueprint $table) {
            if (!Schema::hasColumn('attendance_policies', 'unexcused_absence_deduction_days')) {
                $table->decimal('unexcused_absence_deduction_days', 4, 2)
                    ->default(1.00)
                    ->after('overtime_threshold_minutes');
            }
            if (!Schema::hasColumn('attendance_policies', 'late_deduction_enabled')) {
                $table->boolean('late_deduction_enabled')
                    ->default(false)
                    ->after('unexcused_absence_deduction_days');
            }
            if (!Schema::hasColumn('attendance_policies', 'late_monthly_free_minutes')) {
                $table->unsignedInteger('late_monthly_free_minutes')
                    ->default(45)
                    ->after('late_deduction_enabled');
            }
            if (!Schema::hasColumn('attendance_policies', 'late_minutes_per_deduction_unit')) {
                $table->unsignedInteger('late_minutes_per_deduction_unit')
                    ->default(60)
                    ->after('late_monthly_free_minutes');
            }
            if (!Schema::hasColumn('attendance_policies', 'late_deduction_unit_hours')) {
                $table->decimal('late_deduction_unit_hours', 4, 2)
                    ->default(1.00)
                    ->after('late_minutes_per_deduction_unit');
            }
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            if (!Schema::hasColumn('attendance_records', 'penalty_exempted')) {
                $table->boolean('penalty_exempted')->default(false)->after('overtime_approved');
            }
            if (!Schema::hasColumn('attendance_records', 'penalty_exemption_reason')) {
                $table->string('penalty_exemption_reason', 255)->nullable()->after('penalty_exempted');
            }
        });

        if (!Schema::hasTable('attendance_month_locks')) {
            Schema::create('attendance_month_locks', function (Blueprint $table) {
                $table->id();
                $table->string('month', 7)->unique();
                $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('locked_at')->nullable();
                $table->string('notes', 500)->nullable();
                $table->string('unlock_reason', 255)->nullable();
                $table->json('summary_snapshot')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_month_locks');

        Schema::table('attendance_records', function (Blueprint $table) {
            foreach (['penalty_exemption_reason', 'penalty_exempted'] as $col) {
                if (Schema::hasColumn('attendance_records', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('attendance_policies', function (Blueprint $table) {
            foreach ([
                'late_deduction_unit_hours',
                'late_minutes_per_deduction_unit',
                'late_monthly_free_minutes',
                'late_deduction_enabled',
                'unexcused_absence_deduction_days',
            ] as $col) {
                if (Schema::hasColumn('attendance_policies', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
