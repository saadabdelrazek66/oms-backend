<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class CatalogCache
{
    public const DOMAIN_USERS_OPTIONS = 'users_options';
    public const DOMAIN_CLIENTS_OPTIONS = 'clients_options';
    public const DOMAIN_PLAN_CATEGORIES_OPTIONS = 'plan_categories_options';
    public const DOMAIN_CONTENT_PLANS_OPTIONS = 'content_plans_options';
    public const DOMAIN_ATTENDANCE_POLICY = 'attendance_policy';
    public const DOMAIN_MANAGER_DASHBOARD = 'manager_dashboard';

    /**
     * Cache a value under a versioned key so any mutation in that domain
     * invalidates all variants in O(1) without requiring cache tags.
     */
    public static function rememberVersioned(string $domain, string $variant, int $ttlSeconds, callable $resolver): mixed
    {
        $version = self::version($domain);
        $key = "catalog:{$domain}:v{$version}:{$variant}";

        return Cache::remember($key, $ttlSeconds, $resolver);
    }

    /**
     * Get the current monotonic cache version for a domain.
     */
    public static function version(string $domain): int
    {
        return (int) Cache::rememberForever(self::versionKey($domain), fn (): int => 1);
    }

    /**
     * Bump the domain version so all previously cached variants become unreachable immediately.
     */
    public static function bump(string $domain): void
    {
        $verKey = self::versionKey($domain);
        $next = ((int) Cache::get($verKey, 1)) + 1;
        Cache::forever($verKey, $next);
    }

    private static function versionKey(string $domain): string
    {
        return "catalog_ver:{$domain}";
    }
}
