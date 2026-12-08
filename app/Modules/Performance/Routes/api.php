<?php

use App\Modules\Performance\Controllers\PerformanceAdminController;
use App\Modules\Performance\Controllers\PerformanceEmployeeController;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Enums\PointRuleCategory;
use App\Modules\Performance\Enums\PointSourceType;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Performance & Points Module API Routes
|--------------------------------------------------------------------------
| Prefix: api/performance
| Middleware: api, auth:sanctum
*/

Route::get('/meta', function () {
    $mapEnum = fn (array $cases) => array_map(fn ($case) => [
        'value' => $case->value,
        'label' => $case->labelAr(),
    ], $cases);

    return response()->json([
        'status' => true,
        'data' => [
            'source_types' => $mapEnum(PointSourceType::cases()),
            'entry_statuses' => $mapEnum(PointEntryStatus::cases()),
            'rule_categories' => $mapEnum(PointRuleCategory::cases()),
        ],
    ]);
})->middleware('permission:performance.view_own,performance.view_team,performance.manage');

Route::get('/me', [PerformanceEmployeeController::class, 'myPerformance'])
    ->middleware('permission:performance.view_own,performance.view_team,performance.manage');

Route::get('/rules', [PerformanceAdminController::class, 'rules'])
    ->middleware('permission:performance.view_own,performance.view_team,performance.manage');

Route::get('/team', [PerformanceAdminController::class, 'team'])
    ->middleware('permission:performance.view_team,performance.manage');

Route::get('/entries', [PerformanceAdminController::class, 'entries'])
    ->middleware('permission:performance.view_team,performance.manage');

Route::post('/entries/manual', [PerformanceAdminController::class, 'storeManual'])
    ->middleware('permission:performance.manage');

Route::post('/entries/{id}/waive', [PerformanceAdminController::class, 'waive'])
    ->whereNumber('id')
    ->middleware('permission:performance.manage');

Route::put('/rules/{rule}', [PerformanceAdminController::class, 'updateRule'])
    ->whereNumber('rule')
    ->middleware('permission:performance.manage');

Route::get('/snapshots', [PerformanceAdminController::class, 'snapshots'])
    ->middleware('permission:performance.view_own,performance.view_team,performance.manage');

Route::post('/snapshots/generate', [PerformanceAdminController::class, 'generateSnapshots'])
    ->middleware('permission:performance.manage');

Route::post('/sweep-overdue', [PerformanceAdminController::class, 'sweepOverdue'])
    ->middleware('permission:performance.manage');
