<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Requests\StoreAccountRequest;
use App\Modules\Finance\Resources\FinancialAccountResource;
use App\Modules\Finance\Resources\FinancialTransactionResource;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialAccountController extends Controller
{
    use ApiResponseTrait;

    /**
     * عرض قائمة الحسابات والخزن مع أرصدتها ومؤشر السيولة الكلية
     */
    public function index(Request $request): JsonResponse
    {
        $query = FinancialAccount::query();

        if ($request->has('is_active')) {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        $accounts = $query->orderBy('name')->get();

        // Calculate total liquidity by currency
        $liquiditySummary = [];
        foreach ($accounts as $acc) {
            $curr = $acc->currency ?? 'EGP';
            if (!isset($liquiditySummary[$curr])) {
                $liquiditySummary[$curr] = '0.00';
            }
            if ($acc->is_active) {
                $liquiditySummary[$curr] = bcadd($liquiditySummary[$curr], (string) ($acc->current_balance ?? '0.00'), 2);
            }
        }

        return $this->successResponse([
            'accounts' => FinancialAccountResource::collection($accounts),
            'liquidity_summary' => $liquiditySummary,
        ], 'تم جلب الحسابات والأرصدة بنجاح');
    }

    /**
     * إنشاء حساب مالي أو محفظة جديدة
     */
    public function store(StoreAccountRequest $request): JsonResponse
    {
        $data = $request->validated();
        if (!isset($data['current_balance'])) {
            $data['current_balance'] = $data['opening_balance'] ?? 0.00;
        }

        $account = FinancialAccount::create($data);

        return $this->successResponse(
            new FinancialAccountResource($account),
            'تم إنشاء الحساب المالي بنجاح',
            201
        );
    }

    /**
     * عرض تفاصيل حساب مالي وآخر معاملاته
     */
    public function show(int $id): JsonResponse
    {
        $account = FinancialAccount::findOrFail($id);

        $recentTransactions = $account->transactions()
            ->with(['category', 'creator'])
            ->latest('transaction_date')
            ->latest('id')
            ->limit(10)
            ->get();

        return $this->successResponse([
            'account' => new FinancialAccountResource($account),
            'recent_transactions' => FinancialTransactionResource::collection($recentTransactions),
        ], 'تم جلب بيانات الحساب بنجاح');
    }

    /**
     * تحديث بيانات حساب مالي
     */
    public function update(StoreAccountRequest $request, int $id): JsonResponse
    {
        $account = FinancialAccount::findOrFail($id);
        $data = $request->validated();

        $account->update($data);

        return $this->successResponse(
            new FinancialAccountResource($account),
            'تم تحديث بيانات الحساب بنجاح'
        );
    }

    /**
     * حذف أو تعطيل حساب مالي
     */
    public function destroy(int $id): JsonResponse
    {
        $account = FinancialAccount::findOrFail($id);

        if ($account->transactions()->exists()) {
            return response()->json([
                'status' => false,
                'message' => 'لا يمكن حذف الحساب لوجود معاملات مالية مسجلة عليه. يرجى إلغاء تفعيله بدلاً من حذفه.'
            ], 422);
        }

        $account->delete();

        return $this->successResponse(null, 'تم حذف الحساب المالي بنجاح');
    }
}
