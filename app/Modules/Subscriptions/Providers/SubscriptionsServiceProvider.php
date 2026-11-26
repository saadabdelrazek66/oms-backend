<?php

namespace App\Modules\Subscriptions\Providers;

use App\Modules\Subscriptions\Console\CheckSubscriptionExpiriesCommand;
use App\Modules\Subscriptions\Contracts\ExpiryCalculatorInterface;
use App\Modules\Subscriptions\Services\ExpiryCalculatorService;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class SubscriptionsServiceProvider extends ServiceProvider
{
    /**
     * Register module configuration and container bindings.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../Config/subscriptions.php',
            'subscriptions'
        );

        $this->app->singleton(ExpiryCalculatorInterface::class, ExpiryCalculatorService::class);
    }

    /**
     * Bootstrap module routes, migrations, views, and commands.
     */
    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerMigrations();
        $this->registerViews();
        $this->registerCommands();
    }

    /**
     * Register module Artisan commands.
     */
    protected function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                CheckSubscriptionExpiriesCommand::class,
            ]);
        }
    }

    /**
     * Register API routes under the configured prefix and middleware.
     */
    protected function registerRoutes(): void
    {
        $prefix = config('subscriptions.route_prefix', 'api/subscriptions');
        $middleware = config('subscriptions.route_middleware', ['api', 'auth:sanctum']);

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

    /**
     * Load module-local Blade views (e.g. email templates).
     */
    protected function registerViews(): void
    {
        $viewsPath = __DIR__ . '/../Resources/views';
        if (is_dir($viewsPath)) {
            $this->loadViewsFrom($viewsPath, 'subscriptions');
        }
    }
}
