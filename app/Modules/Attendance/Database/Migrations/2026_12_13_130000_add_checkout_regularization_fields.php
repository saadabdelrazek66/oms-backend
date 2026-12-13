<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_policies', function (Blueprint $table) {
            $table->unsignedTinyInteger('monthly_forgot_checkout_allowance')
                ->default(2)
                ->after('auto_close_incomplete_after_hours');
            $table->boolean('checkout_reminder_enabled')
                ->default(true)
                ->after('monthly_forgot_checkout_allowance');
            $table->unsignedSmallInteger('checkout_reminder_delay_minutes')
                ->default(20)
                ->after('checkout_reminder_enabled');
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            $table->timestamp('last_verified_work_at')
                ->nullable()
                ->after('last_activity_at');
            $table->timestamp('auto_closed_at')
                ->nullable()
                ->after('resolved_at');
            $table->string('regularization_status', 24)
                ->nullable()
                ->after('auto_closed_at');
            $table->timestamp('requested_check_out_at')
                ->nullable()
                ->after('regularization_status');
            $table->text('regularization_reason')
                ->nullable()
                ->after('requested_check_out_at');
            $table->timestamp('regularization_submitted_at')
                ->nullable()
                ->after('regularization_reason');

            $table->index(['user_id', 'regularization_status'], 'att_records_user_reg_status_idx');
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropIndex('att_records_user_reg_status_idx');
            $table->dropColumn([
                'last_verified_work_at',
                'auto_closed_at',
                'regularization_status',
                'requested_check_out_at',
                'regularization_reason',
                'regularization_submitted_at',
            ]);
        });

        Schema::table('attendance_policies', function (Blueprint $table) {
            $table->dropColumn([
                'monthly_forgot_checkout_allowance',
                'checkout_reminder_enabled',
                'checkout_reminder_delay_minutes',
            ]);
        });
    }
};
