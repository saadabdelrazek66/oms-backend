<?php

namespace App\Modules\Finance\Services;

use App\Enums\WorkType;
use App\Models\Task;
use App\Models\User;
use App\Modules\Finance\Contracts\CompensationStrategyInterface;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialTransaction;
use App\Modules\QuickTasks\Models\QuickTask;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TaskCompensationService implements CompensationStrategyInterface
{
    /**
     * كشف شامل لجميع الموظفين الفريلانسرز بنظام العمل بالتاسك
     */
    public function getFreelancersSheet(): array
    {
        $users = User::where('work_type', WorkType::PER_TASK)
            ->orderBy('name', 'asc')
            ->get();

        $sheet = [];
        $totalUnpaidAmount = '0.00';
        $totalUnpaidTasksCount = 0;
        $totalPaidAmount = '0.00';
        $totalFreelancersCount = $users->count();

        if ($users->isEmpty()) {
            return [
                'freelancers' => [],
                'summary' => [
                    'total_freelancers' => 0,
                    'total_unpaid_tasks' => 0,
                    'total_unpaid_amount' => '0.00',
                    'total_paid_amount' => '0.00',
                ],
            ];
        }

        $userIds = $users->pluck('id')->all();

        // 1. مهام المشاريع المكتملة وغير المسددة لجميع الفريلانسرز دفعة واحدة (No N+1)
        $unpaidProjectTasks = Task::whereIn('assigned_to', $userIds)
            ->where('status', 'completed')
            ->where('settlement_status', 'unpaid')
            ->get(['id', 'assigned_to', 'task_cost'])
            ->groupBy('assigned_to');

        // 2. المهام السريعة المكتملة وغير المسددة لجميع الفريلانسرز دفعة واحدة (No N+1)
        $unpaidQuickTasks = QuickTask::whereIn('assigned_to', $userIds)
            ->where('status', 'completed')
            ->where('settlement_status', 'unpaid')
            ->get(['id', 'assigned_to', 'task_cost'])
            ->groupBy('assigned_to');

        // 3. إجمالي ما تم صرفه تاريخياً مجمعاً لكل موظف دفعة واحدة
        $paidProjectTasksAgg = Task::whereIn('assigned_to', $userIds)
            ->where('settlement_status', 'paid')
            ->groupBy('assigned_to')
            ->selectRaw('assigned_to, count(*) as count, coalesce(sum(task_cost), 0) as total')
            ->get()
            ->keyBy('assigned_to');

        $paidQuickTasksAgg = QuickTask::whereIn('assigned_to', $userIds)
            ->where('settlement_status', 'paid')
            ->groupBy('assigned_to')
            ->selectRaw('assigned_to, count(*) as count, coalesce(sum(task_cost), 0) as total')
            ->get()
            ->keyBy('assigned_to');

        // 4. المهام الجاري تنفيذها ولم تكتمل بعد مجمعة دفعة واحدة
        $activeProjectTasksAgg = Task::whereIn('assigned_to', $userIds)
            ->where('status', '!=', 'completed')
            ->where('settlement_status', 'unpaid')
            ->groupBy('assigned_to')
            ->selectRaw('assigned_to, count(*) as count')
            ->get()
            ->keyBy('assigned_to');

        $activeQuickTasksAgg = QuickTask::whereIn('assigned_to', $userIds)
            ->where('status', '!=', 'completed')
            ->where('settlement_status', 'unpaid')
            ->groupBy('assigned_to')
            ->selectRaw('assigned_to, count(*) as count')
            ->get()
            ->keyBy('assigned_to');

        foreach ($users as $u) {
            $userUnpaidPT = $unpaidProjectTasks->get($u->id, collect());
            $userUnpaidQT = $unpaidQuickTasks->get($u->id, collect());

            $pendingCount = $userUnpaidPT->count() + $userUnpaidQT->count();
            
            $pendingAmount = '0.00';
            foreach ($userUnpaidPT as $pt) {
                $cost = (string) ($pt->task_cost ?? $u->default_task_rate ?? '0.00');
                $pendingAmount = bcadd($pendingAmount, $cost, 2);
            }
            foreach ($userUnpaidQT as $qt) {
                $cost = (string) ($qt->task_cost ?? $u->default_task_rate ?? '0.00');
                $pendingAmount = bcadd($pendingAmount, $cost, 2);
            }

            $paidPTCount = (int) ($paidProjectTasksAgg->get($u->id)?->count ?? 0);
            $paidPTTotal = (string) ($paidProjectTasksAgg->get($u->id)?->total ?? '0.00');
            $paidQTCount = (int) ($paidQuickTasksAgg->get($u->id)?->count ?? 0);
            $paidQTTotal = (string) ($paidQuickTasksAgg->get($u->id)?->total ?? '0.00');

            $paidCount = $paidPTCount + $paidQTCount;
            $paidAmount = bcadd($paidPTTotal, $paidQTTotal, 2);

            $activeProjectTasks = (int) ($activeProjectTasksAgg->get($u->id)?->count ?? 0);
            $activeQuickTasks = (int) ($activeQuickTasksAgg->get($u->id)?->count ?? 0);
            $activeTasksCount = $activeProjectTasks + $activeQuickTasks;

            $totalUnpaidAmount = bcadd($totalUnpaidAmount, $pendingAmount, 2);
            $totalUnpaidTasksCount += $pendingCount;
            $totalPaidAmount = bcadd($totalPaidAmount, $paidAmount, 2);

            $sheet[] = [
                'id' => $u->id,
                'user_id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'job_title' => $u->job_title,
                'default_task_rate' => $u->default_task_rate ? (string) $u->default_task_rate : '0.00',
                'pending_tasks_count' => $pendingCount,
                'pending_amount' => $pendingAmount,
                'active_tasks_count' => $activeTasksCount,
                'paid_tasks_count' => $paidCount,
                'total_paid_amount' => $paidAmount,
                'has_unpaid_tasks' => ($pendingCount + $activeTasksCount) > 0,
            ];
        }

        return [
            'freelancers' => $sheet,
            'summary' => [
                'total_freelancers' => $totalFreelancersCount,
                'total_unpaid_tasks' => $totalUnpaidTasksCount,
                'total_unpaid_amount' => $totalUnpaidAmount,
                'total_paid_amount' => $totalPaidAmount,
            ],
        ];
    }

    /**
     * جلب تفاصيل جميع المهام غير المسددة لموظف معين (المكتملة والجارية)
     */
    public function getUnsettledTasks(int $userId): array
    {
        $user = User::findOrFail($userId);
        $defaultRate = $user->default_task_rate ? (string) $user->default_task_rate : '0.00';

        // 1. مهام المشاريع غير المسددة
        $projectTasks = Task::with('project:id,name')
            ->where('assigned_to', $userId)
            ->where('settlement_status', 'unpaid')
            ->orderByRaw("CASE WHEN status = 'completed' THEN 0 ELSE 1 END")
            ->orderBy('updated_at', 'desc')
            ->get();

        // 2. المهام السريعة غير المسددة
        $quickTasks = QuickTask::where('assigned_to', $userId)
            ->where('settlement_status', 'unpaid')
            ->orderByRaw("CASE WHEN status = 'completed' THEN 0 ELSE 1 END")
            ->orderBy('updated_at', 'desc')
            ->get();

        $items = [];

        foreach ($projectTasks as $pt) {
            $cost = $pt->task_cost !== null ? (string) $pt->task_cost : $defaultRate;
            $items[] = [
                'key' => "task_{$pt->id}",
                'raw_id' => $pt->id,
                'source' => 'project_task',
                'source_label' => 'مهمة مشروع',
                'title' => $pt->title,
                'project_name' => $pt->project?->name ?? 'مشروع عام',
                'status' => $pt->status,
                'status_label' => match($pt->status) {
                    'completed' => 'مكتملة ✅',
                    'in_review' => 'للمراجعة 👀',
                    'in_progress' => 'جاري العمل ⏳',
                    'todo' => 'قيد الانتظار 📝',
                    default => $pt->status,
                },
                'is_completed' => $pt->status === 'completed',
                'completed_at' => $pt->updated_at ? $pt->updated_at->format('Y-m-d H:i') : null,
                'cost' => $cost,
            ];
        }

        foreach ($quickTasks as $qt) {
            $cost = $qt->task_cost !== null ? (string) $qt->task_cost : $defaultRate;
            $items[] = [
                'key' => "quick_task_{$qt->id}",
                'raw_id' => $qt->id,
                'source' => 'quick_task',
                'source_label' => 'مهمة سريعة ⚡',
                'title' => $qt->title,
                'project_name' => 'المهام السريعة والمباشرة',
                'status' => $qt->status,
                'status_label' => match($qt->status) {
                    'completed' => 'مكتملة ✅',
                    'in_review' => 'للمراجعة 👀',
                    'in_progress' => 'جاري العمل ⏳',
                    'pending' => 'قيد الانتظار 📝',
                    default => $qt->status,
                },
                'is_completed' => $qt->status === 'completed',
                'completed_at' => $qt->updated_at ? $qt->updated_at->format('Y-m-d H:i') : null,
                'cost' => $cost,
            ];
        }

        return [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'default_task_rate' => $defaultRate,
            ],
            'items' => $items,
            'total_items_count' => count($items),
        ];
    }

    /**
     * تنفيذ تسوية وصرف مستحقات المهام المحددة (سواء مهمة واحدة أول بأول أو دفعة مهام)
     */
    public function settleTasks(int $userId, array $itemKeys, array $payoutData, User $creator): array
    {
        if (empty($itemKeys)) {
            throw ValidationException::withMessages([
                'items' => ['يرجى تحديد مهمة واحدة على الأقل لإتمام عملية الصرف والتسوية.'],
            ]);
        }

        return DB::transaction(function () use ($userId, $itemKeys, $payoutData, $creator) {
            $user = User::where('id', $userId)->lockForUpdate()->firstOrFail();

            $projectTaskIds = [];
            $quickTaskIds = [];

            foreach ($itemKeys as $key) {
                if (str_starts_with($key, 'task_')) {
                    $projectTaskIds[] = (int) str_replace('task_', '', $key);
                } elseif (str_starts_with($key, 'quick_task_')) {
                    $quickTaskIds[] = (int) str_replace('quick_task_', '', $key);
                }
            }

            // قفل وفحص المهام المطلوبة
            $pTasks = Task::with('project:id,name')->whereIn('id', $projectTaskIds)->lockForUpdate()->get();
            $qTasks = QuickTask::whereIn('id', $quickTaskIds)->lockForUpdate()->get();

            // فحص الازدواجية والتأكد من أنها غير مسددة وتخص هذا الموظف
            foreach ($pTasks as $pt) {
                if ((int)$pt->assigned_to !== $userId) {
                    throw ValidationException::withMessages(['items' => ["المهمة [{$pt->title}] لا تخص هذا الموظف."]]);
                }
                if ($pt->settlement_status === 'paid') {
                    throw ValidationException::withMessages(['items' => ["المهمة [{$pt->title}] تم تسديدها مسبقاً! يمنع النظام صرف المهمة مرتين."]]);
                }
                if ($pt->status !== 'completed') {
                    throw ValidationException::withMessages(['items' => ["المهمة [{$pt->title}] غير مكتملة بعد، لا يمكن صرف مهام غير مكتملة."]]);
                }
            }

            foreach ($qTasks as $qt) {
                if ((int)$qt->assigned_to !== $userId) {
                    throw ValidationException::withMessages(['items' => ["المهمة السريعة [{$qt->title}] لا تخص هذا الموظف."]]);
                }
                if ($qt->settlement_status === 'paid') {
                    throw ValidationException::withMessages(['items' => ["المهمة السريعة [{$qt->title}] تم تسديدها مسبقاً!"]]);
                }
                if ($qt->status !== 'completed') {
                    throw ValidationException::withMessages(['items' => ["المهمة السريعة [{$qt->title}] غير مكتملة بعد."]]);
                }
            }

            // احتساب المبلغ الإجمالي
            $defaultRate = $user->default_task_rate ? (string) $user->default_task_rate : '0.00';
            $totalAmount = '0.00';
            $tasksMetadata = [];

            foreach ($pTasks as $pt) {
                $cost = $pt->task_cost !== null ? (string) $pt->task_cost : $defaultRate;
                $totalAmount = bcadd($totalAmount, $cost, 2);
                $tasksMetadata[] = [
                    'id' => $pt->id,
                    'type' => 'project_task',
                    'title' => $pt->title,
                    'project_name' => $pt->project?->name ?? 'مشروع عام',
                    'cost' => $cost,
                ];
            }

            foreach ($qTasks as $qt) {
                $cost = $qt->task_cost !== null ? (string) $qt->task_cost : $defaultRate;
                $totalAmount = bcadd($totalAmount, $cost, 2);
                $tasksMetadata[] = [
                    'id' => $qt->id,
                    'type' => 'quick_task',
                    'title' => $qt->title,
                    'project_name' => 'المهام السريعة والمباشرة',
                    'cost' => $cost,
                ];
            }

            if (bccomp($totalAmount, '0.00', 2) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['إجمالي قيمة المهام المحددة صفر، يرجى تحديد سعر للمهام المراد صرفها.'],
                ]);
            }

            // استخراج تصنيف أتعاب المهام
            $category = FinancialCategory::where('slug', 'freelancer_tasks')->first();
            $categoryId = $category ? $category->id : FinancialCategory::where('slug', 'salaries')->value('id');

            // تجهيز بيانات المعاملة المالية
            $trxData = [
                'type' => TransactionType::EXPENSE->value,
                'category_id' => $categoryId,
                'account_id' => $payoutData['account_id'],
                'amount' => $totalAmount,
                'payment_method' => $payoutData['payment_method'] ?? null,
                'reference_number' => $payoutData['reference_number'] ?? null,
                'transaction_date' => $payoutData['transaction_date'] ?? date('Y-m-d'),
                'entity_type' => User::class,
                'entity_id' => $userId,
                'beneficiary_name' => $user->name,
                'description' => "تسوية وصرف مستحقات عدد (" . count($itemKeys) . ") مهمة منجزة للموظف {$user->name}",
                'metadata' => [
                    'settlement_type' => 'per_task_batch',
                    'task_count' => count($itemKeys),
                    'tasks' => $tasksMetadata,
                ],
            ];

            // إنشاء المعاملة المالية رسمياً عبر TransactionService لضمان كفاية الرصيد وتحديث الخزينة
            $transactionService = app(TransactionService::class);
            $transaction = $transactionService->createTransaction($trxData, null, $creator);

            // تحديث حالة المهام إلى مسددة وتوثيق رقم المعاملة وتاريخ الصرف
            if (!empty($projectTaskIds)) {
                Task::whereIn('id', $projectTaskIds)->update([
                    'settlement_status' => 'paid',
                    'settled_at' => now(),
                    'financial_transaction_id' => $transaction->id,
                ]);
            }

            if (!empty($quickTaskIds)) {
                QuickTask::whereIn('id', $quickTaskIds)->update([
                    'settlement_status' => 'paid',
                    'settled_at' => now(),
                    'financial_transaction_id' => $transaction->id,
                ]);
            }

            return [
                'transaction' => $transaction,
                'settled_tasks_count' => count($itemKeys),
                'total_amount' => $totalAmount,
                'message' => "تم صرف مستحقات عدد (" . count($itemKeys) . ") مهمة بنجاح بمبلغ {$totalAmount} ج.م",
            ];
        });
    }

    /**
     * تجهيز بيانات سند صرف المهام الرسمي للطباعة والمشاركة
     */
    public function formatTaskVoucher(FinancialTransaction $transaction): array
    {
        $transaction->loadMissing(['account', 'creator']);
        $metadata = $transaction->metadata ?? [];
        $tasksList = $metadata['tasks'] ?? [];

        $user = $transaction->entity_id ? User::find($transaction->entity_id) : null;
        $amount = (string) $transaction->amount;
        $currency = $transaction->currency ?: 'EGP';
        $amountInWords = class_exists(\App\Modules\Finance\Helpers\TafqeetHelper::class)
            ? \App\Modules\Finance\Helpers\TafqeetHelper::inWords($amount, $currency)
            : ($amount . ' ' . $currency);

        $paymentMethodLabel = $transaction->payment_method ? (
            method_exists($transaction->payment_method, 'labelAr') ? $transaction->payment_method->labelAr() : (is_string($transaction->payment_method) ? $transaction->payment_method : 'تحويل مالي')
        ) : 'تحويل بنكي / إلكتروني';

        return [
            'voucher_type' => 'task_settlement',
            'voucher_title' => 'سند صرف مستحقات مهام معتمدة',
            'voucher_title_en' => 'FREELANCER TASK SETTLEMENT VOUCHER',
            'voucher_number' => $transaction->transaction_number,
            'transaction_id' => $transaction->id,
            'transaction_number' => $transaction->transaction_number,
            'issue_date' => date('Y-m-d H:i'),
            'transaction_date' => date('Y-m-d', strtotime($transaction->transaction_date)),
            'beneficiary_name' => $transaction->beneficiary_name ?: ($user?->name ?? 'المستقل المستفيد'),
            'user_id' => $transaction->entity_id,
            'company' => [
                'name' => 'شركة أكتوميديا للخدمات الرقمية والتسويق',
                'name_en' => 'OctoMedia Digital Solutions & Marketing L.L.C',
                'tax_number' => '724-819-350',
                'commercial_reg' => '194820',
                'address' => 'مصر، الدقي، الجيزة',
                'contact_email' => 'finance@octomedia.digital',
                'phone' => '+20 101 189 1766',
            ],
            'employee' => [
                'id' => $user?->id,
                'name' => $user?->name ?: $transaction->beneficiary_name,
                'email' => $user?->email,
                'phone' => $user?->phone,
                'job_title' => $user?->job_title ?: 'مصمم / فريلانسر معتمد',
                'role_label' => 'فريلانسر (نظام بالتاسك)',
                'work_type' => 'per_task',
                'default_task_rate' => $user?->default_task_rate ? (string) $user->default_task_rate : null,
            ],
            'financials' => [
                'amount' => $amount,
                'amount_formatted' => number_format((float) $amount, 2),
                'currency' => $currency,
                'currency_symbol' => $currency === 'EGP' ? 'ج.م' : $currency,
                'amount_in_words' => $amountInWords,
                'payment_method' => $paymentMethodLabel,
                'account_name' => $transaction->account?->name ?? 'الخزينة المعتمدة',
                'reference_number' => $transaction->reference_number,
                'notes' => $transaction->description,
            ],
            'audit' => [
                'created_by' => $transaction->creator ? $transaction->creator->name : 'النظام المالي الآلي',
                'created_at' => $transaction->created_at?->format('Y-m-d H:i'),
                'security_hash' => strtoupper(substr(hash('sha256', "TASK-PAYOUT-{$transaction->id}-{$transaction->transaction_number}-{$amount}"), 0, 16)),
            ],
            'task_count' => count($tasksList),
            'tasks' => $tasksList,
            // flat keys for backwards compatibility
            'amount' => $amount,
            'currency' => $currency,
            'payment_method' => $paymentMethodLabel,
            'account_name' => $transaction->account?->name ?? 'الخزينة المعتمدة',
            'reference_number' => $transaction->reference_number,
            'notes' => $transaction->description,
        ];
    }

    // دوال الواجهة البرمجية (Strategy Pattern implementation)
    public function calculateDueAmount(User $user, array $params = []): array
    {
        $res = $this->getUnsettledTasks($user->id);
        $total = '0.00';
        foreach ($res['items'] as $it) {
            $total = bcadd($total, (string) $it['cost'], 2);
        }
        return [
            'total_due' => $total,
            'count' => count($res['items']),
        ];
    }

    public function getUnsettledItems(User $user, array $params = []): Collection|array
    {
        return $this->getUnsettledTasks($user->id)['items'];
    }

    public function processPayout(User $user, array $payoutData, int $creatorId): FinancialTransaction
    {
        $creator = User::findOrFail($creatorId);
        $keys = $payoutData['item_keys'] ?? [];
        $res = $this->settleTasks($user->id, $keys, $payoutData, $creator);
        return $res['transaction'];
    }
}

