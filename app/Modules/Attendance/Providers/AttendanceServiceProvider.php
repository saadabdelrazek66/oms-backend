<?php

namespace App\Modules\Attendance\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AttendanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../Config/attendance.php',
            'attendance'
        );
    }

    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerMigrations();

        if ($this->app->runningInConsole()) {
            $this->commands([
                \App\Modules\Attendance\Console\AttendanceSweepCommand::class,
                \App\Modules\Attendance\Console\DispatchPresenceCheckCommand::class,
            ]);
        }
    }

    protected function registerRoutes(): void
    {
        $routesPath = __DIR__ . '/../Routes/api.php';
        if (!file_exists($routesPath)) {
            return;
        }

        $prefix = config('attendance.route_prefix', 'api/attendance');
        $middleware = config('attendance.route_middleware', ['api', 'auth:sanctum']);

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
