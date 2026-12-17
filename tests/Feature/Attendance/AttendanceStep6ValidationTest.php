<?php

namespace Tests\Feature\Attendance;

use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendancePresenceCheck;
use App\Modules\Attendance\Models\AttendanceRecord;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep6ValidationTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AttendancePermissionSeeder::class);
    }

    private function grantPermissions(User $user, array $codes): void
    {
        $ids = Permission::whereIn('code', $codes)->pluck('id')->all();
        $user->forceFill(['has_custom_permissions' => true])->save();
        $user->permissions()->sync($ids);
    }

    public function test_check_in_heartbeat_presence_and_webauthn_strict_validation(): void
    {
        $emp = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
        ]);
        $this->grantPermissions($emp, ['attendance.clock', 'attendance.view_own']);

        $policy = AttendancePolicy::current();
        $policy->forceFill(['require_webauthn_for_remote' => true])->save();

        AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'fp-strict-device-001',
            'webauthn_credential_id' => 'cred-bound-001',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);

        $revokedDevice = AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'fp-revoked-device-002',
            'status' => DeviceStatus::REVOKED,
        ]);

        Sanctum::actingAs($emp);

        // Short/malformed fingerprint rejected
        $this->postJson('/api/attendance/check-in', ['device_fingerprint' => 'short'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['device_fingerprint']);

        // Unpaired GPS lat without lng rejected
        $this->postJson('/api/attendance/check-in', [
            'device_fingerprint' => 'fp-strict-device-001',
            'lat' => 30.0444,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['lng']);

        // Null Island (0, 0) coordinate rejected
        $this->postJson('/api/attendance/check-in', [
            'device_fingerprint' => 'fp-strict-device-001',
            'lat' => 0,
            'lng' => 0,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['lat']);

        // Spoofed webauthn_verified=true without cryptographic challenge/signature rejected
        $this->postJson('/api/attendance/check-in', [
            'device_fingerprint' => 'fp-strict-device-001',
            'webauthn_verified' => true,
        ])->assertStatus(422)
            ->assertJsonValidationErrors([
                'webauthn_credential_id',
                'webauthn_challenge_id',
                'webauthn_client_data_json',
                'webauthn_authenticator_data',
                'webauthn_signature',
            ]);

        // Mismatched WebAuthn credential / missing public key rejected
        $challengeRes = $this->postJson('/api/attendance/webauthn/challenge', [
            'purpose' => 'assertion',
            'device_fingerprint' => 'fp-strict-device-001',
        ])->assertOk();

        $this->postJson('/api/attendance/check-in', [
            'device_fingerprint' => 'fp-strict-device-001',
            'webauthn_verified' => true,
            'webauthn_credential_id' => 'cred-fake-999',
            'webauthn_challenge_id' => $challengeRes->json('data.challenge_id'),
            'webauthn_client_data_json' => rtrim(strtr(base64_encode(json_encode([
                'type' => 'webauthn.get',
                'challenge' => $challengeRes->json('data.challenge'),
                'origin' => 'http://localhost',
            ])), '+/', '-_'), '='),
            'webauthn_authenticator_data' => rtrim(strtr(base64_encode(hash('sha256', 'localhost', true) . "\x01\x00\x00\x00\x01"), '+/', '-_'), '='),
            'webauthn_signature' => rtrim(strtr(base64_encode('invalid-sig-bytes-0123456789'), '+/', '-_'), '='),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['webauthn_credential_id']);

        // Binding WebAuthn onto a revoked device rejected
        $regChallengeRes = $this->postJson('/api/attendance/webauthn/challenge', [
            'purpose' => 'register',
        ])->assertOk();

        $this->postJson("/api/attendance/my-devices/{$revokedDevice->id}/webauthn", [
            'challenge_id' => $regChallengeRes->json('data.challenge_id'),
            'webauthn_credential_id' => 'cred-new-111',
            'webauthn_public_key' => str_repeat('A', 64),
            'client_data_json' => rtrim(strtr(base64_encode(json_encode([
                'type' => 'webauthn.create',
                'challenge' => $regChallengeRes->json('data.challenge'),
                'origin' => 'http://localhost',
            ])), '+/', '-_'), '='),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['device']);

        // Heartbeat with negative or out-of-range idle seconds rejected
        $this->postJson('/api/attendance/heartbeat', ['idle_seconds' => -5])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['idle_seconds']);

        // Presence check requires alphanumeric challenge_code
        $record = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => now()->toDateString(),
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => now(),
            'status' => AttendanceStatus::PRESENT,
        ]);

        $check = AttendancePresenceCheck::create([
            'attendance_record_id' => $record->id,
            'user_id' => $emp->id,
            'challenge_code' => 'AB12CD',
            'dispatched_at' => now(),
            'expires_at' => now()->addMinutes(10),
            'status' => PresenceCheckStatus::PENDING,
        ]);

        $this->postJson("/api/attendance/presence-checks/{$check->id}/respond", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['challenge_code']);
    }

    public function test_policy_and_record_resolution_cross_field_validation(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $emp = User::factory()->create(['role' => 'employee', 'work_type' => WorkType::REMOTE]);

        Sanctum::actingAs($manager);

        // Policy: both mode without IPs and without GPS rejected
        $this->putJson('/api/attendance/policy', [
            'onsite_verification_mode' => 'both',
            'allowed_office_ips' => [],
            'office_latitude' => null,
            'office_longitude' => null,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['allowed_office_ips']);

        // Policy: invalid IPv4 CIDR rejected
        $this->putJson('/api/attendance/policy', [
            'onsite_verification_mode' => 'ip_only',
            'allowed_office_ips' => ['192.168.1.1/99'],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['allowed_office_ips']);

        // Policy: remote_presence_checks_enabled=true with count=0 rejected
        $this->putJson('/api/attendance/policy', [
            'remote_presence_checks_enabled' => true,
            'remote_presence_checks_count' => 0,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['remote_presence_checks_count']);

        // Record resolution validation:
        $staleRecord = AttendanceRecord::create([
            'user_id' => $emp->id,
            'work_date' => now()->subDays(2)->toDateString(),
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => now()->subDays(2)->setTime(9, 0),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);

        // Invalid resolution_type rejected
        $this->postJson("/api/attendance/records/{$staleRecord->id}/resolve", [
            'resolution_type' => 'arbitrary_hack',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['resolution_type']);

        // manual_checkout missing check_out_at rejected
        $this->postJson("/api/attendance/records/{$staleRecord->id}/resolve", [
            'resolution_type' => 'manual_checkout',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['check_out_at']);

        // Future check_out_at rejected
        $this->postJson("/api/attendance/records/{$staleRecord->id}/resolve", [
            'resolution_type' => 'manual_checkout',
            'check_out_at' => now()->addHours(3)->toDateTimeString(),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['check_out_at']);

        // excused_half_day requires at least 5-char resolution_notes
        $this->postJson("/api/attendance/records/{$staleRecord->id}/resolve", [
            'resolution_type' => 'excused_half_day',
            'resolution_notes' => 'ok',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['resolution_notes']);
    }
}
