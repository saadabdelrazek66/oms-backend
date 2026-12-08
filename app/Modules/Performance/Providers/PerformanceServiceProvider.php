<?php

namespace App\Modules\Performance\Providers;

use App\Modules\Performance\Observers\PerformanceTrackingObserver;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class PerformanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../Config/performance.php',
            'performance'
        );
    }

    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerMigrations();
        PerformanceTrackingObserver::register();

        if ($this->app->runningInConsole()) {
            $this->commands([
                \App\Modules\Performance\Console\PerformanceOverdueSweepCommand::class,
                \App\Modules\Performance\Console\PerformanceMonthlySnapshotCommand::class,
            ]);
        }
    }

    protected function registerRoutes(): void
    {
        $routesPath = __DIR__ . '/../Routes/api.php';
        if (!file_exists($routesPath)) {
            return;
        }

        $prefix = config('performance.route_prefix', 'api/performance');
        $middleware = config('performance.route_middleware', ['api', 'auth:sanctum']);

        Route::prefix($prefix)
            ->middleware($middleware)
            ->group($routesPath);
    }

    protected function registerMigrations(): void
    {
        $migrationsPath = __DIR__ . '/../Database/Migrations';
        if (is_dir($migrationsPath)) {
            $this->loadMigrationsFrom($migrationsPath);
        }
    }
}
