<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\FinancialCommission;
use App\Modules\Finance\Services\CommissionService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CommissionController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected CommissionService $commissionService
    ) {}

    /**
     * كشف جميع العمولات المستحقة والمسددة وإحصائياتها
     */
    public function sheet(): JsonResponse
    {
        $data = $this->commissionService->getCommissionsSheet();
        return $this->successResponse($data, 'تم جلب كشف العمولات بنجاح');
    }

    /**
     * تنفيذ صرف عمولة لموظف المبيعات
     */
    public function payout(Request $request, int $commissionId): JsonResponse
    {
        $validated = $request->validate([
            'account_id' => 'required|integer|exists:financial_accounts,id',
            'payment_method' => 'nullable|string',
            'reference_number' => 'nullable|string|max:100',
            'transaction_date' => 'nullable|date',
        ]);

        $result = $this->commissionService->payoutCommission($commissionId, $validated, $request->user());

        return $this->successResponse($result, $result['message']);
    }

    /**
     * عرض سند صرف العمولة الرسمي
     */
    public function voucher(int $commissionId): JsonResponse
    {
        $commission = FinancialCommission::findOrFail($commissionId);
        $voucher = $this->commissionService->formatCommissionVoucher($commission);
        return $this->successResponse($voucher, 'تم جلب سند صرف العمولة بنجاح');
    }
}

