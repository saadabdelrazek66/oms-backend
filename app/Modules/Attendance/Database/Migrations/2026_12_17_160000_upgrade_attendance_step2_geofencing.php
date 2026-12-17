<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('attendance_locations')) {
            Schema::create('attendance_locations', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('code', 40)->nullable()->unique();
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->unsignedInteger('radius_meters')->default(150);
                $table->json('allowed_ips')->nullable();
                $table->boolean('is_active')->default(true)->index();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        Schema::table('attendance_policies', function (Blueprint $table) {
            if (!Schema::hasColumn('attendance_policies', 'enforce_onsite_location_on_checkout')) {
                $table->boolean('enforce_onsite_location_on_checkout')
                    ->default(false)
                    ->after('onsite_verification_mode');
            }
        });

        Schema::table('attendance_records', function (Blueprint $table) {
            if (!Schema::hasColumn('attendance_records', 'check_in_location_id')) {
                $table->foreignId('check_in_location_id')
                    ->nullable()
                    ->after('check_out_device_id')
                    ->constrained('attendance_locations')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('attendance_records', 'check_out_location_id')) {
                $table->foreignId('check_out_location_id')
                    ->nullable()
                    ->after('check_in_location_id')
                    ->constrained('attendance_locations')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('attendance_records', 'check_out_lat')) {
                $table->decimal('check_out_lat', 10, 7)->nullable()->after('check_in_lng');
            }
            if (!Schema::hasColumn('attendance_records', 'check_out_lng')) {
                $table->decimal('check_out_lng', 10, 7)->nullable()->after('check_out_lat');
            }
            if (!Schema::hasColumn('attendance_records', 'check_out_gps_accuracy_meters')) {
                $table->unsignedInteger('check_out_gps_accuracy_meters')->nullable()->after('gps_accuracy_meters');
            }
            if (!Schema::hasColumn('attendance_records', 'check_out_distance_meters')) {
                $table->unsignedInteger('check_out_distance_meters')->nullable()->after('distance_from_office_meters');
            }
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            foreach (['check_out_location_id', 'check_in_location_id'] as $fkCol) {
                if (Schema::hasColumn('attendance_records', $fkCol)) {
                    $table->dropConstrainedForeignId($fkCol);
                }
            }
            foreach ([
                'check_out_lat',
                'check_out_lng',
                'check_out_gps_accuracy_meters',
                'check_out_distance_meters',
            ] as $col) {
                if (Schema::hasColumn('attendance_records', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('attendance_policies', function (Blueprint $table) {
            if (Schema::hasColumn('attendance_policies', 'enforce_onsite_location_on_checkout')) {
                $table->dropColumn('enforce_onsite_location_on_checkout');
            }
        });

        Schema::dropIfExists('attendance_locations');
    }
};
