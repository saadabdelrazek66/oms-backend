<?php

namespace App\Modules\Attendance\Services;

use App\Models\User;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Models\AttendanceDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WebAuthnVerificationService
{
    public const CHALLENGE_TTL_SECONDS = 120;

    /**
     * Issue a single-use cryptographic challenge for WebAuthn registration or assertion.
     *
     * @return array<string, mixed>
     */
    public function issueChallenge(
        User $user,
        string $purpose,
        string $rpId,
        ?string $deviceFingerprint = null
    ): array {
        $purpose = strtolower(trim($purpose));
        if (!in_array($purpose, ['register', 'assertion'], true)) {
            throw ValidationException::withMessages([
                'purpose' => ['غرض تحدي WebAuthn غير صالح.'],
            ]);
        }

        $cleanRpId = strtolower(trim($rpId));
        if ($cleanRpId === '') {
            throw ValidationException::withMessages([
                'rp_id' => ['تعذر تحديد نطاق التحقق (RP ID).'],
            ]);
        }

        $challengeRaw = random_bytes(32);
        $challenge = $this->base64UrlEncode($challengeRaw);
        $challengeId = Str::uuid()->toString();

        Cache::put($this->cacheKey($challengeId), [
            'user_id' => (int) $user->id,
            'purpose' => $purpose,
            'challenge' => $challenge,
            'rp_id' => $cleanRpId,
        ], now()->addSeconds(self::CHALLENGE_TTL_SECONDS));

        $allowCredentials = [];
        if ($purpose === 'assertion') {
            $deviceQuery = AttendanceDevice::query()
                ->where('user_id', $user->id)
                ->where('status', '!=', DeviceStatus::REVOKED->value)
                ->whereNotNull('webauthn_credential_id')
                ->whereNotNull('webauthn_public_key');

            if ($deviceFingerprint !== null && trim($deviceFingerprint) !== '') {
                $deviceQuery->where('device_fingerprint', trim($deviceFingerprint));
            }

            $allowCredentials = $deviceQuery->get(['webauthn_credential_id'])
                ->map(fn (AttendanceDevice $d) => [
                    'type' => 'public-key',
                    'id' => (string) $d->webauthn_credential_id,
                ])
                ->values()
                ->all();
        }

        return [
            'challenge_id' => $challengeId,
            'challenge' => $challenge,
            'rp_id' => $cleanRpId,
            'rp_name' => 'OMS Attendance',
            'timeout' => 60000,
            'user' => [
                'id' => $this->base64UrlEncode('oms-user-' . $user->id),
                'name' => (string) ($user->email ?: "user-{$user->id}@oms.local"),
                'displayName' => (string) $user->name,
            ],
            'allow_credentials' => $allowCredentials,
        ];
    }

    /**
     * Validate a WebAuthn registration ceremony payload and return normalized PEM public key.
     *
     * @param  array{
     *   challenge_id: string,
     *   webauthn_credential_id: string,
     *   webauthn_public_key: string,
     *   webauthn_public_key_alg?: ?int,
     *   client_data_json: string
     * }  $payload
     * @return array{credential_id: string, public_key_pem: string, alg: int}
     */
    public function verifyRegistration(User $user, array $payload): array
    {
        $this->consumeAndVerifyClientData(
            (string) ($payload['challenge_id'] ?? ''),
            (string) ($payload['client_data_json'] ?? ''),
            $user,
            'register'
        );

        $publicKeyPem = $this->parseAndValidateSpkiPublicKey((string) ($payload['webauthn_public_key'] ?? ''));
        $alg = (int) ($payload['webauthn_public_key_alg'] ?? -7);
        if (!in_array($alg, [-7, -257], true)) {
            throw ValidationException::withMessages([
                'webauthn_public_key_alg' => ['خوارزمية التوقيع البيومتري غير مدعومة (المتاح: ES256 أو RS256).'],
            ]);
        }

        return [
            'credential_id' => trim((string) $payload['webauthn_credential_id']),
            'public_key_pem' => $publicKeyPem,
            'alg' => $alg,
        ];
    }

    /**
     * Cryptographically verify a WebAuthn authentication assertion against the bound device public key.
     *
     * @param  array{
     *   challenge_id?: ?string,
     *   credential_id?: ?string,
     *   client_data_json?: ?string,
     *   authenticator_data?: ?string,
     *   signature?: ?string
     * }  $assertion
     */
    public function verifyAssertion(AttendanceDevice $device, User $user, array $assertion): int
    {
        if (empty($device->webauthn_credential_id) || empty($device->webauthn_public_key)) {
            throw ValidationException::withMessages([
                'webauthn_credential_id' => ['هذا الجهاز لا يملك مفتاح أمان تشفيري مُسجلاً. يرجى ربط البصمة من قسم أجهزتي المعتمدة أولاً.'],
            ]);
        }

        $submittedCredId = trim((string) ($assertion['credential_id'] ?? ''));
        if ($submittedCredId === '' || !hash_equals((string) $device->webauthn_credential_id, $submittedCredId)) {
            throw ValidationException::withMessages([
                'webauthn_credential_id' => ['مفتاح الأمان المستخدم لا يطابق المفتاح المربوط بهذا الجهاز.'],
            ]);
        }

        $challengeMeta = $this->consumeAndVerifyClientData(
            (string) ($assertion['challenge_id'] ?? ''),
            (string) ($assertion['client_data_json'] ?? ''),
            $user,
            'assertion'
        );

        $clientDataRaw = $this->base64UrlDecode((string) $assertion['client_data_json']);
        $authDataRaw = $this->base64UrlDecode((string) ($assertion['authenticator_data'] ?? ''));
        $signatureRaw = $this->base64UrlDecode((string) ($assertion['signature'] ?? ''));

        if ($clientDataRaw === false || $authDataRaw === false || $signatureRaw === false || strlen($authDataRaw) < 37) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['حزمة التحقق البيومتري (Authenticator Data) غير صالحة أو ناقصة.'],
            ]);
        }

        // Bytes 0..31: SHA-256(rpId)
        $rpIdHash = substr($authDataRaw, 0, 32);
        $expectedRpHash = hash('sha256', (string) $challengeMeta['rp_id'], true);
        if (!hash_equals($expectedRpHash, $rpIdHash)) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['نطاق التحقق البيومتري (RP ID Hash) غير متطابق مع هذا الموقع.'],
            ]);
        }

        // Byte 32: Flags -> bit 0 (UP = User Present) must be set
        $flags = ord($authDataRaw[32]);
        if (($flags & 0x01) !== 0x01) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['لم يتم تأكيد حضور المستخدم الفعلي على أداة التحقق (UP flag missing).'],
            ]);
        }

        // Bytes 33..36: Big-endian 32-bit signCount (replay / clone guard)
        $unpacked = unpack('N', substr($authDataRaw, 33, 4));
        $newSignCount = (int) ($unpacked[1] ?? 0);
        $storedSignCount = (int) ($device->webauthn_sign_count ?? 0);
        if ($storedSignCount > 0 && $newSignCount > 0 && $newSignCount <= $storedSignCount) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['تم رفض التحقق البيومتري بسبب اشتباه في تكرار أو استنساخ مفتاح الأمان.'],
            ]);
        }

        $publicKeyPem = $this->parseAndValidateSpkiPublicKey((string) $device->webauthn_public_key);
        $publicKey = openssl_pkey_get_public($publicKeyPem);
        if ($publicKey === false) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['تعذر تحميل المفتاح العام للجهاز المسجل.'],
            ]);
        }

        $signedData = $authDataRaw . hash('sha256', $clientDataRaw, true);
        $verified = openssl_verify($signedData, $signatureRaw, $publicKey, OPENSSL_ALGO_SHA256);

        if ($verified !== 1) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['فشل التحقق التشفيري من توقيع البصمة / مفتاح الأمان.'],
            ]);
        }

        if ($newSignCount > $storedSignCount) {
            $device->forceFill(['webauthn_sign_count' => $newSignCount])->save();
        }

        return $newSignCount;
    }

    /**
     * @return array<string, mixed>
     */
    protected function consumeAndVerifyClientData(
        string $challengeId,
        string $clientDataB64,
        User $user,
        string $expectedPurpose
    ): array {
        $challengeId = trim($challengeId);
        if ($challengeId === '' || trim($clientDataB64) === '') {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['بيانات تحدي البصمة (WebAuthn Challenge) مفقودة أو منتهية الصلاحية.'],
            ]);
        }

        // Single-use atomic pull prevents replay attacks
        $cached = Cache::pull($this->cacheKey($challengeId));
        if (!is_array($cached) || (int) ($cached['user_id'] ?? 0) !== (int) $user->id || ($cached['purpose'] ?? '') !== $expectedPurpose) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['انتهت صلاحية تحدي البصمة أو تم استخدامه مسبقاً، يرجى المحاولة مرة أخرى.'],
            ]);
        }

        $clientDataRaw = $this->base64UrlDecode($clientDataB64);
        $clientData = is_string($clientDataRaw) ? json_decode($clientDataRaw, true) : null;
        if (!is_array($clientData)) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['صيغة بيانات التحقق (clientDataJSON) غير صالحة.'],
            ]);
        }

        $expectedType = $expectedPurpose === 'register' ? 'webauthn.create' : 'webauthn.get';
        if (($clientData['type'] ?? '') !== $expectedType) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['نوع عملية التحقق البيومتري غير مطابق.'],
            ]);
        }

        if (!hash_equals((string) $cached['challenge'], (string) ($clientData['challenge'] ?? ''))) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['رمز التحدي العشوائي في استجابة البصمة غير متطابق.'],
            ]);
        }

        $origin = (string) ($clientData['origin'] ?? '');
        $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $rpId = strtolower((string) ($cached['rp_id'] ?? ''));

        $originMatches = $originHost !== '' && (
            $originHost === $rpId
            || str_ends_with($originHost, '.' . $rpId)
            || ($rpId === '127.0.0.1' && $originHost === 'localhost')
            || ($rpId === 'localhost' && $originHost === '127.0.0.1')
        );

        if (!$originMatches) {
            throw ValidationException::withMessages([
                'webauthn_verified' => ['مصدر طلب البصمة (Origin) غير مطابق لنطاق النظام.'],
            ]);
        }

        return $cached;
    }

    public function parseAndValidateSpkiPublicKey(string $rawKey): string
    {
        $trimmed = trim($rawKey);
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                'webauthn_public_key' => ['المفتاح العام (Public Key) للتحقق البيومتري مطلوب.'],
            ]);
        }

        if (str_contains($trimmed, '-----BEGIN PUBLIC KEY-----')) {
            $pem = $trimmed;
        } else {
            $der = $this->base64UrlDecode($trimmed);
            if ($der === false || strlen($der) < 32) {
                throw ValidationException::withMessages([
                    'webauthn_public_key' => ['صيغة المفتاح العام للتحقق البيومتري غير صالحة.'],
                ]);
            }
            $pem = "-----BEGIN PUBLIC KEY-----\n"
                . chunk_split(base64_encode($der), 64, "\n")
                . "-----END PUBLIC KEY-----\n";
        }

        if (openssl_pkey_get_public($pem) === false) {
            throw ValidationException::withMessages([
                'webauthn_public_key' => ['تعذر التحقق من صلاحية المفتاح العام المسجل.'],
            ]);
        }

        return $pem;
    }

    public static function base64UrlEncode(string $binary): string
    {
        return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): string|false
    {
        $clean = trim($encoded);
        if ($clean === '') {
            return false;
        }
        $padded = strtr($clean, '-_', '+/');
        $mod = strlen($padded) % 4;
        if ($mod > 0) {
            $padded .= str_repeat('=', 4 - $mod);
        }

        return base64_decode($padded, true);
    }

    private function cacheKey(string $challengeId): string
    {
        return "att_webauthn_ch:{$challengeId}";
    }
}
