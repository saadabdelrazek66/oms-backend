<?php

namespace App\Modules\Subscriptions\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Subscriptions\Enums\BillingCycle;
use App\Modules\Subscriptions\Enums\NotificationChannel;
use App\Modules\Subscriptions\Enums\SubscriptionCategory;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Enums\UrgencyLevel;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Requests\FilterSubscriptionRequest;
use App\Modules\Subscriptions\Requests\RenewSubscriptionRequest;
use App\Modules\Subscriptions\Requests\StoreSubscriptionRequest;
use App\Modules\Subscriptions\Requests\UpdateSubscriptionRequest;
use App\Modules\Subscriptions\Resources\SubscriptionReminderLogResource;
use App\Modules\Subscriptions\Resources\SubscriptionResource;
use App\Modules\Subscriptions\Services\SubscriptionReminderEvaluatorService;
use App\Modules\Subscriptions\Services\SubscriptionService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SubscriptionController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected SubscriptionService $subscriptionService,
        protected SubscriptionReminderEvaluatorService $evaluator
    ) {}

    /**
     * Metadata & eligible recipients for module UI forms and filters.
     */
    public function meta(): JsonResponse
    {
        $users = User::query()
            ->unarchived()
            ->select(['id', 'name', 'email', 'role', 'job_title'])
            ->orderBy('name')
            ->get();

        return $this->successResponse([
            'categories' => SubscriptionCategory::options(),
            'billing_cycles' => BillingCycle::options(),
            'statuses' => SubscriptionStatus::options(),
            'channels' => NotificationChannel::options(),
            'urgency_levels' => UrgencyLevel::options(),
            'supported_currencies' => config('subscriptions.validation.supported_currencies', ['EGP', 'USD', 'SAR', 'AED', 'EUR', 'GBP']),
            'defaults' => config('subscriptions.defaults', []),
            'users' => $users,
        ], 'تم جلب البيانات المرجعية بنجاح.');
    }

    /**
     * Dashboard KPIs and multi-currency recurring cost estimates.
     */
    public function stats(): JsonResponse
    {
        return $this->successResponse(
            $this->subscriptionService->getSummaryStats(),
            'تم جلب إحصائيات الاشتراكات بنجاح.'
        );
    }

    /**
     * Paginated, filtered list of company subscriptions.
     */
    public function index(FilterSubscriptionRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $perPage = (int) ($filters['per_page'] ?? 15);
        $paginator = $this->subscriptionService->list($filters, $perPage);

        return $this->successResponse([
            'items' => SubscriptionResource::collection($paginator->getCollection()),
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => $this->subscriptionService->getSummaryStats(),
        ], 'تم جلب قائمة الاشتراكات بنجاح.');
    }

    /**
     * Create a new company subscription.
     */
    public function store(StoreSubscriptionRequest $request): JsonResponse
    {
        $subscription = $this->subscriptionService->create(
            $request->validated(),
            $request->user()?->id
        );

        return $this->successResponse(
            new SubscriptionResource($subscription),
            'تم إضافة الاشتراك وتفعيل جدول التنبيهات بنجاح.',
            201
        );
    }

    /**
     * Show full subscription details with renewal history and reminder logs.
     */
    public function show(Subscription $subscription): JsonResponse
    {
        $subscription->load([
            'creator:id,name,email',
            'updater:id,name,email',
            'renewals.renewedByUser:id,name',
            'reminderLogs' => fn($q) => $q->limit(40),
        ]);

        return $this->successResponse(
            new SubscriptionResource($subscription),
            'تم جلب تفاصيل الاشتراك بنجاح.'
        );
    }

    /**
     * Update subscription attributes.
     */
    public function update(UpdateSubscriptionRequest $request, Subscription $subscription): JsonResponse
    {
        $updated = $this->subscriptionService->update(
            $subscription,
            $request->validated(),
            $request->user()?->id
        );

        return $this->successResponse(
            new SubscriptionResource($updated),
            'تم تحديث بيانات الاشتراك بنجاح.'
        );
    }

    /**
     * Renew subscription, log renewal history, and reset next reminder cycle.
     */
    public function renew(RenewSubscriptionRequest $request, Subscription $subscription): JsonResponse
    {
        $renewed = $this->subscriptionService->renew(
            $subscription,
            $request->validated(),
            $request->user()?->id
        );

        return $this->successResponse(
            new SubscriptionResource($renewed),
            'تم تجديد الاشتراك وتحديث دورة التذكير القادمة بنجاح.'
        );
    }

    /**
     * Dispatch an immediate test reminder across selected or configured channels.
     */
    public function testAlert(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'channels' => ['nullable', 'array', 'min:1'],
            'channels.*' => ['required', 'string', Rule::enum(NotificationChannel::class)],
        ]);

        $result = $this->evaluator->sendTestOrManualReminder(
            $subscription,
            true,
            $validated['channels'] ?? null
        );

        return $this->successResponse(
            $result,
            $result['failed_count'] > 0
                ? 'تم إرسال التنبيه التجريبي مع وجود إخفاقات في بعض القنوات، راجع سجل التنبيهات.'
                : 'تم إرسال التنبيه التجريبي بنجاح عبر القنوات المحددة.'
        );
    }

    /**
     * Retrieve reminder dispatch logs for a specific subscription.
     */
    public function logs(Subscription $subscription): JsonResponse
    {
        $logs = $subscription->reminderLogs()->limit(50)->get();

        return $this->successResponse(
            SubscriptionReminderLogResource::collection($logs),
            'تم جلب سجل التنبيهات بنجاح.'
        );
    }

    /**
     * Soft-delete a subscription.
     */
    public function destroy(Request $request, Subscription $subscription): JsonResponse
    {
        $this->subscriptionService->delete($subscription, $request->user()?->id);

        return $this->successResponse(null, 'تم حذف الاشتراك بنجاح.');
    }
}
