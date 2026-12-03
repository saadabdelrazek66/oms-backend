<?php

namespace App\Modules\Pricing\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Pricing\Models\PricingCategory;
use App\Modules\Pricing\Requests\StorePricingCategoryRequest;
use App\Modules\Pricing\Requests\UpdatePricingCategoryRequest;
use App\Modules\Pricing\Resources\PricingCategoryResource;
use App\Modules\Pricing\Services\PricingCatalogService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PricingCategoryController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected PricingCatalogService $catalogService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $activeOnly = filter_var($request->query('active_only', false), FILTER_VALIDATE_BOOLEAN);
        $categories = $this->catalogService->listCategories($activeOnly);

        return $this->successResponse(
            PricingCategoryResource::collection($categories),
            'تم جلب تصنيفات الخدمات بنجاح'
        );
    }

    public function store(StorePricingCategoryRequest $request): JsonResponse
    {
        $category = $this->catalogService->createCategory($request->validated());

        return $this->successResponse(
            new PricingCategoryResource($category),
            'تم إضافة تصنيف الخدمة بنجاح',
            201
        );
    }

    public function update(UpdatePricingCategoryRequest $request, int $id): JsonResponse
    {
        $category = PricingCategory::findOrFail($id);
        $updated = $this->catalogService->updateCategory($category, $request->validated());

        return $this->successResponse(
            new PricingCategoryResource($updated),
            'تم تحديث تصنيف الخدمة بنجاح'
        );
    }

    public function destroy(int $id): JsonResponse
    {
        $category = PricingCategory::findOrFail($id);
        $this->catalogService->deleteCategory($category);

        return $this->successResponse(null, 'تم حذف التصنيف بنجاح');
    }
}
