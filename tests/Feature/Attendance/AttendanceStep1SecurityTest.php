<?php

namespace Tests\Feature\Attendance;

use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Models\AttendanceDevice;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\WebAuthnVerificationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep1SecurityTest extends TestCase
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

    private function generateEcKeyPair(): array
    {
        $cnf = getenv('OPENSSL_CONF') ?: 'C:/xampp/php/extras/ssl/openssl.cnf';
        $config = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        if (file_exists($cnf)) {
            $config['config'] = $cnf;
        }
        $key = openssl_pkey_new($config);
        $pem = openssl_pkey_get_details($key)['key'];
        $b64Clean = preg_replace('/-----.*?-----|\s+/', '', $pem);
        $spkiBase64Url = WebAuthnVerificationService::base64UrlEncode(base64_decode($b64Clean, true));

        return [
            'key' => $key,
            'pem' => $pem,
            'spki_b64u' => $spkiBase64Url,
        ];
    }

    private function buildAssertion(string $challengeId, string $challenge, string $credId, mixed $privateKey, int $signCount): array
    {
        $clientDataRaw = json_encode([
            'type' => 'webauthn.get',
            'challenge' => $challenge,
            'origin' => 'http://localhost',
        ]);
        $authDataRaw = hash('sha256', 'localhost', true) . "\x01" . pack('N', $signCount);
        $signedBytes = $authDataRaw . hash('sha256', $clientDataRaw, true);
        openssl_sign($signedBytes, $signatureRaw, $privateKey, OPENSSL_ALGO_SHA256);

        return [
            'webauthn_verified' => true,
            'webauthn_challenge_id' => $challengeId,
            'webauthn_credential_id' => $credId,
            'webauthn_client_data_json' => WebAuthnVerificationService::base64UrlEncode($clientDataRaw),
            'webauthn_authenticator_data' => WebAuthnVerificationService::base64UrlEncode($authDataRaw),
            'webauthn_signature' => WebAuthnVerificationService::base64UrlEncode($signatureRaw),
        ];
    }

    public function test_webauthn_cryptographic_registration_verification_anti_replay_and_sign_count_rollback(): void
    {
        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'require_device_binding' => true,
            'require_webauthn_for_remote' => true,
        ])->save();

        $remoteEmp = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
        ]);
        $this->grantPermissions($remoteEmp, ['attendance.clock', 'attendance.view_own']);

        $device = AttendanceDevice::create([
            'user_id' => $remoteEmp->id,
            'device_fingerprint' => 'sec-fp-device-001',
            'device_label' => 'Chrome MacBook',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);

        Sanctum::actingAs($remoteEmp);

        // 1. Register public key via server challenge
        $regChallenge = $this->postJson('/api/attendance/webauthn/challenge', [
            'purpose' => 'register',
            'device_fingerprint' => 'sec-fp-device-001',
        ])->assertOk()->json('data');

        $ec = $this->generateEcKeyPair();
        $bindRes = $this->postJson("/api/attendance/my-devices/{$device->id}/webauthn", [
            'challenge_id' => $regChallenge['challenge_id'],
            'webauthn_credential_id' => 'cred-crypto-001',
            'webauthn_public_key' => $ec['spki_b64u'],
            'webauthn_public_key_alg' => -7,
            'client_data_json' => WebAuthnVerificationService::base64UrlEncode(json_encode([
                'type' => 'webauthn.create',
                'challenge' => $regChallenge['challenge'],
                'origin' => 'http://localhost',
            ])),
        ])->assertOk();

        $bindRes->assertJsonPath('data.device.has_webauthn_public_key', true);
        $this->assertArrayNotHasKey('webauthn_public_key', $bindRes->json('data.device'));

        // Replaying the same registration challenge must fail
        $this->postJson("/api/attendance/my-devices/{$device->id}/webauthn", [
            'challenge_id' => $regChallenge['challenge_id'],
            'webauthn_credential_id' => 'cred-crypto-002',
            'webauthn_public_key' => $ec['spki_b64u'],
            'client_data_json' => WebAuthnVerificationService::base64UrlEncode(json_encode([
                'type' => 'webauthn.create',
                'challenge' => $regChallenge['challenge'],
                'origin' => 'http://localhost',
            ])),
        ])->assertStatus(422)->assertJsonValidationErrors(['webauthn_verified']);

        // 2. Spoofed boolean without assertion fails
        $this->postJson('/api/attendance/check-in', [
            'device_fingerprint' => 'sec-fp-device-001',
            'webauthn_verified' => true,
        ])->assertStatus(422)->assertJsonValidationErrors(['webauthn_signature', 'webauthn_challenge_id']);

        // 3. Tampered signature fails
        $assertCh1 = $this->postJson('/api/attendance/webauthn/challenge', [
            'purpose' => 'assertion',
            'device_fingerprint' => 'sec-fp-device-001',
        ])->assertOk()->json('data');

        $tampered = $this->buildAssertion($assertCh1['challenge_id'], $assertCh1['challenge'], 'cred-crypto-001', $ec['key'], 5);
        $tampered['webauthn_signature'] = WebAuthnVerificationService::base64UrlEncode(random_bytes(64));

        $this->postJson('/api/attendance/check-in', array_merge([
            'device_fingerprint' => 'sec-fp-device-001',
        ], $tampered))->assertStatus(422)->assertJsonValidationErrors(['webauthn_verified']);

        // 4. Valid signature with signCount=5 succeeds and updates sign count
        $assertCh2 = $this->postJson('/api/attendance/webauthn/challenge', [
            'purpose' => 'assertion',
            'device_fingerprint' => 'sec-fp-device-001',
        ])->assertOk()->json('data');

        $validAssertion = $this->buildAssertion($assertCh2['challenge_id'], $assertCh2['challenge'], 'cred-crypto-001', $ec['key'], 5);
        $this->postJson('/api/attendance/check-in', array_merge([
            'device_fingerprint' => 'sec-fp-device-001',
        ], $validAssertion))->assertStatus(201)->assertJsonPath('data.record.webauthn_verified', true);

        $this->assertSame(5, (int) $device->fresh()->webauthn_sign_count);

        // 5. Replaying exact assertion fails (even with no attendance record for today)
        AttendanceRecord::where('user_id', $remoteEmp->id)->delete();
        $this->postJson('/api/attendance/check-in', array_merge([
            'device_fingerprint' => 'sec-fp-device-001',
        ], $validAssertion))->assertStatus(422)->assertJsonValidationErrors(['webauthn_verified']);

        // 6. Cloned authenticator / signCount rollback (signCount=4 <= 5) fails
        $assertCh3 = $this->postJson('/api/attendance/webauthn/challenge', [
            'purpose' => 'assertion',
            'device_fingerprint' => 'sec-fp-device-001',
        ])->assertOk()->json('data');

        $rollbackAssertion = $this->buildAssertion($assertCh3['challenge_id'], $assertCh3['challenge'], 'cred-crypto-001', $ec['key'], 4);
        $this->postJson('/api/attendance/check-in', array_merge([
            'device_fingerprint' => 'sec-fp-device-001',
        ], $rollbackAssertion))->assertStatus(422)->assertJsonValidationErrors(['webauthn_verified']);
    }

    public function test_continuous_device_verification_blocks_unapproved_switches_and_flags_approved_switches(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-17 09:00:00'));

        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'require_device_binding' => true,
            'require_webauthn_for_remote' => false,
            'auto_approve_first_device' => true,
        ])->save();

        $emp = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
        ]);
        $this->grantPermissions($emp, ['attendance.clock', 'attendance.view_own']);

        Sanctum::actingAs($emp);

        // Check in on Device A
        $inRes = $this->postJson('/api/attendance/check-in', [
            'device_fingerprint' => 'dev-a-fp-001',
            'device_label' => 'Office Laptop',
        ])->assertStatus(201);
        $deviceAId = (int) $inRes->json('data.device.id');
        $recordId = (int) $inRes->json('data.record.id');

        // Break start without device fingerprint rejected
        $this->postJson('/api/attendance/breaks/start')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['device_fingerprint']);

        // Break start with unknown device fingerprint blocked and flags switch
        $this->withHeader('X-Device-Fingerprint', 'unknown-hacker-fp-999')
            ->postJson('/api/attendance/breaks/start')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['device_fingerprint']);

        $record = AttendanceRecord::with('fraudFlags')->findOrFail($recordId);
        $this->assertTrue($record->fraudFlags->contains('flag_type', FraudFlagType::DEVICE_SWITCH_MID_SHIFT));

        // Revoked device is blocked at check-out
        $revokedDevice = AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'dev-revoked-fp-777',
            'status' => DeviceStatus::REVOKED,
        ]);
        $this->withHeader('X-Device-Fingerprint', $revokedDevice->device_fingerprint)
            ->postJson('/api/attendance/check-out')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['device_fingerprint']);

        // Approved Device B can check out cleanly, persists check_out_device_id, and flags DEVICE_SWITCH_MID_SHIFT (-35)
        $deviceB = AttendanceDevice::create([
            'user_id' => $emp->id,
            'device_fingerprint' => 'dev-b-fp-002',
            'device_label' => 'Home Desktop',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-17 17:00:00'));
        $outRes = $this->withHeader('X-Device-Fingerprint', 'dev-b-fp-002')
            ->postJson('/api/attendance/check-out')
            ->assertOk();

        $outRes->assertJsonPath('data.record.device_id', $deviceAId)
            ->assertJsonPath('data.record.check_out_device_id', $deviceB->id)
            ->assertJsonPath('data.record.verification_score', 65);
    }
}
