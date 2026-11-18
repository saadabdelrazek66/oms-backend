<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Resources\FinancialTransactionResource;
use App\Modules\Finance\Services\ClientLedgerService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
            'client' => $ledger['client'],
            'metrics' => $ledger['metrics'],
            'projects_breakdown' => $ledger['projects_breakdown'],
            'transactions' => FinancialTransactionResource::collection($ledger['transactions']),
        ], 'تم جلب كشف الحساب المالي للعميل بنجاح');
    }

    /**
     * ملخص مالي مجمع لكافة العملاء وترتيبهم حسب إجمالي المدفوعات (LTV)
     */
    public function summary(): JsonResponse
    {
        $summary = $this->clientLedgerService->getAllClientsFinancialSummary();

        return $this->successResponse($summary, 'تم جلب التقرير المالي العام للعملاء بنجاح');
    }
}
