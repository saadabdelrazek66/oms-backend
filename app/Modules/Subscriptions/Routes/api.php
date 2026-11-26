<?php

use App\Modules\Subscriptions\Controllers\SubscriptionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Subscriptions Module API Routes
|--------------------------------------------------------------------------
| Prefix: api/subscriptions
| Middleware: auth:sanctum
*/

Route::get('/meta', [SubscriptionController::class, 'meta'])
    ->middleware('permission:subscriptions.view');

Route::get('/stats', [SubscriptionController::class, 'stats'])
    ->middleware('permission:subscriptions.view');

Route::get('/', [SubscriptionController::class, 'index'])
    ->middleware('permission:subscriptions.view');

Route::post('/', [SubscriptionController::class, 'store'])
    ->middleware('permission:subscriptions.create');

Route::get('/{subscription}', [SubscriptionController::class, 'show'])
    ->whereNumber('subscription')
    ->middleware('permission:subscriptions.view');

Route::put('/{subscription}', [SubscriptionController::class, 'update'])
    ->whereNumber('subscription')
    ->middleware('permission:subscriptions.edit');

Route::patch('/{subscription}', [SubscriptionController::class, 'update'])
    ->whereNumber('subscription')
    ->middleware('permission:subscriptions.edit');

Route::post('/{subscription}/renew', [SubscriptionController::class, 'renew'])
    ->whereNumber('subscription')
    ->middleware('permission:subscriptions.renew');

Route::post('/{subscription}/test-alert', [SubscriptionController::class, 'testAlert'])
    ->whereNumber('subscription')
    ->middleware('permission:subscriptions.test_alert');

Route::get('/{subscription}/logs', [SubscriptionController::class, 'logs'])
    ->whereNumber('subscription')
    ->middleware('permission:subscriptions.view');

Route::delete('/{subscription}', [SubscriptionController::class, 'destroy'])
    ->whereNumber('subscription')
    ->middleware('permission:subscriptions.delete');
