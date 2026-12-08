<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    App\Modules\Notifications\Providers\NotificationServiceProvider::class,
    App\Modules\Finance\Providers\FinanceServiceProvider::class,
    App\Modules\Subscriptions\Providers\SubscriptionsServiceProvider::class,
    App\Modules\Pricing\Providers\PricingServiceProvider::class,
    App\Modules\Leaves\Providers\LeavesServiceProvider::class,
    App\Modules\Attendance\Providers\AttendanceServiceProvider::class,
    App\Modules\Performance\Providers\PerformanceServiceProvider::class,
];
