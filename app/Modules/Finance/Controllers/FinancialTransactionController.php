<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialExpenseAllocation;
use App\Modules\Finance\Models\FinancialTransaction;
use App\Modules\Finance\Requests\FilterTransactionRequest;
use App\Modules\Finance\Requests\StoreTransactionRequest;
use App\Modules\Finance\Requests\UpdateTransactionRequest;
use App\Modules\Finance\Requests\VoidTransactionRequest;
use App\Modules\Finance\Resources\FinancialTransactionResource;
use App\Modules\Finance\Services\ExpenseAmortizationService;
use App\Modules\Finance\Services\TransactionService;
use App\Traits\ApiResponseTrait;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class FinancialTransactionController extends Controller
{
    use ApiResponseTrait;

    protected TransactionService $transactionService;

    public function __construct(TransactionService $transactionService)
    {
        $this->transactionService = $transactionService;
    }

    /**
     * عرض قائمة المعاملات المالية مع الفلاتر والبحث
     */
    public function index(FilterTransactionRequest $request): JsonResponse
    {
        $selectColumns = [
            'id',
            'transaction_number',
            'account_id',
            'category_id',
            'type',
            'amount',
            'currency',
            'amount_in_base_currency',
            'payment_method',
            'transaction_date',
            'status',
            'reference_number',
            'description',
            'attachment_path',
            'entity_type',
            'entity_id',
            'beneficiary_name',
            'revenue_nature',
            'salary_month',
            'expense_cycle',
            'allocation_months',
            'allocation_start_month',
            'voided_at',
            'void_reason',
            'created_by',
            'voided_by',
            'created_at',
            'updated_at',
        ];

        $query = FinancialTransaction::with($this->lightIndexRelations())
            ->latest('transaction_date')
            ->latest('id');

        $this->applyNonDateFilters($query, $request);

        if ($request->filled('start_date')) {
            $query->whereDate('transaction_date', '>=', $request->input('start_date'));
        }

        if ($request->filled('end_date')) {
            $query->whereDate('transaction_date', '<=', $request->input('end_date'));
        }

        if ($request->filled('min_amount')) {
            $query->where('amount', '>=', $request->input('min_amount'));
        }

        if ($request->filled('max_amount')) {
            $query->where('amount', '<=', $request->input('max_amount'));
        }

        // حساب الإحصائيات التراكمية النقدية (لكامل نتائج الفلترة الفعلية)
        $summaryQuery = clone $query;
        $summaryQuery->getQuery()->orders = null;

        $stats = $summaryQuery->selectRaw("
            COALESCE(SUM(CASE WHEN type = 'income' AND status = 'completed' THEN amount ELSE 0 END), 0) as total_income,
            COALESCE(SUM(CASE WHEN type = 'expense' AND status = 'completed' THEN amount ELSE 0 END), 0) as total_expense,
            COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_count,
            COUNT(*) as total_count
        ")->first();

        [$liquidity, $selectedAccountName] = $this->resolveLiquiditySummary($request);
        $perPage = min((int) $request->input('per_page', 25), 100);

        $useDistributedView = ($request->filled('start_date') || $request->filled('end_date'))
            && $request->input('view_mode', 'distributed') !== 'cash';

        if (!$useDistributedView) {
            $transactions = $query->paginate($perPage, $selectColumns);
            $responseData = FinancialTransactionResource::collection($transactions)->response()->getData(true);
            $responseData['summary'] = [
                'total_income' => (string) $stats->total_income,
                'total_expense' => (string) $stats->total_expense,
                'total_cash_expense' => (string) $stats->total_expense,
                'net_profit' => bcsub((string) $stats->total_income, (string) $stats->total_expense, 2),
                'net_flow' => bcsub((string) $stats->total_income, (string) $stats->total_expense, 2),
                'liquidity' => $liquidity,
                'selected_account_name' => $selectedAccountName,
                'completed_count' => (int) $stats->completed_count,
                'total_count' => (int) $stats->total_count,
            ];

            return $this->successResponse(
                $responseData,
                'تم جلب المعاملات المالية بنجاح'
            );
        }

        // وضع التوزيع الشهري: تجميع الإحصائيات والـ Pagination على مستوى قاعدة البيانات (تجنب سحب كل السجلات في الذاكرة)
        $regBase = (clone $query)
            ->setEagerLoads([])
            ->where(function (Builder $q) {
                $q->where('type', '!=', TransactionType::EXPENSE->value)
                    ->orWhereNull('allocation_months')
                    ->orWhere('allocation_months', '<=', 1)
                    ->orWhere('status', TransactionStatus::VOIDED->value);
            });
        $regBase->getQuery()->orders = null;

        $regAgg = (clone $regBase)->selectRaw("
            COALESCE(SUM(CASE WHEN type = 'income' AND status = 'completed' THEN amount ELSE 0 END), 0) as total_income,
            COALESCE(SUM(CASE WHEN type = 'expense' AND status = 'completed' THEN amount ELSE 0 END), 0) as total_expense,
            COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_count,
            COUNT(*) as total_count
        ")->first();

        $canIncludeInstallments = (!$request->filled('type') || $request->input('type') === TransactionType::EXPENSE->value)
            && (!$request->filled('status') || $request->input('status') !== TransactionStatus::VOIDED->value)
            && !$request->filled('revenue_nature')
            && !$request->filled('salary_month');

        $allocBase = null;
        $allocIncome = '0.00';
        $allocExpense = '0.00';
        $allocCompletedCount = 0;
        $allocTotalCount = 0;

        if ($canIncludeInstallments) {
            $allocBase = FinancialExpenseAllocation::query();

            if ($request->filled('status')) {
                $allocBase->where('status', $request->input('status'));
            } else {
                $allocBase->where('status', '!=', TransactionStatus::VOIDED->value);
            }

            if ($request->filled('start_date')) {
                $allocBase->whereDate('installment_date', '>=', $request->input('start_date'));
            }
            if ($request->filled('end_date')) {
                $allocBase->whereDate('installment_date', '<=', $request->input('end_date'));
            }
            if ($request->filled('min_amount')) {
                $allocBase->where('allocated_amount', '>=', $request->input('min_amount'));
            }
            if ($request->filled('max_amount')) {
                $allocBase->where('allocated_amount', '<=', $request->input('max_amount'));
            }

            $allocBase->whereHas('transaction', function (Builder $tq) use ($request) {
                $tq->where('type', TransactionType::EXPENSE->value)
                    ->where('allocation_months', '>', 1)
                    ->where('status', '!=', TransactionStatus::VOIDED->value);
                $this->applyNonDateFilters($tq, $request, ['type', 'status']);
            });

            $allocAgg = (clone $allocBase)->selectRaw("
                COALESCE(SUM(CASE WHEN status = 'completed' THEN allocated_amount ELSE 0 END), 0) as total_expense,
                COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_count,
                COUNT(*) as total_count
            ")->first();

            $allocExpense = bcadd((string) ($allocAgg->total_expense ?? '0'), '0', 2);
            $allocCompletedCount = (int) ($allocAgg->completed_count ?? 0);
            $allocTotalCount = (int) ($allocAgg->total_count ?? 0);
        }

        $totalIncome = bcadd((string) ($regAgg->total_income ?? '0'), $allocIncome, 2);
        $totalExpense = bcadd((string) ($regAgg->total_expense ?? '0'), $allocExpense, 2);
        $completedCount = (int) ($regAgg->completed_count ?? 0) + $allocCompletedCount;
        $totalCount = (int) ($regAgg->total_count ?? 0) + $allocTotalCount;

        $unionReg = (clone $regBase)
            ->toBase()
            ->selectRaw("'regular' as row_kind, financial_transactions.id as source_id, DATE(financial_transactions.transaction_date) as sort_date, financial_transactions.id as tx_id");

        if ($canIncludeInstallments && $allocBase !== null) {
            $unionAlloc = (clone $allocBase)
                ->toBase()
                ->selectRaw("'alloc' as row_kind, financial_expense_allocations.id as source_id, DATE(financial_expense_allocations.installment_date) as sort_date, financial_expense_allocations.transaction_id as tx_id");
            $combined = $unionReg->unionAll($unionAlloc);
        } else {
            $combined = $unionReg;
        }

        $currentPage = max(1, (int) $request->input('page', 1));
        $pageKeys = DB::query()
            ->fromSub($combined, 'ledger_rows')
            ->orderByDesc('sort_date')
            ->orderByDesc('tx_id')
            ->forPage($currentPage, $perPage)
            ->get();

        $regIds = $pageKeys->where('row_kind', 'regular')->pluck('source_id')->map(fn ($v) => (int) $v)->all();
        $allocIds = $pageKeys->where('row_kind', 'alloc')->pluck('source_id')->map(fn ($v) => (int) $v)->all();

        $hydratedRegs = !empty($regIds)
            ? FinancialTransaction::with($this->lightIndexRelations())
                ->whereIn('id', $regIds)
                ->get($selectColumns)
                ->keyBy('id')
            : collect();

        $hydratedAllocs = !empty($allocIds)
            ? FinancialExpenseAllocation::with([
                    'transaction' => fn ($tq) => $tq->select($selectColumns)->with($this->lightIndexRelations()),
                ])
                ->whereIn('id', $allocIds)
                ->get()
                ->keyBy('id')
            : collect();

        $amortizationService = !empty($allocIds) ? app(ExpenseAmortizationService::class) : null;
        $pageItems = collect();
        foreach ($pageKeys as $rowMeta) {
            if ($rowMeta->row_kind === 'regular') {
                if ($tx = $hydratedRegs->get((int) $rowMeta->source_id)) {
                    $pageItems->push($tx);
                }
            } elseif ($rowMeta->row_kind === 'alloc') {
                $alloc = $hydratedAllocs->get((int) $rowMeta->source_id);
                if ($alloc && $alloc->transaction !== null && $amortizationService) {
                    $pageItems->push($amortizationService->projectAllocationAsTransaction($alloc));
                }
            }
        }

        $paginator = new LengthAwarePaginator(
            $pageItems->values(),
            $totalCount,
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        $responseData = FinancialTransactionResource::collection($paginator)->response()->getData(true);
        $responseData['summary'] = [
            'total_income' => $totalIncome,
            'total_expense' => $totalExpense,
            'total_cash_expense' => (string) $stats->total_expense,
            'net_profit' => bcsub($totalIncome, $totalExpense, 2),
            'net_flow' => bcsub($totalIncome, (string) $stats->total_expense, 2),
            'liquidity' => $liquidity,
            'selected_account_name' => $selectedAccountName,
            'completed_count' => $completedCount,
            'total_count' => $totalCount,
        ];

        return $this->successResponse(
            $responseData,
            'تم جلب المعاملات المالية بنجاح'
        );
    }

    private function lightIndexRelations(): array
    {
        return [
            'account:id,name,type,currency',
            'category:id,name,slug,type,icon,color',
            'entity' => function (MorphTo $morphTo) {
                $morphTo->constrain([
                    User::class => fn ($q) => $q->select(['id', 'name', 'email', 'phone']),
                    Client::class => fn ($q) => $q->select(['id', 'name']),
                ]);
            },
            'creator:id,name',
            'voidedBy:id,name',
        ];
    }

    private function applyNonDateFilters(Builder $query, FilterTransactionRequest $request, array $skip = []): void
    {
        if (!in_array('type', $skip, true) && $request->filled('type')) {
            $query->where('type', $request->input('type'));
        }
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->input('category_id'));
        }
        if ($request->filled('account_id')) {
            $query->where('account_id', $request->input('account_id'));
        }
        if (!in_array('status', $skip, true) && $request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->input('payment_method'));
        }
        if ($request->filled('revenue_nature')) {
            $query->where('revenue_nature', $request->input('revenue_nature'));
        }
        if ($request->filled('salary_month')) {
            $query->where('salary_month', $request->input('salary_month'));
        }
        if ($request->filled('entity_type')) {
            $query->where('entity_type', $request->input('entity_type'));
        }
        if ($request->filled('entity_id')) {
            $query->where('entity_id', $request->input('entity_id'));
        }
        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('transaction_number', 'like', "%{$search}%")
                  ->orWhere('reference_number', 'like', "%{$search}%")
                  ->orWhere('beneficiary_name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function resolveLiquiditySummary(FilterTransactionRequest $request): array
    {
        if ($request->filled('account_id')) {
            $acc = FinancialAccount::find($request->input('account_id'), ['id', 'name', 'current_balance']);
            return [
                $acc ? (string) $acc->current_balance : '0.00',
                $acc ? $acc->name : null,
            ];
        }

        return [
            (string) FinancialAccount::where('is_active', true)->sum('current_balance'),
            null,
        ];
    }

    /**
     * تسجيل معاملة مالية جديدة (إيراد أو مصروف)
     */
    public function store(StoreTransactionRequest $request): JsonResponse
    {
        $transaction = $this->transactionService->createTransaction(
            $request->validated(),
            $request->file('attachment'),
            $request->user()
        );

        $transaction->load(['account', 'category', 'entity', 'creator']);

        return $this->successResponse(
            new FinancialTransactionResource($transaction),
            'تم تسجيل المعاملة المالية بنجاح',
            201
        );
    }

    /**
     * عرض تفاصيل معاملة مالية محددة
     */
    public function show(int $id): JsonResponse
    {
        $transaction = FinancialTransaction::with(['account', 'category', 'entity', 'creator', 'voidedBy'])
            ->findOrFail($id);

        return $this->successResponse(
            new FinancialTransactionResource($transaction),
            'تم جلب تفاصيل المعاملة بنجاح'
        );
    }

    /**
     * تعديل بيانات معاملة مالية قائمة
     */
    public function update(UpdateTransactionRequest $request, int $id): JsonResponse
    {
        $transaction = FinancialTransaction::findOrFail($id);

        $updatedTransaction = $this->transactionService->updateTransaction(
            $transaction,
            $request->validated(),
            $request->file('attachment'),
            $request->user()
        );

        $updatedTransaction->load(['account', 'category', 'entity', 'creator', 'voidedBy']);

        return $this->successResponse(
            new FinancialTransactionResource($updatedTransaction),
            'تم تحديث المعاملة المالية بنجاح'
        );
    }

    /**
     * إلغاء معاملة مالية وعكس أثرها المالي على الخزينة
     */
    public function void(VoidTransactionRequest $request, int $id): JsonResponse
    {
        $transaction = FinancialTransaction::findOrFail($id);

        $reason = $request->input('void_reason') ?? $request->input('reason');

        $voidedTransaction = $this->transactionService->voidTransaction(
            $transaction,
            $reason,
            $request->user()
        );

        $voidedTransaction->load(['account', 'category', 'entity', 'creator', 'voidedBy']);

        return $this->successResponse(
            new FinancialTransactionResource($voidedTransaction),
            'تم إلغاء المعاملة المالية وعكس أثرها على الحساب بنجاح'
        );
    }

    /**
     * تنزيل المرفق المالي للمعاملة أو عرضه باسم منظم
     */
    public function downloadAttachment(int $id)
    {
        $transaction = FinancialTransaction::findOrFail($id);

        if (!$transaction->attachment_path || !\Illuminate\Support\Facades\Storage::disk('public')->exists($transaction->attachment_path)) {
            return $this->errorResponse('المرفق المطلوب غير موجود في النظام', 404);
        }

        $extension = pathinfo($transaction->attachment_path, PATHINFO_EXTENSION);
        $cleanNumber = preg_replace('/[^a-zA-Z0-9_-]/', '', $transaction->transaction_number);
        $fileName = "Receipt-{$cleanNumber}." . ($extension ?: 'png');

        $isInline = request()->query('inline') == '1';
        $disposition = $isInline ? 'inline' : 'attachment';

        $headers = [
            'Content-Disposition' => "{$disposition}; filename=\"{$fileName}\"",
            'Cache-Control' => 'no-cache, private',
        ];

        return \Illuminate\Support\Facades\Storage::disk('public')->response($transaction->attachment_path, $fileName, $headers);
    }
}
