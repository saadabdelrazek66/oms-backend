<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Requests\StoreCategoryRequest;
use App\Modules\Finance\Resources\FinancialCategoryResource;
use App\Modules\Finance\Services\ExpenseAmortizationService;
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
        $data = $this->applyDefaultExpenseCycle($request->validated());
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

        $data['type'] = $data['type'] ?? $category->type->value;
        $data = $this->applyDefaultExpenseCycle($data, $category);

        $category->update($data);

        return $this->successResponse(
            new FinancialCategoryResource($category),
            'تم تحديث بيانات القسم بنجاح'
        );
    }

    private function applyDefaultExpenseCycle(array $data, ?FinancialCategory $existing = null): array
    {
        $typeVal = $data['type'] instanceof TransactionType
            ? $data['type']->value
            : (string) ($data['type'] ?? TransactionType::EXPENSE->value);

        if ($typeVal !== TransactionType::EXPENSE->value) {
            $data['default_expense_cycle'] = 'unscheduled';
            $data['default_allocation_months'] = 1;
            return $data;
        }

        $cycleInput = $data['default_expense_cycle']
            ?? ($existing?->default_expense_cycle?->value ?? $existing?->default_expense_cycle)
            ?? 'unscheduled';
        $monthsInput = isset($data['default_allocation_months'])
            ? (int) $data['default_allocation_months']
            : ($existing?->default_allocation_months ?? null);

        $normalized = app(ExpenseAmortizationService::class)->normalizeCycleAndMonths($cycleInput, $monthsInput);
        $data['default_expense_cycle'] = $normalized['expense_cycle'];
        $data['default_allocation_months'] = $normalized['allocation_months'];

        return $data;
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
