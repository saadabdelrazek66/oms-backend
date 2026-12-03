<?php

use App\Modules\Pricing\Controllers\PricingCategoryController;
use App\Modules\Pricing\Controllers\PricingPriceAdjustmentController;
use App\Modules\Pricing\Controllers\PricingServiceController;
use App\Modules\Pricing\Controllers\QuotationController;
use App\Modules\Pricing\Enums\DiscountType;
use App\Modules\Pricing\Enums\DocumentType;
use App\Modules\Pricing\Enums\PriceAdjustmentType;
use App\Modules\Pricing\Enums\QuotationStatus;
use App\Modules\Pricing\Enums\RoundingMode;
use App\Modules\Pricing\Enums\ServiceBillingType;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Pricing & Quotations Module API Routes
|--------------------------------------------------------------------------
| Prefix: api/pricing
| Middleware: auth:sanctum
*/

Route::get('/meta', function () {
    return response()->json([
        'status' => true,
        'data' => [
            'currencies' => config('pricing.defaults.supported_currencies', ['EGP', 'USD', 'SAR', 'AED']),
            'default_currency' => config('pricing.defaults.currency', 'EGP'),
            'billing_types' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
                'unit_label' => $case->unitLabelAr(),
            ], ServiceBillingType::cases()),
            'document_types' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
                'prefix' => $case->prefix(),
            ], DocumentType::cases()),
            'quotation_statuses' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
            ], QuotationStatus::cases()),
            'discount_types' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
            ], DiscountType::cases()),
            'adjustment_types' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
            ], PriceAdjustmentType::cases()),
            'rounding_modes' => array_map(fn ($case) => [
                'value' => $case->value,
                'label' => $case->labelAr(),
            ], RoundingMode::cases()),
        ],
    ]);
})->middleware('permission:pricing.view,quotations.view');

// --- 1. تصنيفات الخدمات (Pricing Categories) ---
Route::get('/categories', [PricingCategoryController::class, 'index'])
    ->middleware('permission:pricing.view,quotations.view');
Route::post('/categories', [PricingCategoryController::class, 'store'])
    ->middleware('permission:pricing.manage');
Route::put('/categories/{id}', [PricingCategoryController::class, 'update'])
    ->whereNumber('id')
    ->middleware('permission:pricing.manage');
Route::delete('/categories/{id}', [PricingCategoryController::class, 'destroy'])
    ->whereNumber('id')
    ->middleware('permission:pricing.manage');

// --- 2. كتالوج الخدمات والتسعير (Services Catalog) ---
Route::get('/services/options', [PricingServiceController::class, 'options'])
    ->middleware('permission:pricing.view,quotations.view,quotations.create,quotations.edit');
Route::get('/services', [PricingServiceController::class, 'index'])
    ->middleware('permission:pricing.view');
Route::get('/services/{id}', [PricingServiceController::class, 'show'])
    ->whereNumber('id')
    ->middleware('permission:pricing.view');
Route::post('/services', [PricingServiceController::class, 'store'])
    ->middleware('permission:pricing.manage');
Route::put('/services/{id}', [PricingServiceController::class, 'update'])
    ->whereNumber('id')
    ->middleware('permission:pricing.manage');
Route::delete('/services/{id}', [PricingServiceController::class, 'destroy'])
    ->whereNumber('id')
    ->middleware('permission:pricing.manage');

// --- 3. التعديل الجماعي للأسعار وسجل التدقيق (Bulk Price Adjustments) ---
Route::post('/adjustments/preview', [PricingPriceAdjustmentController::class, 'preview'])
    ->middleware('permission:pricing.bulk_adjust');
Route::post('/adjustments/apply', [PricingPriceAdjustmentController::class, 'apply'])
    ->middleware('permission:pricing.bulk_adjust');
Route::get('/adjustments/logs', [PricingPriceAdjustmentController::class, 'logs'])
    ->middleware('permission:pricing.view,pricing.bulk_adjust');

// --- 4. مركز عروض الأسعار والفواتير (Quotations & Invoices Center) ---
Route::get('/quotations', [QuotationController::class, 'index'])
    ->middleware('permission:quotations.view');
Route::post('/quotations', [QuotationController::class, 'store'])
    ->middleware('permission:quotations.create');
Route::get('/quotations/{id}', [QuotationController::class, 'show'])
    ->whereNumber('id')
    ->middleware('permission:quotations.view,quotations.export');
Route::put('/quotations/{id}', [QuotationController::class, 'update'])
    ->whereNumber('id')
    ->middleware('permission:quotations.edit');
Route::patch('/quotations/{id}/status', [QuotationController::class, 'updateStatus'])
    ->whereNumber('id')
    ->middleware('permission:quotations.edit');
Route::post('/quotations/{id}/duplicate', [QuotationController::class, 'duplicate'])
    ->whereNumber('id')
    ->middleware('permission:quotations.create');
Route::post('/quotations/{id}/convert-to-invoice', [QuotationController::class, 'convertToInvoice'])
    ->whereNumber('id')
    ->middleware('permission:quotations.create,quotations.edit');
Route::delete('/quotations/{id}', [QuotationController::class, 'destroy'])
    ->whereNumber('id')
    ->middleware('permission:quotations.delete');
