<?php

use App\Modules\Finance\Controllers\ClientLedgerController;
use App\Modules\Finance\Controllers\FinancialAccountController;
use App\Modules\Finance\Controllers\FinancialCategoryController;
use App\Modules\Finance\Controllers\FinancialReportController;
use App\Modules\Finance\Controllers\FinancialTransactionController;
use App\Modules\Finance\Controllers\SalaryController;
use App\Modules\Finance\Controllers\TaskCompensationController;
use App\Modules\Finance\Controllers\CommissionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Financial Module API Routes
|--------------------------------------------------------------------------
| Prefix: api/finance
| Middleware: auth:sanctum
*/

// --- 1. المعاملات المالية (Transactions Ledger) ---
Route::get('/transactions', [FinancialTransactionController::class, 'index'])
    ->middleware('permission:finance.view');

Route::post('/transactions', [FinancialTransactionController::class, 'store'])
    ->middleware('permission:finance.create');

Route::get('/transactions/{id}', [FinancialTransactionController::class, 'show'])
    ->middleware('permission:finance.view');

// يدعم كلاً من POST و PUT لتسهيل رفع المرفقات مع التحديث
Route::post('/transactions/{id}', [FinancialTransactionController::class, 'update'])
    ->middleware('permission:finance.edit');
Route::put('/transactions/{id}', [FinancialTransactionController::class, 'update'])
    ->middleware('permission:finance.edit');

Route::post('/transactions/{id}/void', [FinancialTransactionController::class, 'void'])
    ->middleware('permission:finance.void');

Route::get('/transactions/{id}/attachment', [FinancialTransactionController::class, 'downloadAttachment'])
    ->middleware('permission:finance.view');

// --- 2. الأقسام والتصنيفات (Categories) ---
Route::get('/categories', [FinancialCategoryController::class, 'index'])
    ->middleware('permission:finance.view');

Route::post('/categories', [FinancialCategoryController::class, 'store'])
    ->middleware('permission:finance.categories');

Route::get('/categories/{id}', [FinancialCategoryController::class, 'show'])
    ->middleware('permission:finance.view');

Route::put('/categories/{id}', [FinancialCategoryController::class, 'update'])
    ->middleware('permission:finance.categories');

Route::delete('/categories/{id}', [FinancialCategoryController::class, 'destroy'])
    ->middleware('permission:finance.categories');

// --- 3. الحسابات والخزن (Accounts & Wallets) ---
Route::get('/accounts', [FinancialAccountController::class, 'index'])
    ->middleware('permission:finance.view');

Route::post('/accounts', [FinancialAccountController::class, 'store'])
    ->middleware('permission:finance.accounts');

Route::get('/accounts/{id}', [FinancialAccountController::class, 'show'])
    ->middleware('permission:finance.view');

Route::put('/accounts/{id}', [FinancialAccountController::class, 'update'])
    ->middleware('permission:finance.accounts');

Route::delete('/accounts/{id}', [FinancialAccountController::class, 'destroy'])
    ->middleware('permission:finance.accounts');

// --- 4. حسابات ومقبوضات العملاء (Client Ledger & Statements) ---
Route::get('/clients/summary', [ClientLedgerController::class, 'summary'])
    ->middleware('permission:finance.view');

Route::get('/clients/{clientId}/statement', [ClientLedgerController::class, 'statement'])
    ->middleware('permission:finance.view');

Route::get('/clients/{clientId}/statement/export-excel', [ClientLedgerController::class, 'exportExcel'])
    ->middleware('permission:finance.view');

Route::get('/clients/{clientId}/check-retainer', [ClientLedgerController::class, 'checkRetainer'])
    ->middleware('permission:finance.view');

Route::get('/clients/receipt/{transactionId}', [ClientLedgerController::class, 'receipt'])
    ->middleware('permission:finance.view');

// --- 5. الرواتب ومسير الأجور (Salaries & Payroll) ---
Route::get('/salaries/payroll-sheet', [SalaryController::class, 'payrollSheet'])
    ->middleware('permission:finance.salaries');

Route::get('/salaries/check-status', [SalaryController::class, 'checkStatus'])
    ->middleware('permission:finance.salaries');

Route::get('/salaries/payslip/{transactionId}', [SalaryController::class, 'payslip'])
    ->middleware('permission:finance.salaries');

Route::get('/salaries/payslip-by-month/{userId}/{month}', [SalaryController::class, 'payslipByMonth'])
    ->middleware('permission:finance.salaries');

Route::get('/salaries/export-excel', [SalaryController::class, 'exportExcel'])
    ->middleware('permission:finance.salaries');

// --- 6. التقارير المالية (Financial Reports) ---
Route::get('/reports/profit-and-loss', [FinancialReportController::class, 'profitAndLoss'])
    ->middleware('permission:finance.reports');

Route::get('/reports/cash-flow', [FinancialReportController::class, 'cashFlow'])
    ->middleware('permission:finance.reports');

Route::match(['get', 'post'], '/reports/export-excel', [FinancialReportController::class, 'exportExcel'])
    ->middleware('permission:finance.reports');

// --- 7. مستحقات العمل بالتاسك (Per-Task Compensations) ---
Route::get('/compensations/freelancers-sheet', [TaskCompensationController::class, 'sheet'])
    ->middleware('permission:finance.salaries');

Route::get('/compensations/freelancers/{userId}/unsettled-tasks', [TaskCompensationController::class, 'unsettledTasks'])
    ->middleware('permission:finance.salaries');

Route::post('/compensations/freelancers/{userId}/settle', [TaskCompensationController::class, 'settle'])
    ->middleware('permission:finance.salaries');

Route::get('/compensations/tasks/voucher/{transactionId}', [TaskCompensationController::class, 'voucher'])
    ->middleware('permission:finance.salaries');

// --- 8. مستحقات العمولات والأرباح (Sales Commissions) ---
Route::get('/compensations/commissions-sheet', [CommissionController::class, 'sheet'])
    ->middleware('permission:finance.salaries');

Route::post('/compensations/commissions/{commissionId}/payout', [CommissionController::class, 'payout'])
    ->middleware('permission:finance.salaries');

Route::get('/compensations/commissions/voucher/{commissionId}', [CommissionController::class, 'voucher'])
    ->middleware('permission:finance.salaries');
