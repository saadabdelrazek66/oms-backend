<?php

namespace Tests\Feature\Attendance;

use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceBreak;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendanceFraudFlag;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Services\PermissionPresetService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep1SchemaTest extends TestCase
{
    use DatabaseTransactions;

    public function test_attendance_tables_exist_with_expected_columns(): void
    {
        $this->assertTrue(Schema::hasTable('attendance_policies'));
        $this->assertTrue(Schema::hasColumns('attendance_policies', [
            'office_name',
            'office_latitude',
            'office_longitude',
            'office_radius_meters',
            'max_gps_accuracy_meters',
            'allowed_office_ips',
            'onsite_verification_mode',
            'grace_minutes',
            'require_device_binding',
            'auto_approve_first_device',
            'require_webauthn_for_remote',
            'heartbeat_interval_seconds',
            'idle_threshold_minutes',
            'remote_presence_checks_enabled',
            'remote_presence_checks_count',
            'presence_check_timeout_minutes',
            'auto_close_incomplete_after_hours',
            'updated_by',
        ]));

        $this->assertTrue(Schema::hasTable('attendance_devices'));
        $this->assertTrue(Schema::hasColumns('attendance_devices', [
            'user_id',
            'device_fingerprint',
            'device_label',
            'user_agent',
            'platform',
            'webauthn_credential_id',
            'webauthn_public_key',
            'status',
            'approved_by',
            'approved_at',
            'last_used_at',
            'last_ip',
        ]));

        $this->assertTrue(Schema::hasTable('attendance_records'));
        $this->assertTrue(Schema::hasColumns('attendance_records', [
            'user_id',
            'work_date',
            'work_type_snapshot',
            'check_in_at',
            'check_out_at',
            'device_id',
            'check_in_ip',
            'check_in_lat',
            'check_in_lng',
            'gps_accuracy_meters',
            'distance_from_office_meters',
            'verification_method',
            'webauthn_verified',
            'active_minutes',
            'idle_minutes',
            'break_minutes',
            'worked_minutes',
            'late_minutes',
            'verification_score',
            'status',
            'leave_request_id',
            'resolution_type',
        ]));

        $this->assertTrue(Schema::hasTable('attendance_breaks'));
        $this->assertTrue(Schema::hasColumns('attendance_breaks', [
            'attendance_record_id',
            'user_id',
            'started_at',
            'ended_at',
            'duration_minutes',
            'notes',
        ]));

        $this->assertTrue(Schema::hasTable('attendance_presence_checks'));
        $this->assertTrue(Schema::hasColumns('attendance_presence_checks', [
            'attendance_record_id',
            'user_id',
            'challenge_code',
            'dispatched_at',
            'expires_at',
            'responded_at',
            'webauthn_verified',
            'response_ip',
            'status',
        ]));

        $this->assertTrue(Schema::hasTable('attendance_fraud_flags'));
        $this->assertTrue(Schema::hasColumns('attendance_fraud_flags', [
            'attendance_record_id',
            'user_id',
            'flag_type',
            'severity',
            'description',
            'meta',
            'is_resolved',
            'resolved_by',
            'resolved_at',
            'resolution_note',
        ]));
    }

    public function test_permissions_and_presets_include_attendance_codes(): void
    {
        $this->seed(AttendancePermissionSeeder::class);

        $expectedCodes = [
            'attendance.clock',
            'attendance.view_own',
            'attendance.view_team',
            'attendance.manage_reviews',
            'attendance.manage_settings',
        ];

        foreach ($expectedCodes as $code) {
            $this->assertDatabaseHas('permissions', [
                'code' => $code,
                'module' => 'attendance',
            ]);
        }

        $presets = PermissionPresetService::getPresets();
        $this->assertContains('attendance.clock', $presets['graphic_designer']['permissions']);
        $this->assertContains('attendance.view_own', $presets['graphic_designer']['permissions']);
        $this->assertContains('attendance.view_team', $presets['team_leader']['permissions']);
        $this->assertContains('attendance.view_team', $presets['full_employee']['permissions']);
    }

    public function test_policy_models_and_user_relationships_work_with_enum_casts(): void
    {
        $policy = AttendancePolicy::current();
        $this->assertInstanceOf(AttendancePolicy::class, $policy);
        $this->assertSame(OnsiteVerificationMode::EITHER, $policy->onsite_verification_mode);
        $this->assertIsArray($policy->allowed_office_ips);

        $user = User::factory()->create(['role' => 'employee']);

        $device = AttendanceDevice::create([
            'user_id' => $user->id,
            'device_fingerprint' => 'fp-step1-test-12345',
            'device_label' => 'Chrome Windows',
            'status' => DeviceStatus::APPROVED,
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        $record = AttendanceRecord::create([
            'user_id' => $user->id,
            'work_date' => '2026-12-06',
            'work_type_snapshot' => 'remote',
            'check_in_at' => now(),
            'device_id' => $device->id,
            'verification_score' => 95,
            'status' => AttendanceStatus::PRESENT,
        ]);

        $break = AttendanceBreak::create([
            'attendance_record_id' => $record->id,
            'user_id' => $user->id,
            'started_at' => now(),
            'duration_minutes' => 15,
            'notes' => 'استراحة قصيرة',
        ]);

        $check = AttendancePresenceCheck::create([
            'attendance_record_id' => $record->id,
            'user_id' => $user->id,
            'challenge_code' => 'CHK-9912',
            'dispatched_at' => now(),
            'expires_at' => now()->addMinutes(10),
            'status' => PresenceCheckStatus::CONFIRMED,
        ]);

        $flag = AttendanceFraudFlag::create([
            'attendance_record_id' => $record->id,
            'user_id' => $user->id,
            'flag_type' => FraudFlagType::IDLE_TIMEOUT,
            'severity' => 'medium',
            'description' => 'توقف النشاط عن العمل لفترة طويلة',
            'meta' => ['idle_minutes' => 25],
        ]);

        $this->assertCount(1, $user->attendanceDevices);
        $this->assertCount(1, $user->attendanceRecords);
        $this->assertSame($device->id, $record->device->id);
        $this->assertSame($break->id, $record->breaks->first()->id);
        $this->assertSame(PresenceCheckStatus::CONFIRMED, $record->presenceChecks->first()->status);
        $this->assertSame(FraudFlagType::IDLE_TIMEOUT, $record->fraudFlags->first()->flag_type);
        $this->assertSame(['idle_minutes' => 25], $flag->fresh()->meta);
    }

    public function test_meta_endpoint_returns_enums_for_authorized_user_and_denies_unauthorized(): void
    {
        $this->seed(AttendancePermissionSeeder::class);

        $authorized = User::factory()->create([
            'role' => 'employee',
            'has_custom_permissions' => true,
        ]);
        $perm = Permission::where('code', 'attendance.clock')->firstOrFail();
        $authorized->permissions()->sync([$perm->id]);

        Sanctum::actingAs($authorized);
        $response = $this->getJson('/api/attendance/meta');
        $response->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonStructure([
                'status',
                'data' => [
                    'onsite_verification_modes',
                    'attendance_statuses',
                    'presence_check_statuses',
                    'fraud_flag_types',
                    'device_statuses',
                ],
            ]);

        $unauthorized = User::factory()->create([
            'role' => 'employee',
            'has_custom_permissions' => true,
        ]);
        $unauthorized->permissions()->sync([]);

        Sanctum::actingAs($unauthorized);
        $this->getJson('/api/attendance/meta')->assertForbidden();
    }
}
