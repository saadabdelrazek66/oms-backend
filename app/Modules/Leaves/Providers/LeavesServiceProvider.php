<?php

namespace App\Modules\Leaves\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class LeavesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../Config/leaves.php',
            'leaves'
        );
    }

    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerMigrations();
    }

    protected function registerRoutes(): void
    {
        $routesPath = __DIR__ . '/../Routes/api.php';
        if (!file_exists($routesPath)) {
            return;
        }

        $prefix = config('leaves.route_prefix', 'api/leaves');
        $middleware = config('leaves.route_middleware', ['api', 'auth:sanctum']);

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
