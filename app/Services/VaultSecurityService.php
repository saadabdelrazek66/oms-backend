<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class VaultSecurityService
{
    public const DEFAULT_MAX_ATTEMPTS = 5;
    public const DEFAULT_DECAY_SECONDS = 900; // 15 minutes

    /**
     * Unambiguous uppercase alphabet (excludes 0/O and 1/I to avoid human transcription errors).
     */
    private const CODE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    /**
     * Resolve the manager/owner record holding the active vault PIN.
     */
    public function resolvePinOwner(User $actingUser): ?User
    {
        if (!is_null($actingUser->vault_pin)) {
            return $actingUser;
        }

        return User::where('role', Role::MANAGER)
            ->whereNotNull('vault_pin')
            ->first();
    }

    /**
     * Generate cryptographically random single-use recovery codes,
     * store only bcrypt hashes on the owner record, and return plaintext codes once.
     *
     * @return array<int, string>
     */
    public function generateRecoveryCodes(User $owner, int $count = 6): array
    {
        $plainCodes = [];
        $hashedCodes = [];

        for ($i = 0; $i < $count; $i++) {
            $code = $this->createFormattedCode();
            $plainCodes[] = $code;
            $hashedCodes[] = Hash::make($this->normalizeCode($code));
        }

        $owner->vault_recovery_codes = $hashedCodes;
        $owner->vault_recovery_codes_generated_at = now();
        $owner->save();

        return $plainCodes;
    }

    /**
     * Verify a recovery code against stored hashes and burn it immediately upon match.
     */
    public function consumeRecoveryCode(User $owner, string $rawCode): bool
    {
        $normalized = $this->normalizeCode($rawCode);
        if ($normalized === '') {
            return false;
        }

        $storedHashes = is_array($owner->vault_recovery_codes) ? $owner->vault_recovery_codes : [];
        if (empty($storedHashes)) {
            return false;
        }

        foreach ($storedHashes as $index => $hash) {
            if (!is_string($hash) || $hash === '') {
                continue;
            }
            if (Hash::check($normalized, $hash)) {
                unset($storedHashes[$index]);
                $owner->vault_recovery_codes = array_values($storedHashes);
                $owner->save();
                return true;
            }
        }

        return false;
    }

    public function remainingRecoveryCodesCount(?User $owner): int
    {
        if (!$owner || !is_array($owner->vault_recovery_codes)) {
            return 0;
        }

        return count($owner->vault_recovery_codes);
    }

    public function normalizeCode(string $rawCode): string
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($rawCode)) ?? '');
        if ($clean === '') {
            return '';
        }

        if (str_starts_with($clean, 'OCTO') && strlen($clean) === 12) {
            return substr($clean, 0, 4) . '-' . substr($clean, 4, 4) . '-' . substr($clean, 8, 4);
        }

        return $clean;
    }

    public function ensureNotRateLimited(
        string $bucket,
        Request $request,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS
    ): void {
        $key = $this->throttleKey($bucket, $request);

        if (!RateLimiter::tooManyAttempts($key, $maxAttempts)) {
            return;
        }

        $seconds = max(1, RateLimiter::availableIn($key));
        $minutes = (int) ceil($seconds / 60);

        throw new HttpResponseException(response()->json([
            'message' => "تم تجاوز الحد المسموح من المحاولات الفاشلة. يرجى المحاولة مجدداً بعد {$minutes} دقيقة.",
            'retry_after' => $seconds,
        ], 429));
    }

    public function recordFailedAttempt(
        string $bucket,
        Request $request,
        int $decaySeconds = self::DEFAULT_DECAY_SECONDS
    ): void {
        RateLimiter::hit($this->throttleKey($bucket, $request), $decaySeconds);
    }

    public function clearFailedAttempts(string $bucket, Request $request): void
    {
        RateLimiter::clear($this->throttleKey($bucket, $request));
    }

    protected function throttleKey(string $bucket, Request $request): string
    {
        $userId = $request->user()?->id ?? 'guest';
        return "vault:{$bucket}:u{$userId}:{$request->ip()}";
    }

    private function createFormattedCode(): string
    {
        $alphabetLen = strlen(self::CODE_ALPHABET);
        $chunk1 = '';
        $chunk2 = '';

        for ($i = 0; $i < 4; $i++) {
            $chunk1 .= self::CODE_ALPHABET[random_int(0, $alphabetLen - 1)];
            $chunk2 .= self::CODE_ALPHABET[random_int(0, $alphabetLen - 1)];
        }

        return "OCTO-{$chunk1}-{$chunk2}";
    }
}
