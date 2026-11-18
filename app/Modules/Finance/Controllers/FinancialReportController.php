<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\FinancialReportService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialReportController extends Controller
{
    use ApiResponseTrait;

    protected FinancialReportService $financialReportService;

    public function __construct(FinancialReportService $financialReportService)
    {
        $this->financialReportService = $financialReportService;
    }

    /**
     * تقرير الأرباح والخسائر (Profit & Loss / P&L)
     */
    public function profitAndLoss(Request $request): JsonResponse
    {
        $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        $startDate = $request->input('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->input('end_date', now()->endOfMonth()->toDateString());

        $report = $this->financialReportService->getProfitAndLoss($startDate, $endDate);

        return $this->successResponse($report, 'تم إنشاء تقرير الأرباح والخسائر بنجاح');
    }

    /**
     * تقرير السيولة والتدفق النقدي (Cash Flow & Liquidity)
     */
    public function cashFlow(): JsonResponse
    {
        $overview = $this->financialReportService->getCashFlowOverview();

        return $this->successResponse($overview, 'تم جلب تقرير التدفقات النقدية ومؤشرات السيولة بنجاح');
    }
}
