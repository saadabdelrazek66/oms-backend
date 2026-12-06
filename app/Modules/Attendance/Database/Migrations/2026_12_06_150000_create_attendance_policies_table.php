<?php

use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_policies', function (Blueprint $table) {
            $table->id();
            $table->string('office_name', 150)->default('المقر الرئيسي');
            $table->decimal('office_latitude', 10, 7)->nullable();
            $table->decimal('office_longitude', 10, 7)->nullable();
            $table->unsignedInteger('office_radius_meters')->default(150);
            $table->unsignedInteger('max_gps_accuracy_meters')->default(150);
            $table->json('allowed_office_ips')->nullable();
            $table->string('onsite_verification_mode', 32)->default(OnsiteVerificationMode::BOTH->value);
            $table->unsignedSmallInteger('grace_minutes')->default(15);
            $table->boolean('require_device_binding')->default(true);
            $table->boolean('auto_approve_first_device')->default(true);
            $table->boolean('require_webauthn_for_remote')->default(false);
            $table->unsignedSmallInteger('heartbeat_interval_seconds')->default(60);
            $table->unsignedSmallInteger('idle_threshold_minutes')->default(15);
            $table->boolean('remote_presence_checks_enabled')->default(true);
            $table->unsignedTinyInteger('remote_presence_checks_count')->default(3);
            $table->unsignedSmallInteger('presence_check_timeout_minutes')->default(10);
            $table->unsignedSmallInteger('auto_close_incomplete_after_hours')->default(16);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_policies');
    }
};
