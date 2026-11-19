<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\FinancialTransaction;
use App\Modules\Finance\Services\TaskCompensationService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskCompensationController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected TaskCompensationService $taskService
    ) {}

    /**
     * كشف جميع الفريلانسرز بنظام التاسك ومستحقاتهم المعلقة والمسددة
     */
    public function sheet(): JsonResponse
    {
        $data = $this->taskService->getFreelancersSheet();
        return $this->successResponse($data, 'تم جلب كشف مستحقات الفريلانسرز بنجاح');
    }

    /**
     * جلب المهام المنجزة المعتمدة غير المسددة لموظف معين
     */
    public function unsettledTasks(int $userId): JsonResponse
    {
        $data = $this->taskService->getUnsettledTasks($userId);
        return $this->successResponse($data, 'تم جلب المهام غير المسددة بنجاح');
    }

    /**
     * تنفيذ تسوية وصرف مستحقات المهام المحددة (أول بأول أو دفعة)
     */
    public function settle(Request $request, int $userId): JsonResponse
    {
        $validated = $request->validate([
            'item_keys' => 'required|array|min:1',
            'item_keys.*' => 'string',
            'account_id' => 'required|integer|exists:financial_accounts,id',
            'payment_method' => 'nullable|string',
            'reference_number' => 'nullable|string|max:100',
            'transaction_date' => 'nullable|date',
        ]);

        $result = $this->taskService->settleTasks($userId, $validated['item_keys'], $validated, $request->user());

        return $this->successResponse($result, $result['message']);
    }

    /**
     * عرض سند صرف المهام الرسمي
     */
    public function voucher(int $transactionId): JsonResponse
    {
        $transaction = FinancialTransaction::findOrFail($transactionId);
        $voucher = $this->taskService->formatTaskVoucher($transaction);
        return $this->successResponse($voucher, 'تم جلب سند صرف المهام بنجاح');
    }
}

