<?php

use App\Modules\Leaves\Controllers\LeaveRequestController;
use App\Modules\Leaves\Controllers\LeaveSettingsController;
use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Modules\Leaves\Enums\LeaveDeductionSource;
use App\Modules\Leaves\Enums\LeaveLedgerAction;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Leaves Module API Routes
|--------------------------------------------------------------------------
| Prefix: api/leaves
| Middleware: auth:sanctum
*/

Route::get('/meta', function () {
    $weekdaysMap = config('leaves.weekdays', []);

    return response()->json([
        'status' => true,
        'data' => [
            'deduction_sources' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
            ], LeaveDeductionSource::cases()),
            'request_statuses' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
            ], LeaveRequestStatus::cases()),
            'ledger_actions' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
            ], LeaveLedgerAction::cases()),
            'half_day_periods' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
            ], HalfDayPeriod::cases()),
            'weekdays' => collect($weekdaysMap)->map(fn ($label, $value) => [
                'value' => $value,
                'label' => $label,
            ])->values()->all(),
        ],
    ]);
})->middleware('permission:leaves.view_own,leaves.apply,leaves.view_team,leaves.approve,leaves.manage_balances,leaves.manage_settings');

// --- Self-Service Balances & Effective Schedule ---
Route::get('/my-balances', [LeaveSettingsController::class, 'myBalances'])
    ->middleware('permission:leaves.view_own,leaves.apply');
Route::get('/my-schedule', [LeaveSettingsController::class, 'mySchedule'])
    ->middleware('permission:leaves.view_own,leaves.apply');

// --- Leave Types ---
Route::get('/types', [LeaveSettingsController::class, 'listTypes'])
    ->middleware('permission:leaves.view_own,leaves.apply,leaves.view_team,leaves.manage_settings,leaves.manage_balances');
Route::post('/types', [LeaveSettingsController::class, 'storeType'])
    ->middleware('permission:leaves.manage_settings');
Route::put('/types/{id}', [LeaveSettingsController::class, 'updateType'])
    ->whereNumber('id')
    ->middleware('permission:leaves.manage_settings');
Route::delete('/types/{id}', [LeaveSettingsController::class, 'destroyType'])
    ->whereNumber('id')
    ->middleware('permission:leaves.manage_settings');

// --- Holidays ---
Route::get('/holidays', [LeaveSettingsController::class, 'listHolidays'])
    ->middleware('permission:leaves.view_own,leaves.apply,leaves.view_team,leaves.manage_settings');
Route::post('/holidays', [LeaveSettingsController::class, 'storeHoliday'])
    ->middleware('permission:leaves.manage_settings');
Route::put('/holidays/{id}', [LeaveSettingsController::class, 'updateHoliday'])
    ->whereNumber('id')
    ->middleware('permission:leaves.manage_settings');
Route::delete('/holidays/{id}', [LeaveSettingsController::class, 'destroyHoliday'])
    ->whereNumber('id')
    ->middleware('permission:leaves.manage_settings');

// --- Dynamic Department & Employee Schedules ---
Route::get('/schedules/departments', [LeaveSettingsController::class, 'listDepartmentSchedules'])
    ->middleware('permission:leaves.manage_settings,leaves.view_team');
Route::put('/schedules/departments/{id}', [LeaveSettingsController::class, 'updateDepartmentSchedule'])
    ->whereNumber('id')
    ->middleware('permission:leaves.manage_settings');
Route::get('/schedules/employees', [LeaveSettingsController::class, 'listEmployeeSchedules'])
    ->middleware('permission:leaves.manage_settings,leaves.manage_balances,leaves.view_team');
Route::put('/schedules/employees/{id}', [LeaveSettingsController::class, 'updateEmployeeSchedule'])
    ->whereNumber('id')
    ->middleware('permission:leaves.manage_settings');

// --- Employee Balances & Ledgers Management ---
Route::get('/balances', [LeaveSettingsController::class, 'listBalances'])
    ->middleware('permission:leaves.manage_balances,leaves.view_team');
Route::post('/balances/initialize', [LeaveSettingsController::class, 'initializeYearBalances'])
    ->middleware('permission:leaves.manage_balances');
Route::put('/balances/{id}', [LeaveSettingsController::class, 'updateBalance'])
    ->whereNumber('id')
    ->middleware('permission:leaves.manage_balances');
Route::post('/balances/{id}/adjust', [LeaveSettingsController::class, 'adjustBalance'])
    ->whereNumber('id')
    ->middleware('permission:leaves.manage_balances');
Route::get('/balances/ledgers', [LeaveSettingsController::class, 'listLedgers'])
    ->middleware('permission:leaves.manage_balances,leaves.view_own');

// --- Leave Requests Workflow & Team Calendar ---
Route::post('/requests/preview', [LeaveRequestController::class, 'preview'])
    ->middleware('permission:leaves.view_own,leaves.apply,leaves.approve,leaves.manage_balances');
Route::get('/my-requests', [LeaveRequestController::class, 'myRequests'])
    ->middleware('permission:leaves.view_own,leaves.apply');
Route::get('/requests', [LeaveRequestController::class, 'index'])
    ->middleware('permission:leaves.view_team,leaves.approve');
Route::post('/requests', [LeaveRequestController::class, 'store'])
    ->middleware('permission:leaves.apply');
Route::get('/requests/{id}', [LeaveRequestController::class, 'show'])
    ->whereNumber('id')
    ->middleware('permission:leaves.view_own,leaves.apply,leaves.view_team,leaves.approve');
Route::post('/requests/{id}/approve', [LeaveRequestController::class, 'approve'])
    ->whereNumber('id')
    ->middleware('permission:leaves.approve');
Route::post('/requests/{id}/reject', [LeaveRequestController::class, 'reject'])
    ->whereNumber('id')
    ->middleware('permission:leaves.approve');
Route::post('/requests/{id}/cancel', [LeaveRequestController::class, 'cancel'])
    ->whereNumber('id')
    ->middleware('permission:leaves.apply,leaves.approve');
Route::get('/calendar', [LeaveRequestController::class, 'calendar'])
    ->middleware('permission:leaves.view_team,leaves.approve,leaves.view_own');
