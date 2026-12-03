<?php

namespace App\Modules\Pricing\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Pricing\Enums\QuotationStatus;
use App\Modules\Pricing\Models\Quotation;
use App\Modules\Pricing\Requests\FilterQuotationRequest;
use App\Modules\Pricing\Requests\StoreQuotationRequest;
use App\Modules\Pricing\Requests\UpdateQuotationRequest;
use App\Modules\Pricing\Requests\UpdateQuotationStatusRequest;
use App\Modules\Pricing\Resources\QuotationResource;
use App\Modules\Pricing\Services\QuotationService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuotationController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected QuotationService $quotationService
    ) {}

    public function index(FilterQuotationRequest $request): JsonResponse
    {
        $result = $this->quotationService->listQuotations($request->validated());

        $responseData = QuotationResource::collection($result['paginator'])
            ->response()
            ->getData(true);
        $responseData['summary'] = $result['summary'];

        return $this->successResponse(
            $responseData,
            'تم جلب سجل عروض الأسعار والفواتير بنجاح'
        );
    }

    public function show(int $id): JsonResponse
    {
        $quotation = $this->quotationService->getQuotationDetails($id);

        return $this->successResponse(
            new QuotationResource($quotation),
            'تم جلب تفاصيل المستند المالي بنجاح'
        );
    }

    public function store(StoreQuotationRequest $request): JsonResponse
    {
        $quotation = $this->quotationService->createQuotation(
            $request->validated(),
            $request->user()?->id
        );

        return $this->successResponse(
            new QuotationResource($quotation),
            'تم إصدار المستند المالي وحفظه بنجاح',
            201
        );
    }

    public function update(UpdateQuotationRequest $request, int $id): JsonResponse
    {
        $quotation = Quotation::findOrFail($id);
        $updated = $this->quotationService->updateQuotation(
            $quotation,
            $request->validated(),
            $request->user()?->id
        );

        return $this->successResponse(
            new QuotationResource($updated),
            'تم تحديث بيانات المستند المالي بنجاح'
        );
    }

    public function updateStatus(UpdateQuotationStatusRequest $request, int $id): JsonResponse
    {
        $quotation = Quotation::findOrFail($id);
        $newStatus = QuotationStatus::from((string) $request->validated('status'));

        $updated = $this->quotationService->updateStatus(
            $quotation,
            $newStatus,
            $request->user()?->id
        );

        return $this->successResponse(
            new QuotationResource($updated),
            'تم تحديث حالة المستند بنجاح'
        );
    }

    public function duplicate(Request $request, int $id): JsonResponse
    {
        $source = Quotation::findOrFail($id);
        $copy = $this->quotationService->duplicate($source, $request->user()?->id);

        return $this->successResponse(
            new QuotationResource($copy),
            'تم نسخ المستند بنجاح',
            201
        );
    }

    public function convertToInvoice(Request $request, int $id): JsonResponse
    {
        $quotation = Quotation::findOrFail($id);
        $invoice = $this->quotationService->convertToInvoice($quotation, $request->user()?->id);

        return $this->successResponse(
            new QuotationResource($invoice),
            'تم تحويل عرض السعر إلى فاتورة رسمية في نفس السجل بنجاح'
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $quotation = Quotation::findOrFail($id);
        $this->quotationService->deleteQuotation($quotation);

        return $this->successResponse(null, 'تم حذف المستند بنجاح');
    }
}
