<?php

use App\Modules\Attendance\Controllers\AttendanceAdminController;
use App\Modules\Attendance\Controllers\AttendanceEmployeeController;
use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Enums\DeviceStatus;
use App\Modules\Attendance\Enums\FraudFlagType;
use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Modules\Attendance\Enums\PresenceCheckStatus;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Attendance Module API Routes
|--------------------------------------------------------------------------
| Prefix: api/attendance
| Middleware: auth:sanctum
*/

Route::get('/meta', function () {
    $mapEnum = fn (array $cases) => array_map(fn ($case) => [
        'value' => $case->value,
        'label' => $case->labelAr(),
    ], $cases);

    return response()->json([
        'status' => true,
        'data' => [
            'onsite_verification_modes' => $mapEnum(OnsiteVerificationMode::cases()),
            'attendance_statuses' => $mapEnum(AttendanceStatus::cases()),
            'presence_check_statuses' => $mapEnum(PresenceCheckStatus::cases()),
            'fraud_flag_types' => $mapEnum(FraudFlagType::cases()),
            'device_statuses' => $mapEnum(DeviceStatus::cases()),
        ],
    ]);
})->middleware('permission:attendance.clock,attendance.view_own,attendance.view_team,attendance.manage_reviews,attendance.manage_settings');

// --- Employee Self-Service Clock, Presence & Devices ---
Route::get('/my-status', [AttendanceEmployeeController::class, 'myStatus'])
    ->middleware('permission:attendance.clock,attendance.view_own');
Route::post('/check-in', [AttendanceEmployeeController::class, 'checkIn'])
    ->middleware(['permission:attendance.clock', 'throttle:20,1']);
Route::post('/check-out', [AttendanceEmployeeController::class, 'checkOut'])
    ->middleware(['permission:attendance.clock', 'throttle:20,1']);
Route::post('/breaks/start', [AttendanceEmployeeController::class, 'startBreak'])
    ->middleware('permission:attendance.clock');
Route::post('/breaks/end', [AttendanceEmployeeController::class, 'endBreak'])
    ->middleware('permission:attendance.clock');
Route::post('/heartbeat', [AttendanceEmployeeController::class, 'heartbeat'])
    ->middleware(['permission:attendance.clock', 'throttle:20,1']);
Route::post('/presence-checks/{id}/respond', [AttendanceEmployeeController::class, 'respondPresenceCheck'])
    ->middleware(['permission:attendance.clock', 'throttle:15,1']);
Route::post('/records/{id}/regularize', [AttendanceEmployeeController::class, 'submitRegularization'])
    ->middleware(['permission:attendance.clock', 'throttle:10,1']);
Route::get('/my-records', [AttendanceEmployeeController::class, 'myRecords'])
    ->middleware('permission:attendance.clock,attendance.view_own');
Route::get('/my-devices', [AttendanceEmployeeController::class, 'myDevices'])
    ->middleware('permission:attendance.clock,attendance.view_own');
Route::post('/webauthn/challenge', [AttendanceEmployeeController::class, 'webauthnChallenge'])
    ->middleware(['permission:attendance.clock,attendance.view_own', 'throttle:20,1']);
Route::post('/my-devices/{id}/webauthn', [AttendanceEmployeeController::class, 'registerWebAuthn'])
    ->middleware('permission:attendance.clock,attendance.view_own');

// --- Team Monitoring, Reviews & Policy ---
Route::get('/team/live', [AttendanceAdminController::class, 'teamLive'])
    ->middleware('permission:attendance.view_team,attendance.manage_reviews');
Route::get('/team/records', [AttendanceAdminController::class, 'teamRecords'])
    ->middleware('permission:attendance.view_team,attendance.manage_reviews');
Route::get('/reviews/summary', [AttendanceAdminController::class, 'reviewsSummary'])
    ->middleware('permission:attendance.view_team,attendance.manage_reviews');

Route::get('/devices', [AttendanceAdminController::class, 'listDevices'])
    ->middleware('permission:attendance.view_team,attendance.manage_reviews');
Route::post('/devices/{id}/approve', [AttendanceAdminController::class, 'approveDevice'])
    ->middleware('permission:attendance.manage_reviews');
Route::post('/devices/{id}/revoke', [AttendanceAdminController::class, 'revokeDevice'])
    ->middleware('permission:attendance.manage_reviews');

Route::get('/fraud-flags', [AttendanceAdminController::class, 'listFraudFlags'])
    ->middleware('permission:attendance.view_team,attendance.manage_reviews');
Route::post('/fraud-flags/{id}/resolve', [AttendanceAdminController::class, 'resolveFraudFlag'])
    ->middleware('permission:attendance.manage_reviews');

Route::get('/records/{id}/timeline', [AttendanceAdminController::class, 'recordTimeline'])
    ->middleware('permission:attendance.view_team,attendance.manage_reviews');
Route::post('/records/{id}/resolve', [AttendanceAdminController::class, 'resolveRecord'])
    ->middleware('permission:attendance.manage_reviews');
Route::post('/records/{id}/dispatch-presence-check', [AttendanceAdminController::class, 'triggerPresenceCheck'])
    ->middleware('permission:attendance.manage_reviews');

Route::get('/policy', [AttendanceAdminController::class, 'showPolicy'])
    ->middleware('permission:attendance.manage_settings,attendance.view_team');
Route::get('/reports/monthly', [AttendanceAdminController::class, 'monthlyReport'])
    ->middleware('permission:attendance.view_team,attendance.manage_reviews');
Route::get('/reports/monthly/export', [AttendanceAdminController::class, 'exportMonthlyExcel'])
    ->middleware('permission:attendance.view_team,attendance.manage_reviews');
Route::put('/policy', [AttendanceAdminController::class, 'updatePolicy'])
    ->middleware('permission:attendance.manage_settings');

Route::get('/locations', [AttendanceAdminController::class, 'listLocations'])
    ->middleware('permission:attendance.manage_settings,attendance.view_team');
Route::post('/locations', [AttendanceAdminController::class, 'storeLocation'])
    ->middleware('permission:attendance.manage_settings');
Route::put('/locations/{id}', [AttendanceAdminController::class, 'updateLocation'])
    ->middleware('permission:attendance.manage_settings');
Route::delete('/locations/{id}', [AttendanceAdminController::class, 'destroyLocation'])
    ->middleware('permission:attendance.manage_settings');

Route::get('/month-locks', [AttendanceAdminController::class, 'listMonthLocks'])
    ->middleware('permission:attendance.view_team,attendance.manage_reviews,attendance.manage_settings');
Route::post('/month-locks', [AttendanceAdminController::class, 'lockMonth'])
    ->middleware('permission:attendance.manage_reviews,attendance.manage_settings');
Route::delete('/month-locks/{month}', [AttendanceAdminController::class, 'unlockMonth'])
    ->middleware('permission:attendance.manage_settings');
