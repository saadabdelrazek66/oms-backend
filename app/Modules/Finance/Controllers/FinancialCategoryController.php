<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Requests\StoreCategoryRequest;
use App\Modules\Finance\Resources\FinancialCategoryResource;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class FinancialCategoryController extends Controller
{
    use ApiResponseTrait;

    /**
     * قائمة أقسام وتصنيفات المعاملات المالية
     */
    public function index(Request $request): JsonResponse
    {
        $query = FinancialCategory::withCount('transactions')
            ->whereNull('parent_id')
            ->with(['children' => function ($q) {
                $q->withCount('transactions');
            }]);

        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        $categories = $query->orderBy('name')->get();

        return $this->successResponse(
            FinancialCategoryResource::collection($categories),
            'تم جلب الأقسام بنجاح'
        );
    }

    /**
     * إضافة قسم مالي جديد
     */
    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $data = $request->validated();
        if (empty($data['slug'])) {
            $data['slug'] = Str::slug($data['name']);
            // Ensure unique slug
            $originalSlug = $data['slug'];
            $counter = 1;
            while (FinancialCategory::where('slug', $data['slug'])->exists()) {
                $data['slug'] = "{$originalSlug}-{$counter}";
                $counter++;
            }
        }

        $category = FinancialCategory::create($data);

        return $this->successResponse(
            new FinancialCategoryResource($category),
            'تم إضافة القسم المالي بنجاح',
            201
        );
    }

    /**
     * عرض تفاصيل قسم مالي
     */
    public function show(int $id): JsonResponse
    {
        $category = FinancialCategory::withCount('transactions')
            ->with('children')
            ->findOrFail($id);

        return $this->successResponse(
            new FinancialCategoryResource($category),
            'تم جلب تفاصيل القسم بنجاح'
        );
    }

    /**
     * تحديث بيانات قسم مالي
     */
    public function update(StoreCategoryRequest $request, int $id): JsonResponse
    {
        $category = FinancialCategory::findOrFail($id);
        $data = $request->validated();

        if ($category->is_system) {
            // Protect system slug and type from accidental mutation
            unset($data['slug'], $data['type'], $data['is_system']);
        }

        $category->update($data);

        return $this->successResponse(
            new FinancialCategoryResource($category),
            'تم تحديث بيانات القسم بنجاح'
        );
    }

    /**
     * حذف قسم مالي
     */
    public function destroy(int $id): JsonResponse
    {
        $category = FinancialCategory::findOrFail($id);

        if ($category->is_system) {
            return response()->json([
                'status' => false,
                'message' => 'لا يمكن حذف الأقسام الأساسية للنظام.'
            ], 422);
        }

        if ($category->transactions()->exists()) {
            return response()->json([
                'status' => false,
                'message' => 'لا يمكن حذف القسم لوجود معاملات مالية سابقة مرتبطة به. يمكنك إلغاء تفعيله بدلاً من حذفه.'
            ], 422);
        }

        $category->delete();

        return $this->successResponse(null, 'تم حذف القسم المالي بنجاح');
    }
}
