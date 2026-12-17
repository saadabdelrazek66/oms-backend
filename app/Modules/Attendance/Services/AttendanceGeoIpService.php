<?php

namespace App\Modules\Attendance\Services;

use App\Enums\WorkType;
use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Modules\Attendance\Models\AttendanceLocation;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class AttendanceGeoIpService
{
    private const EARTH_RADIUS_METERS = 6371000.0;
    private const MAX_REALISTIC_SPEED_KMH = 250.0;
    private const MIN_JUMP_DISTANCE_METERS = 5000;

    /**
     * Check whether a client IP address matches any configured IP, CIDR, or wildcard entry.
     */
    public function ipMatchesList(?string $clientIp, array $allowedIps): bool
    {
        if (!$clientIp || empty($allowedIps)) {
            return false;
        }

        $clientIp = trim($clientIp);
        $clientBin = @inet_pton($clientIp);

        foreach ($allowedIps as $entry) {
            $pattern = trim((string) $entry);
            if ($pattern === '') {
                continue;
            }

            if ($pattern === '*') {
                return true;
            }

            if (str_contains($pattern, '/')) {
                if ($this->ipInCidr($clientIp, $pattern)) {
                    return true;
                }
                continue;
            }

            if (str_contains($pattern, '*')) {
                $regex = '/^' . str_replace('\*', '.*', preg_quote($pattern, '/')) . '$/';
                if (preg_match($regex, $clientIp) === 1) {
                    return true;
                }
                continue;
            }

            $patternBin = @inet_pton($pattern);
            if ($clientBin !== false && $patternBin !== false && $clientBin === $patternBin) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate that a single IP, CIDR, or simple wildcard rule is syntactically valid.
     */
    public function isValidIpRule(string $rule): bool
    {
        $rule = trim($rule);
        if ($rule === '') {
            return false;
        }

        if (str_contains($rule, '/')) {
            [$subnet, $bits] = array_pad(explode('/', $rule, 2), 2, null);
            $bin = @inet_pton((string) $subnet);
            if ($bin === false || $bits === null || !ctype_digit($bits)) {
                return false;
            }
            $maxBits = strlen($bin) * 8;
            $mask = (int) $bits;

            return $mask >= 0 && $mask <= $maxBits;
        }

        if (str_contains($rule, '*')) {
            return preg_match('/^[0-9a-fA-F.:*]+$/', $rule) === 1;
        }

        return @inet_pton($rule) !== false;
    }

    /**
     * Calculate geodesic distance in whole meters using the Haversine formula.
     */
    public function calculateDistanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $lat1Rad = deg2rad($lat1);
        $lat2Rad = deg2rad($lat2);
        $deltaLat = deg2rad($lat2 - $lat1);
        $deltaLng = deg2rad($lng2 - $lng1);

        $a = sin($deltaLat / 2) ** 2
            + cos($lat1Rad) * cos($lat2Rad) * sin($deltaLng / 2) ** 2;

        $c = 2 * atan2(sqrt($a), sqrt(max(0.0, 1.0 - $a)));

        return (int) round(self::EARTH_RADIUS_METERS * $c);
    }

    /**
     * Evaluate whether an onsite check-in/mid-shift action satisfies the primary office
     * or any active geofenced branch location.
     *
     * @return array{
     *   passed: bool,
     *   mode: string,
     *   ip_matched: bool,
     *   gps_matched: bool,
     *   gps_configured: bool,
     *   ip_configured: bool,
     *   distance_meters: ?int,
     *   gps_accuracy_suspicious: bool,
     *   verification_method: string,
     *   failure_reason: ?string,
     *   location_id: ?int,
     *   location_name: ?string
     * }
     */
    public function verifyOnsite(
        AttendancePolicy $policy,
        ?string $clientIp,
        ?float $lat = null,
        ?float $lng = null,
        ?int $accuracyMeters = null,
        ?Collection $branches = null
    ): array {
        $mode = $policy->onsite_verification_mode instanceof OnsiteVerificationMode
            ? $policy->onsite_verification_mode
            : OnsiteVerificationMode::from((string) $policy->onsite_verification_mode);

        $candidates = $this->buildCandidateLocations($policy, $branches);
        $evaluations = array_map(
            fn (array $candidate) => $this->evaluateCandidateLocation(
                $mode,
                $clientIp,
                $lat,
                $lng,
                $accuracyMeters,
                (int) $policy->max_gps_accuracy_meters,
                $candidate
            ),
            $candidates
        );

        $anyIpConfigured = collect($evaluations)->contains(fn ($e) => $e['ip_configured']);
        $anyGpsConfigured = collect($evaluations)->contains(fn ($e) => $e['gps_configured']);

        $passing = collect($evaluations)
            ->filter(fn ($e) => $e['passed'])
            ->sortBy(fn ($e) => [
                $e['verification_method'] === 'office_ip+gps' ? 0 : 1,
                $e['distance_meters'] ?? PHP_INT_MAX,
            ])
            ->first();

        if ($passing) {
            return [
                'passed' => true,
                'mode' => $mode->value,
                'ip_matched' => $passing['ip_matched'],
                'gps_matched' => $passing['gps_matched'],
                'gps_configured' => $anyGpsConfigured,
                'ip_configured' => $anyIpConfigured,
                'distance_meters' => $passing['distance_meters'],
                'gps_accuracy_suspicious' => $passing['gps_accuracy_suspicious'],
                'verification_method' => $passing['verification_method'],
                'failure_reason' => null,
                'location_id' => $passing['location_id'],
                'location_name' => $passing['location_name'],
            ];
        }

        $closest = collect($evaluations)
            ->sortBy(fn ($e) => $e['distance_meters'] ?? PHP_INT_MAX)
            ->first();

        $failureReason = $this->buildOnsiteFailureReason(
            $mode,
            $anyIpConfigured,
            $closest['ip_matched'] ?? false,
            $anyGpsConfigured,
            $closest['gps_matched'] ?? false,
            $lat !== null && $lng !== null,
            $closest['gps_accuracy_suspicious'] ?? false,
            $closest['distance_meters'] ?? null,
            (int) ($closest['radius_meters'] ?? $policy->office_radius_meters)
        );

        return [
            'passed' => false,
            'mode' => $mode->value,
            'ip_matched' => $closest['ip_matched'] ?? false,
            'gps_matched' => $closest['gps_matched'] ?? false,
            'gps_configured' => $anyGpsConfigured,
            'ip_configured' => $anyIpConfigured,
            'distance_meters' => $closest['distance_meters'] ?? null,
            'gps_accuracy_suspicious' => $closest['gps_accuracy_suspicious'] ?? false,
            'verification_method' => 'failed',
            'failure_reason' => $failureReason,
            'location_id' => null,
            'location_name' => null,
        ];
    }

    /**
     * Detect impossible physical displacement between a recent coordinate (check-out preferred over check-in)
     * and the current coordinate.
     *
     * @return ?array{distance_meters: int, elapsed_minutes: float, implied_speed_kmh: float}
     */
    public function detectImpossibleGpsJump(
        ?AttendanceRecord $previousRecord,
        ?float $lat,
        ?float $lng,
        CarbonInterface $now
    ): ?array {
        if (!$previousRecord || $lat === null || $lng === null) {
            return null;
        }

        $hasCheckoutCoords = $previousRecord->check_out_lat !== null
            && $previousRecord->check_out_lng !== null
            && $previousRecord->check_out_at;

        $prevLat = $hasCheckoutCoords ? (float) $previousRecord->check_out_lat : $previousRecord->check_in_lat;
        $prevLng = $hasCheckoutCoords ? (float) $previousRecord->check_out_lng : $previousRecord->check_in_lng;
        $prevAt = $hasCheckoutCoords ? $previousRecord->check_out_at : $previousRecord->check_in_at;

        if ($prevLat === null || $prevLng === null || !$prevAt) {
            return null;
        }

        return $this->detectImpossibleGpsJumpFromPoint(
            (float) $prevLat,
            (float) $prevLng,
            $prevAt,
            $lat,
            $lng,
            $now
        );
    }

    /**
     * @return ?array{distance_meters: int, elapsed_minutes: float, implied_speed_kmh: float}
     */
    public function detectImpossibleGpsJumpFromPoint(
        ?float $prevLat,
        ?float $prevLng,
        ?CarbonInterface $prevAt,
        ?float $lat,
        ?float $lng,
        CarbonInterface $now
    ): ?array {
        if ($prevLat === null || $prevLng === null || !$prevAt || $lat === null || $lng === null) {
            return null;
        }

        $distanceMeters = $this->calculateDistanceMeters($prevLat, $prevLng, $lat, $lng);
        if ($distanceMeters < self::MIN_JUMP_DISTANCE_METERS) {
            return null;
        }

        $elapsedSeconds = abs($now->diffInSeconds($prevAt, false));
        $elapsedHours = max($elapsedSeconds / 3600.0, 1 / 60.0);
        $impliedSpeedKmh = ($distanceMeters / 1000.0) / $elapsedHours;

        if ($impliedSpeedKmh <= self::MAX_REALISTIC_SPEED_KMH) {
            return null;
        }

        return [
            'distance_meters' => $distanceMeters,
            'elapsed_minutes' => round($elapsedSeconds / 60.0, 2),
            'implied_speed_kmh' => round($impliedSpeedKmh, 1),
        ];
    }

    /**
     * Find other remote employees who clocked in on the same date from the same external IP.
     */
    public function findSharedIpRemoteUsers(
        int $userId,
        string $workDate,
        ?string $clientIp,
        AttendancePolicy $policy
    ): Collection {
        if (!$clientIp || in_array($clientIp, ['127.0.0.1', '::1'], true)) {
            return collect();
        }

        // Do not treat an authorized primary or branch IP as suspicious coworker collusion
        if ($this->ipMatchesList($clientIp, (array) ($policy->allowed_office_ips ?? []))) {
            return collect();
        }

        foreach (AttendanceLocation::activeList() as $branch) {
            if ($this->ipMatchesList($clientIp, (array) ($branch->allowed_ips ?? []))) {
                return collect();
            }
        }

        return AttendanceRecord::query()
            ->whereDate('work_date', $workDate)
            ->where('user_id', '!=', $userId)
            ->where('work_type_snapshot', WorkType::REMOTE->value)
            ->where('check_in_ip', $clientIp)
            ->with('user:id,name')
            ->get();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildCandidateLocations(AttendancePolicy $policy, ?Collection $branches = null): array
    {
        $candidates = [];

        $primaryIps = (array) ($policy->allowed_office_ips ?? []);
        $primaryHasGeo = $policy->office_latitude !== null && $policy->office_longitude !== null;
        $branchRows = $branches ?? AttendanceLocation::activeList();

        if (!empty($primaryIps) || $primaryHasGeo || $branchRows->isEmpty()) {
            $candidates[] = [
                'location_id' => null,
                'location_name' => $policy->office_name ?: 'المقر الرئيسي',
                'allowed_ips' => $primaryIps,
                'lat' => $policy->office_latitude,
                'lng' => $policy->office_longitude,
                'radius_meters' => (int) $policy->office_radius_meters,
            ];
        }

        foreach ($branchRows as $branch) {
            $candidates[] = [
                'location_id' => (int) $branch->id,
                'location_name' => (string) $branch->name,
                'allowed_ips' => (array) ($branch->allowed_ips ?? []),
                'lat' => $branch->latitude,
                'lng' => $branch->longitude,
                'radius_meters' => (int) ($branch->radius_meters ?: $policy->office_radius_meters),
            ];
        }

        return $candidates;
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluateCandidateLocation(
        OnsiteVerificationMode $mode,
        ?string $clientIp,
        ?float $lat,
        ?float $lng,
        ?int $accuracyMeters,
        int $maxAccuracyMeters,
        array $candidate
    ): array {
        $allowedIps = (array) ($candidate['allowed_ips'] ?? []);
        $ipConfigured = !empty($allowedIps);
        $ipMatched = $ipConfigured && $this->ipMatchesList($clientIp, $allowedIps);

        $gpsConfigured = $candidate['lat'] !== null && $candidate['lng'] !== null;
        $hasClientCoords = $lat !== null && $lng !== null;
        $radiusMeters = (int) ($candidate['radius_meters'] ?? 150);

        $distanceMeters = ($gpsConfigured && $hasClientCoords)
            ? $this->calculateDistanceMeters(
                (float) $candidate['lat'],
                (float) $candidate['lng'],
                $lat,
                $lng
            )
            : null;

        $gpsAccuracySuspicious = $hasClientCoords
            && $accuracyMeters !== null
            && $accuracyMeters > $maxAccuracyMeters;

        $gpsMatched = $gpsConfigured
            && $hasClientCoords
            && !$gpsAccuracySuspicious
            && $distanceMeters !== null
            && $distanceMeters <= $radiusMeters;

        $passed = match ($mode) {
            OnsiteVerificationMode::BOTH => $ipMatched && $gpsMatched,
            OnsiteVerificationMode::EITHER => $ipMatched || $gpsMatched,
            OnsiteVerificationMode::IP_ONLY => $ipMatched,
            OnsiteVerificationMode::GPS_ONLY => $gpsMatched,
        };

        $method = match (true) {
            $ipMatched && $gpsMatched => 'office_ip+gps',
            $ipMatched => 'office_ip',
            $gpsMatched => 'office_gps',
            default => 'failed',
        };

        return [
            'location_id' => $candidate['location_id'],
            'location_name' => $candidate['location_name'],
            'radius_meters' => $radiusMeters,
            'passed' => $passed,
            'ip_matched' => $ipMatched,
            'gps_matched' => $gpsMatched,
            'ip_configured' => $ipConfigured,
            'gps_configured' => $gpsConfigured,
            'distance_meters' => $distanceMeters,
            'gps_accuracy_suspicious' => $gpsAccuracySuspicious,
            'verification_method' => $method,
        ];
    }

    private function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $maskBits] = array_pad(explode('/', $cidr, 2), 2, null);
        if ($maskBits === null || !ctype_digit($maskBits)) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $bits = (int) $maskBits;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
    }

    private function buildOnsiteFailureReason(
        OnsiteVerificationMode $mode,
        bool $ipConfigured,
        bool $ipMatched,
        bool $gpsConfigured,
        bool $gpsMatched,
        bool $hasClientCoords,
        bool $gpsAccuracySuspicious,
        ?int $distanceMeters,
        int $radiusMeters
    ): string {
        if ($mode === OnsiteVerificationMode::IP_ONLY && !$ipConfigured) {
            return 'لم يتم ضبط عناوين IP الخاصة بشبكة الشركة في سياسة الحضور بعد.';
        }

        if ($mode === OnsiteVerificationMode::GPS_ONLY && !$gpsConfigured) {
            return 'لم يتم تحديد إحداثيات مقر الشركة في سياسة الحضور بعد.';
        }

        if ($mode === OnsiteVerificationMode::EITHER && !$ipConfigured && !$gpsConfigured) {
            return 'لم يتم ضبط شبكة الشركة أو موقع المقر في سياسة الحضور بعد.';
        }

        if ($mode === OnsiteVerificationMode::BOTH && (!$ipConfigured || !$gpsConfigured)) {
            return 'وضع التحقق المزدوج يتطلب ضبط كلٍ من شبكة IP الشركة وإحداثيات المقر معاً.';
        }

        if ($mode === OnsiteVerificationMode::BOTH) {
            if (!$ipMatched && !$gpsMatched) {
                return 'يجب الاتصال بشبكة نت الشركة والتواجد داخل نطاق المقر الجغرافي معاً.';
            }
            if (!$ipMatched) {
                return 'موقعك الجغرافي صحيح، لكن يجب الاتصال بشبكة الإنترنت الخاصة بالشركة لإتمام التحقق.';
            }
        }

        if ($gpsAccuracySuspicious) {
            return 'دقة تحديد الموقع (GPS) منخفضة جداً أو غير موثوقة. يرجى تفعيل الموقع الدقيق أو الاتصال بشبكة الشركة.';
        }

        if (($mode === OnsiteVerificationMode::GPS_ONLY || $mode === OnsiteVerificationMode::BOTH) && !$hasClientCoords) {
            return 'مطلوب السماح بتحديد الموقع الجغرافي (GPS) للتحقق من تواجدك داخل المقر.';
        }

        if ($distanceMeters !== null && $distanceMeters > $radiusMeters) {
            return "أنت خارج النطاق الجغرافي للمقر ({$distanceMeters} متر مقارنة بالحد المسموح {$radiusMeters} متر).";
        }

        if ($mode === OnsiteVerificationMode::IP_ONLY) {
            return 'تسجيل الحضور متاح فقط من داخل شبكة الإنترنت المعتمدة للشركة.';
        }

        return 'تعذر التحقق من تواجدك داخل الشركة عبر الشبكة أو الموقع الجغرافي.';
    }
}
