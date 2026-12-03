<?php

namespace App\Modules\Pricing\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Pricing\Models\PricingService;
use App\Modules\Pricing\Requests\FilterPricingServiceRequest;
use App\Modules\Pricing\Requests\StorePricingServiceRequest;
use App\Modules\Pricing\Requests\UpdatePricingServiceRequest;
use App\Modules\Pricing\Resources\PricingServiceResource;
use App\Modules\Pricing\Services\PricingCatalogService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;

class PricingServiceController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected PricingCatalogService $catalogService
    ) {}

    public function index(FilterPricingServiceRequest $request): JsonResponse
    {
        $result = $this->catalogService->listServices($request->validated());

        $responseData = PricingServiceResource::collection($result['paginator'])
            ->response()
            ->getData(true);
        $responseData['summary'] = $result['summary'];

        return $this->successResponse(
            $responseData,
            'تم جلب كتالوج الخدمات والتسعير بنجاح'
        );
    }

    public function options(): JsonResponse
    {
        return $this->successResponse(
            $this->catalogService->getServiceOptions(),
            'تم جلب خيارات الخدمات بنجاح'
        );
    }

    public function show(int $id): JsonResponse
    {
        $service = PricingService::with(['category:id,name,color', 'creator:id,name'])->findOrFail($id);

        return $this->successResponse(
            new PricingServiceResource($service),
            'تم جلب تفاصيل الخدمة بنجاح'
        );
    }

    public function store(StorePricingServiceRequest $request): JsonResponse
    {
        $service = $this->catalogService->createService(
            $request->validated(),
            $request->user()?->id
        );

        return $this->successResponse(
            new PricingServiceResource($service),
            'تم إضافة الخدمة وتسعيرها بنجاح',
            201
        );
    }

    public function update(UpdatePricingServiceRequest $request, int $id): JsonResponse
    {
        $service = PricingService::findOrFail($id);
        $updated = $this->catalogService->updateService(
            $service,
            $request->validated(),
            $request->user()?->id
        );

        return $this->successResponse(
            new PricingServiceResource($updated),
            'تم تحديث بيانات الخدمة وسعرها بنجاح'
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $service = PricingService::findOrFail($id);
        $this->catalogService->deleteService($service);

        return $this->successResponse(null, 'تم حذف الخدمة من الكتالوج بنجاح');
    }
}
