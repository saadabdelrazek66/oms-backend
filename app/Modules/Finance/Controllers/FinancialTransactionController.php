<?php

namespace App\Modules\Finance\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialTransaction;
use App\Modules\Finance\Requests\FilterTransactionRequest;
use App\Modules\Finance\Requests\StoreTransactionRequest;
use App\Modules\Finance\Requests\UpdateTransactionRequest;
use App\Modules\Finance\Requests\VoidTransactionRequest;
use App\Modules\Finance\Resources\FinancialTransactionResource;
use App\Modules\Finance\Services\TransactionService;
use App\Traits\ApiResponseTrait;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        $query = FinancialTransaction::with([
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
        ])
            ->latest('transaction_date')
            ->latest('id');

        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->input('category_id'));
        }

        if ($request->filled('account_id')) {
            $query->where('account_id', $request->input('account_id'));
        }

        if ($request->filled('status')) {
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

        if ($request->filled('search')) {
            $search = trim($request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('transaction_number', 'like', "%{$search}%")
                  ->orWhere('reference_number', 'like', "%{$search}%")
                  ->orWhere('beneficiary_name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // حساب الإحصائيات التراكمية الخاصة بالفلاتر النشطة (لكامل نتائج الفلترة وليس الصفحة فقط)
        $summaryQuery = clone $query;
        $summaryQuery->getQuery()->orders = null;

        $stats = $summaryQuery->selectRaw("
            COALESCE(SUM(CASE WHEN type = 'income' AND status = 'completed' THEN amount ELSE 0 END), 0) as total_income,
            COALESCE(SUM(CASE WHEN type = 'expense' AND status = 'completed' THEN amount ELSE 0 END), 0) as total_expense,
            COUNT(CASE WHEN status = 'completed' THEN 1 END) as completed_count,
            COUNT(*) as total_count
        ")->first();

        $selectedAccountName = null;
        if ($request->filled('account_id')) {
            $acc = FinancialAccount::find($request->input('account_id'), ['id', 'name', 'current_balance']);
            $liquidity = $acc ? (string) $acc->current_balance : '0.00';
            $selectedAccountName = $acc ? $acc->name : null;
        } else {
            $liquidity = (string) FinancialAccount::where('is_active', true)->sum('current_balance');
        }

        $perPage = min((int) $request->input('per_page', 25), 100);
        $transactions = $query->paginate($perPage, [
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
            'voided_at',
            'void_reason',
            'created_by',
            'voided_by',
            'created_at',
            'updated_at',
        ]);

        $responseData = FinancialTransactionResource::collection($transactions)->response()->getData(true);
        $responseData['summary'] = [
            'total_income' => (string) $stats->total_income,
            'total_expense' => (string) $stats->total_expense,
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
