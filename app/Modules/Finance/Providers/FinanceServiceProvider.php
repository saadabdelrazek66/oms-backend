<?php

namespace App\Modules\Finance\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class FinanceServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->registerRoutes();
    }

    /**
     * تسجيل مسارات الـ API الخاصة بموديول المالية
     */
    protected function registerRoutes(): void
    {
        Route::prefix('api/finance')
            ->middleware('auth:sanctum')
            ->group(base_path('app/Modules/Finance/Routes/api.php'));
    }
}
