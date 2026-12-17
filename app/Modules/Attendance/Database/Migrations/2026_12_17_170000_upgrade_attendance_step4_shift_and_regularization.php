<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_policies', function (Blueprint $table) {
            if (!Schema::hasColumn('attendance_policies', 'early_leave_grace_minutes')) {
                $table->unsignedInteger('early_leave_grace_minutes')->default(10)->after('grace_minutes');
            }
            if (!Schema::hasColumn('attendance_policies', 'max_break_minutes_per_day')) {
                $table->unsignedInteger('max_break_minutes_per_day')->default(60)->after('early_leave_grace_minutes');
            }
            if (!Schema::hasColumn('attendance_policies', 'overtime_threshold_minutes')) {
                $table->unsignedInteger('overtime_threshold_minutes')->default(15)->after('max_break_minutes_per_day');
            }
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            if (!Schema::hasColumn('attendance_records', 'early_leave_minutes')) {
                $table->unsignedInteger('early_leave_minutes')->default(0)->after('late_minutes');
            }
            if (!Schema::hasColumn('attendance_records', 'overtime_minutes')) {
                $table->unsignedInteger('overtime_minutes')->default(0)->after('early_leave_minutes');
            }
            if (!Schema::hasColumn('attendance_records', 'overtime_approved')) {
                $table->boolean('overtime_approved')->default(false)->after('overtime_minutes');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            foreach (['overtime_approved', 'overtime_minutes', 'early_leave_minutes'] as $col) {
                if (Schema::hasColumn('attendance_records', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('attendance_policies', function (Blueprint $table) {
            foreach (['overtime_threshold_minutes', 'max_break_minutes_per_day', 'early_leave_grace_minutes'] as $col) {
                if (Schema::hasColumn('attendance_policies', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
