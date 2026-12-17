<?php

namespace Tests\Feature\Attendance;

use App\Enums\WorkType;
use App\Models\Permission;
use App\Models\User;
use App\Modules\Attendance\Database\Seeders\AttendancePermissionSeeder;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\WebAuthnVerificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceStep4ApiTest extends TestCase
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

    public function test_employee_full_api_flow_check_in_breaks_heartbeat_presence_and_checkout(): void
    {
        $policy = AttendancePolicy::current();
        $policy->forceFill([
            'require_device_binding' => true,
            'auto_approve_first_device' => true,
            'require_webauthn_for_remote' => false,
            'allowed_office_ips' => ['10.50.0.1'],
            'onsite_verification_mode' => OnsiteVerificationMode::IP_ONLY,
        ])->save();

        $remoteEmp = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
        ]);
        $this->grantPermissions($remoteEmp, ['attendance.clock', 'attendance.view_own']);

        $manager = User::factory()->create(['role' => 'manager']);

        // 1. Check status before check-in
        Sanctum::actingAs($remoteEmp);
        $this->getJson('/api/attendance/my-status')
            ->assertOk()
            ->assertJsonPath('data.can_check_in', true);

        // 2. Check in from first device (auto-approved)
        $checkInRes = $this->withServerVariables(['REMOTE_ADDR' => '196.219.10.2'])
            ->postJson('/api/attendance/check-in', [
                'device_fingerprint' => 'api-fp-emp-1',
                'device_label' => 'Chrome Win11',
                'platform' => 'Windows',
            ]);
        $checkInRes->assertStatus(201)
            ->assertJsonPath('status', true)
            ->assertJsonPath('data.record.verification_score', 100);

        $recordId = (int) $checkInRes->json('data.record.id');
        $deviceId = (int) $checkInRes->json('data.device.id');

        // 3. Bind WebAuthn via server-issued challenge & list devices
        $regChallengeRes = $this->postJson('/api/attendance/webauthn/challenge', [
            'purpose' => 'register',
            'device_fingerprint' => 'api-fp-emp-1',
        ])->assertOk();

        $cnf = getenv('OPENSSL_CONF') ?: 'C:/xampp/php/extras/ssl/openssl.cnf';
        $ecConfig = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        if (file_exists($cnf)) {
            $ecConfig['config'] = $cnf;
        }
        $keyPair = openssl_pkey_new($ecConfig);
        $pem = openssl_pkey_get_details($keyPair)['key'];
        $b64Clean = preg_replace('/-----.*?-----|\\s+/', '', $pem);
        $spkiBase64Url = WebAuthnVerificationService::base64UrlEncode(base64_decode($b64Clean, true));
        $clientDataJson = WebAuthnVerificationService::base64UrlEncode(json_encode([
            'type' => 'webauthn.create',
            'challenge' => $regChallengeRes->json('data.challenge'),
            'origin' => 'http://localhost',
        ]));

        $bindRes = $this->postJson("/api/attendance/my-devices/{$deviceId}/webauthn", [
            'challenge_id' => $regChallengeRes->json('data.challenge_id'),
            'webauthn_credential_id' => 'cred-api-999',
            'webauthn_public_key' => $spkiBase64Url,
            'webauthn_public_key_alg' => -7,
            'client_data_json' => $clientDataJson,
        ])->assertOk()
            ->assertJsonPath('data.device.webauthn_credential_id', 'cred-api-999')
            ->assertJsonPath('data.device.has_webauthn_public_key', true);
        $this->assertArrayNotHasKey('webauthn_public_key', $bindRes->json('data.device'));

        $this->getJson('/api/attendance/my-devices')
            ->assertOk()
            ->assertJsonCount(1, 'data.devices');

        // 4. Break start & end (with bound device header)
        $this->withHeader('X-Device-Fingerprint', 'api-fp-emp-1')
            ->postJson('/api/attendance/breaks/start', ['notes' => 'استراحة غداء'])
            ->assertStatus(201);
        $this->withHeader('X-Device-Fingerprint', 'api-fp-emp-1')
            ->postJson('/api/attendance/breaks/end')->assertOk();

        // 5. Heartbeat
        $this->withHeader('X-Device-Fingerprint', 'api-fp-emp-1')
            ->postJson('/api/attendance/heartbeat', [
                'is_active' => true,
                'idle_seconds' => 5,
            ])->assertOk();

        // 6. Manager triggers live presence check, employee responds
        Sanctum::actingAs($manager);
        $dispatchRes = $this->postJson("/api/attendance/records/{$recordId}/dispatch-presence-check");
        $dispatchRes->assertStatus(201);
        $checkId = (int) $dispatchRes->json('data.presence_check.id');
        $challengeCode = $dispatchRes->json('data.presence_check.challenge_code');

        Sanctum::actingAs($remoteEmp);
        $this->withHeader('X-Device-Fingerprint', 'api-fp-emp-1')
            ->postJson("/api/attendance/presence-checks/{$checkId}/respond", [
                'challenge_code' => $challengeCode,
            ])->assertOk()
            ->assertJsonPath('data.presence_check.status', PresenceCheckStatus::CONFIRMED->value);

        // 7. Check-out & query my-records
        $this->withHeader('X-Device-Fingerprint', 'api-fp-emp-1')
            ->postJson('/api/attendance/check-out')->assertOk();
        $this->getJson('/api/attendance/my-records?month=' . now()->format('Y-m'))
            ->assertOk()
            ->assertJsonPath('data.summary.total_days', 1);
    }

    public function test_manager_team_live_device_approval_flags_resolution_and_policy_api(): void
    {
        $manager = User::factory()->create(['role' => 'manager']);
        $employee = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::ONSITE,
        ]);
        $this->grantPermissions($employee, ['attendance.clock', 'attendance.view_own']);

        // Regular employee cannot update policy or view team/reviews without permissions
        Sanctum::actingAs($employee);
        $this->putJson('/api/attendance/policy', ['office_radius_meters' => 250])->assertForbidden();
        $this->getJson('/api/attendance/team/live')->assertForbidden();

        // Manager configures office IP & GPS via API
        Sanctum::actingAs($manager);
        $this->getJson('/api/attendance/policy')
            ->assertOk()
            ->assertJsonStructure(['data' => ['policy', 'detected_client_ip']]);

        $this->putJson('/api/attendance/policy', [
            'office_name' => 'مقر التجمع الخامس',
            'allowed_office_ips' => ['192.168.100.0/24'],
            'onsite_verification_mode' => 'ip_only',
            'office_radius_meters' => 180,
            'require_device_binding' => true,
            'auto_approve_first_device' => true,
        ])->assertOk()
            ->assertJsonPath('data.policy.office_name', 'مقر التجمع الخامس');

        // Employee clocks in from first device, then attempts a second device -> PENDING blocked -> Manager approves
        Sanctum::actingAs($employee);
        $this->withServerVariables(['REMOTE_ADDR' => '192.168.100.25'])
            ->postJson('/api/attendance/check-in', ['device_fingerprint' => 'emp-dev-1'])
            ->assertStatus(201);

        // Create another employee with an existing first device, then attempt check-in with a new 2nd device -> 422 pending device
        $emp2 = User::factory()->create([
            'role' => 'employee',
            'work_type' => WorkType::REMOTE,
        ]);
        $this->grantPermissions($emp2, ['attendance.clock']);
        \App\Modules\Attendance\Models\AttendanceDevice::create([
            'user_id' => $emp2->id,
            'device_fingerprint' => 'emp2-dev-1',
            'status' => DeviceStatus::APPROVED,
            'approved_at' => now(),
        ]);

        Sanctum::actingAs($emp2);
        $this->postJson('/api/attendance/check-in', ['device_fingerprint' => 'emp2-dev-2'])
            ->assertStatus(422);

        // Also seed an incomplete past record for emp2 to verify resolve endpoint & reviews summary
        $pastRecord = AttendanceRecord::create([
            'user_id' => $emp2->id,
            'work_date' => now()->subDays(2)->toDateString(),
            'work_type_snapshot' => WorkType::REMOTE->value,
            'check_in_at' => now()->subDays(2)->setTime(9, 0),
            'status' => AttendanceStatus::INCOMPLETE,
        ]);

        // Manager inspects reviews/summary, approves pending device, resolves incomplete record, and inspects team/live & team/records
        Sanctum::actingAs($manager);
        $summaryRes = $this->getJson('/api/attendance/reviews/summary');
        $summaryRes->assertOk();
        $this->assertGreaterThanOrEqual(1, $summaryRes->json('data.pending_devices_count'));
        $this->assertGreaterThanOrEqual(1, $summaryRes->json('data.incomplete_records_count'));

        $pendingDevId = (int) $this->getJson('/api/attendance/devices?status=pending')
            ->assertOk()
            ->json('data.devices.0.id');

        $this->postJson("/api/attendance/devices/{$pendingDevId}/approve")
            ->assertOk()
            ->assertJsonPath('data.device.status', DeviceStatus::APPROVED->value);

        $this->postJson("/api/attendance/records/{$pastRecord->id}/resolve", [
            'check_out_at' => now()->subDays(2)->setTime(17, 0)->toDateTimeString(),
            'resolution_type' => 'manual_checkout',
            'resolution_notes' => 'نسيان تسجيل الانصراف بعد التأكد من تسليم المهام',
        ])->assertOk()
            ->assertJsonPath('data.record.worked_minutes', 480)
            ->assertJsonPath('data.record.status', AttendanceStatus::PRESENT->value);

        $this->getJson('/api/attendance/team/live')
            ->assertOk()
            ->assertJsonStructure(['data' => ['work_date', 'summary', 'roster']]);

        $this->getJson('/api/attendance/team/records?has_unresolved_flags=false')
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->getJson('/api/attendance/fraud-flags?is_resolved=false')
            ->assertOk()
            ->assertJsonPath('status', true);
    }
}
