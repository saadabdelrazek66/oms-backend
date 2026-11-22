<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\PayrollExcelExportService;
use App\Modules\Finance\Services\SalaryProcessingService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SalaryController extends Controller
{
    use ApiResponseTrait;

    protected SalaryProcessingService $salaryProcessingService;

    public function __construct(SalaryProcessingService $salaryProcessingService)
    {
        $this->salaryProcessingService = $salaryProcessingService;
    }

    /**
     * تصدير مسير الرواتب والمستحقات والعمولات إلى ملف Excel احترافي
     */
    public function exportExcel(Request $request, PayrollExcelExportService $excelService): StreamedResponse
    {
        $request->validate([
            'month' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'scope' => ['nullable', 'string', 'in:all,paid,paid_only'],
            'include_freelancers' => ['nullable'],
            'include_commissions' => ['nullable'],
        ]);

        $month = $request->input('month', now()->format('Y-m'));
        $scope = $request->input('scope', 'all');
        $includeFreelancers = filter_var($request->input('include_freelancers', true), FILTER_VALIDATE_BOOLEAN);
        $includeCommissions = filter_var($request->input('include_commissions', true), FILTER_VALIDATE_BOOLEAN);

        return $excelService->export($month, [
            'scope' => $scope,
            'include_freelancers' => $includeFreelancers,
            'include_commissions' => $includeCommissions,
        ]);
    }

    /**
     * مسير الرواتب الشهري (قائمة الموظفين، المسدد، المتبقي، والمتعاقدين الخارجيين)
     */
    public function payrollSheet(Request $request): JsonResponse
    {
        $request->validate([
            'month' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);

        $month = $request->input('month', now()->format('Y-m'));

        $sheet = $this->salaryProcessingService->getMonthlyPayrollSheet($month);

        return $this->successResponse($sheet, "تم جلب مسير الرواتب لشهر {$month} بنجاح");
    }

    /**
     * التحقق من حالة صرف راتب موظف لشهر محدد (لمنع الازدواجية والتكرار)
     */
    public function checkStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'salary_month' => ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'transaction_id' => ['nullable', 'integer'],
        ]);

        $status = $this->salaryProcessingService->checkSalaryStatus(
            (int) $validated['user_id'],
            $validated['salary_month'],
            isset($validated['transaction_id']) ? (int) $validated['transaction_id'] : null
        );

        return $this->successResponse($status, 'تم فحص حالة صرف الراتب بنجاح');
    }

    /**
     * إرجاع بيانات فاتورة / سند صرف الراتب الرسمي برقم المعاملة
     */
    public function payslip(int $transactionId): JsonResponse
    {
        $payslip = $this->salaryProcessingService->getPayslipByTransactionId($transactionId);

        return $this->successResponse($payslip, 'تم جلب بيانات سند صرف الراتب بنجاح');
    }

    /**
     * إرجاع بيانات فاتورة / سند صرف الراتب الرسمي برقم الموظف والشهر
     */
    public function payslipByMonth(int $userId, string $month): JsonResponse
    {
        $payslip = $this->salaryProcessingService->getPayslipByUserAndMonth($userId, $month);

        return $this->successResponse($payslip, 'تم جلب بيانات سند صرف الراتب بنجاح');
    }
}
