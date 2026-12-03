<?php

namespace App\Modules\Pricing\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Pricing\Requests\BulkPriceAdjustmentRequest;
use App\Modules\Pricing\Services\PricingPriceAdjustmentService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PricingPriceAdjustmentController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected PricingPriceAdjustmentService $adjustmentService
    ) {}

    public function preview(BulkPriceAdjustmentRequest $request): JsonResponse
    {
        $result = $this->adjustmentService->preview($request->validated());

        return $this->successResponse(
            $result,
            'تم تجهيز معاينة تعديل الأسعار بنجاح'
        );
    }

    public function apply(BulkPriceAdjustmentRequest $request): JsonResponse
    {
        $result = $this->adjustmentService->apply(
            $request->validated(),
            $request->user()?->id
        );

        return $this->successResponse(
            $result,
            "تم تطبيق تعديل الأسعار على {$result['affected_count']} خدمة بنجاح"
        );
    }

    public function logs(Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 15);
        $logs = $this->adjustmentService->listLogs($perPage);

        return $this->successResponse(
            $logs,
            'تم جلب سجل تعديلات الأسعار بنجاح'
        );
    }
}
