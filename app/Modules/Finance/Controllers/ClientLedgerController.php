<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Resources\FinancialTransactionResource;
use App\Modules\Finance\Services\ClientLedgerService;
use App\Modules\Finance\Services\ClientStatementExcelExportService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ClientLedgerController extends Controller
{
    use ApiResponseTrait;

    protected ClientLedgerService $clientLedgerService;

    public function __construct(ClientLedgerService $clientLedgerService)
    {
        $this->clientLedgerService = $clientLedgerService;
    }

    /**
     * كشف حساب مالي تفصيلي لعميل محدد (LTV، عقود دورية، مشاريع، سجل الدفعات)
     */
    public function statement(int $clientId): JsonResponse
    {
        $ledger = $this->clientLedgerService->getClientLedger($clientId);

        return $this->successResponse([
            'statement_number' => $ledger['statement_number'],
            'issue_date' => $ledger['issue_date'],
            'company' => $ledger['company'],
            'total_paid_in_words' => $ledger['total_paid_in_words'],
            'client' => $ledger['client'],
            'metrics' => $ledger['metrics'],
            'projects_breakdown' => $ledger['projects_breakdown'],
            'transactions' => FinancialTransactionResource::collection($ledger['transactions']),
        ], 'تم جلب كشف الحساب المالي للعميل بنجاح');
    }

    /**
     * تصدير كشف الحساب المالي الرسمي للعميل إلى ملف Excel فاخر ومعتمد
     */
    public function exportExcel(Request $request, int $clientId, ClientStatementExcelExportService $excelService): StreamedResponse
    {
        $filters = $request->only(['project_id', 'revenue_nature', 'status', 'start_date', 'end_date']);

        return $excelService->export($clientId, $filters);
    }

    /**
     * ملخص مالي مجمع لكافة العملاء وترتيبهم حسب إجمالي المدفوعات (LTV)
     */
    public function summary(): JsonResponse
    {
        $summary = $this->clientLedgerService->getAllClientsFinancialSummary();

        return $this->successResponse($summary, 'تم جلب التقرير المالي العام للعملاء بنجاح');
    }

    /**
     * التحقق مما إذا كان العميل قد سدد إيراد العقد الشهري المستمر (Retainer) لشهر محدد
     */
    public function checkRetainer(Request $request, int $clientId): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'transaction_id' => ['nullable', 'integer'],
        ]);

        $month = $request->input('month', now()->format('Y-m'));
        $ignoreId = $request->input('transaction_id') ? (int) $request->input('transaction_id') : null;

        $result = $this->clientLedgerService->checkClientRetainerStatus($clientId, $month, $ignoreId);

        return $this->successResponse($result, 'تم فحص حالة سداد العقد الشهري للعميل بنجاح');
    }

    /**
     * إرجاع بيانات سند قبض معتمد لإيراد عميل برقم المعاملة
     */
    public function receipt(int $transactionId): JsonResponse
    {
        $receipt = $this->clientLedgerService->getReceiptByTransactionId($transactionId);

        return $this->successResponse($receipt, 'تم استخراج بيانات سند القبض المعتمد للعميل بنجاح');
    }
}
