<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Spatie\Activitylog\Contracts\Activity;

class ActivityLogHelper
{
    /**
     * Translate an activity event slug into natural Arabic action phrasing.
     */
    public static function eventActionArabic(string $eventName): string
    {
        return match (strtolower(trim($eventName))) {
            'created' => 'إنشاء',
            'updated' => 'تعديل',
            'deleted' => 'حذف',
            'restored' => 'استعادة',
            'archived' => 'أرشفة',
            'unarchived' => 'فك أرشفة',
            default => $eventName,
        };
    }

    /**
     * Capture compact diagnostic metadata (request endpoint, IP, source) without PII bloat.
     *
     * @return array<string, mixed>
     */
    public static function buildTechnicalContext(): array
    {
        $request = app()->bound('request') ? request() : null;
        $isHttp = $request instanceof Request
            && (!app()->runningInConsole() || $request->path() !== '/' || $request->method() !== 'GET');

        if ($isHttp) {
            return array_filter([
                'source' => 'http',
                'method' => $request->method(),
                'endpoint' => '/' . ltrim($request->path(), '/'),
                'route_name' => $request->route()?->getName(),
                'ip' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 160),
            ], static fn ($value) => $value !== null && $value !== '');
        }

        return [
            'source' => app()->runningUnitTests() ? 'test' : 'cli',
        ];
    }

    /**
     * Safely attach structured human context and technical diagnostics into an activity log entry.
     *
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $extraTechnical
     */
    public static function mergeActivityProperties(
        Activity $activity,
        array $context = [],
        array $extraTechnical = []
    ): void {
        $existing = $activity->properties;
        $props = $existing instanceof \Illuminate\Support\Collection
            ? $existing->toArray()
            : (is_array($existing) ? $existing : []);

        $cleanContext = array_filter(
            $context,
            static fn ($value) => $value !== null && $value !== ''
        );

        $existingTechnical = is_array($props['technical'] ?? null) ? $props['technical'] : [];
        $technical = array_filter(
            array_merge(self::buildTechnicalContext(), $existingTechnical, $extraTechnical),
            static fn ($value) => $value !== null && $value !== ''
        );

        if (!empty($cleanContext)) {
            $props['context'] = array_merge(
                is_array($props['context'] ?? null) ? $props['context'] : [],
                $cleanContext
            );
        }

        if (!empty($technical)) {
            $props['technical'] = $technical;
        }

        $activity->properties = collect($props);
    }

    /**
     * Format description and technical context uniformly for standard Eloquent entities.
     *
     * @param  array<string, mixed>  $extraContext
     */
    public static function tapStandardEntity(
        Activity $activity,
        string $eventName,
        string $entityArabic,
        int|string|null $id,
        ?string $label = null,
        array $extraContext = [],
        ?string $modelClass = null
    ): void {
        $action = self::eventActionArabic($eventName);
        $cleanLabel = $label !== null ? trim(strip_tags($label)) : '';
        $labelPart = $cleanLabel !== '' ? ': «' . Str::limit($cleanLabel, 60) . '»' : '';
        $idPart = $id ? " (#{$id})" : '';
        $activity->description = trim("تم {$action} {$entityArabic}{$labelPart}{$idPart}");

        self::mergeActivityProperties($activity, $extraContext, array_filter([
            'subject_model' => $modelClass,
            'subject_id' => $id,
        ], static fn ($value) => $value !== null && $value !== ''));
    }
}
