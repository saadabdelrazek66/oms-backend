<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\FinancialExcelExportService;
use App\Modules\Finance\Services\FinancialReportService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinancialReportController extends Controller
{
    use ApiResponseTrait;

    protected FinancialReportService $financialReportService;

    public function __construct(FinancialReportService $financialReportService)
    {
        $this->financialReportService = $financialReportService;
    }

    /**
     * تصدير تقرير الأرباح والمصروفات وتوزيع الشركاء إلى ملف Excel احترافي
     */
    public function exportExcel(Request $request, FinancialExcelExportService $excelService): StreamedResponse
    {
        $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'partners' => ['nullable', 'array'],
            'partners.*.name' => ['nullable', 'string', 'max:100'],
            'partners.*.percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'partners.*.notes' => ['nullable', 'string', 'max:150'],
        ]);

        $startDate = $request->input('start_date', now()->startOfMonth()->toDateString());
        $endDate = $request->input('end_date', now()->endOfMonth()->toDateString());
        $customPartners = $request->input('partners', []);

        return $excelService->export($startDate, $endDate, $customPartners);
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
