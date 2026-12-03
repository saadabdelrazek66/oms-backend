<?php

namespace App\Modules\Pricing\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PricingServiceProvider extends ServiceProvider
{
    /**
     * Register module configuration and container bindings.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../Config/pricing.php',
            'pricing'
        );
    }

    /**
     * Bootstrap module routes and migrations.
     */
    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerMigrations();
    }

    /**
     * Register API routes under the configured prefix and middleware.
     */
    protected function registerRoutes(): void
    {
        $prefix = config('pricing.route_prefix', 'api/pricing');
        $middleware = config('pricing.route_middleware', ['api', 'auth:sanctum']);

        Route::prefix($prefix)
            ->middleware($middleware)
            ->group(__DIR__ . '/../Routes/api.php');
    }

    /**
     * Load module-local database migrations for standalone reusability.
     */
    protected function registerMigrations(): void
    {
        $migrationsPath = __DIR__ . '/../Database/Migrations';
        if (is_dir($migrationsPath)) {
            $this->loadMigrationsFrom($migrationsPath);
        }
    }
}
