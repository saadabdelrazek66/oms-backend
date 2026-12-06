<?php

namespace App\Modules\Leaves\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use App\Modules\Leaves\Models\LeaveRequest;
use App\Modules\Leaves\Models\LeaveType;
use App\Modules\Leaves\Requests\FilterLeaveRequest;
use App\Modules\Leaves\Requests\PreviewLeaveRequest;
use App\Modules\Leaves\Requests\ReviewLeaveRequest;
use App\Modules\Leaves\Requests\StoreLeaveRequest;
use App\Modules\Leaves\Resources\LeaveRequestResource;
use App\Modules\Leaves\Services\LeaveBalanceService;
use App\Modules\Leaves\Services\LeaveRequestService;
use App\Traits\ApiResponseTrait;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveRequestController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected LeaveRequestService $requestService,
        protected LeaveBalanceService $balanceService
    ) {}

    public function preview(PreviewLeaveRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $actingUser = $request->user();

        $canActOnOthers = $actingUser->isManager() || $actingUser->hasAnyPermission(['leaves.approve', 'leaves.manage_balances']);
        $targetUser = (!empty($validated['user_id']) && $canActOnOthers)
            ? User::with('departments:id,name,weekend_days')->findOrFail((int) $validated['user_id'])
            : $actingUser->loadMissing('departments:id,name,weekend_days');

        $leaveType = LeaveType::findOrFail((int) $validated['leave_type_id']);
        $canOverrideNotice = (bool) ($validated['notice_override'] ?? false)
            && ($actingUser->isManager() || $actingUser->hasPermission('leaves.approve'));

        $result = $this->requestService->evaluatePreview($targetUser, $leaveType, $validated, $canOverrideNotice);

        return $this->successResponse($result, 'تمت معاينة حساب الإجازة بنجاح.');
    }

    public function myRequests(FilterLeaveRequest $request): JsonResponse
    {
        $result = $this->requestService->listRequests($request->validated(), (int) $request->user()->id);
        $paginator = $result['paginator'];

        return $this->successResponse([
            'data' => LeaveRequestResource::collection($paginator->items())->resolve(),
            'summary' => $result['summary'],
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ], 'تم جلب طلبات إجازاتك بنجاح.');
    }

    public function index(FilterLeaveRequest $request): JsonResponse
    {
        $result = $this->requestService->listRequests($request->validated(), null);
        $paginator = $result['paginator'];

        return $this->successResponse([
            'data' => LeaveRequestResource::collection($paginator->items())->resolve(),
            'summary' => $result['summary'],
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ], 'تم جلب طلبات إجازات الفريق بنجاح.');
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $leaveRequest = LeaveRequest::with([
            'user:id,name,job_title',
            'user.departments:id,name,weekend_days',
            'leaveType',
            'reviewer:id,name',
            'canceller:id,name',
        ])->findOrFail($id);

        $actor = $request->user();
        $canViewTeam = $actor->isManager() || $actor->hasAnyPermission(['leaves.view_team', 'leaves.approve', 'leaves.manage_balances']);
        if ((int) $leaveRequest->user_id !== (int) $actor->id && !$canViewTeam) {
            return response()->json(['status' => false, 'message' => 'غير مصرح لك بعرض هذا الطلب.'], 403);
        }

        $year = (int) Carbon::parse($leaveRequest->start_date)->year;
        $balances = $this->balanceService->getSegmentedBalancesForUser($leaveRequest->user, $year);
        $matchingBalance = collect($balances)->firstWhere('leave_type_id', $leaveRequest->leave_type_id);

        $teamConflicts = $this->requestService->findTeamConflicts(
            $leaveRequest->user,
            $leaveRequest->start_date->format('Y-m-d'),
            $leaveRequest->end_date->format('Y-m-d'),
            $leaveRequest->id
        );

        return $this->successResponse([
            'request' => (new LeaveRequestResource($leaveRequest))->resolve(),
            'employee_balance' => $matchingBalance,
            'team_conflicts' => $teamConflicts->values()->all(),
        ], 'تم جلب تفاصيل طلب الإجازة بنجاح.');
    }

    public function store(StoreLeaveRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $actingUser = $request->user();

        $canActOnOthers = $actingUser->isManager() || $actingUser->hasAnyPermission(['leaves.approve', 'leaves.manage_balances']);
        $targetEmployee = (!empty($validated['user_id']) && $canActOnOthers)
            ? User::with('departments:id,name,weekend_days')->findOrFail((int) $validated['user_id'])
            : $actingUser->loadMissing('departments:id,name,weekend_days');

        $allowNoticeOverride = (bool) ($validated['notice_override'] ?? false)
            && ($actingUser->isManager() || $actingUser->hasPermission('leaves.approve'));

        $created = $this->requestService->submitRequest(
            $targetEmployee,
            $validated,
            $request->file('attachment'),
            $allowNoticeOverride,
            $actingUser
        );

        return $this->successResponse(
            (new LeaveRequestResource($created))->resolve(),
            'تم تقديم طلب الإجازة وحجز الرصيد المبدئي بنجاح.',
            201
        );
    }

    public function approve(int $id, Request $request): JsonResponse
    {
        $leaveRequest = LeaveRequest::findOrFail($id);
        $approved = $this->requestService->approveRequestAndNotify($leaveRequest, $request->user());

        return $this->successResponse(
            (new LeaveRequestResource($approved))->resolve(),
            'تم اعتماد طلب الإجازة وتأكيد خصم الرصيد بنجاح.'
        );
    }

    public function reject(ReviewLeaveRequest $request, int $id): JsonResponse
    {
        $reason = trim((string) $request->input('rejection_reason', ''));
        if (mb_strlen($reason) < 5) {
            return response()->json([
                'status' => false,
                'message' => 'يرجى كتابة سبب الرفض (5 أحرف على الأقل).',
                'errors' => ['rejection_reason' => ['يرجى كتابة سبب الرفض (5 أحرف على الأقل).']],
            ], 422);
        }

        $leaveRequest = LeaveRequest::findOrFail($id);
        $rejected = $this->requestService->rejectRequest($leaveRequest, $request->user(), $reason);

        return $this->successResponse(
            (new LeaveRequestResource($rejected))->resolve(),
            'تم رفض طلب الإجازة واسترداد الرصيد المحجوز.'
        );
    }

    public function cancel(ReviewLeaveRequest $request, int $id): JsonResponse
    {
        $leaveRequest = LeaveRequest::findOrFail($id);
        $actor = $request->user();
        $hasApproverPrivilege = $actor->isManager() || $actor->hasPermission('leaves.approve');

        if ((int) $leaveRequest->user_id !== (int) $actor->id && !$hasApproverPrivilege) {
            return response()->json(['status' => false, 'message' => 'غير مصرح لك بإلغاء هذا الطلب.'], 403);
        }

        if ($leaveRequest->status === LeaveRequestStatus::APPROVED && $hasApproverPrivilege && mb_strlen(trim((string) $request->input('cancellation_reason', ''))) < 5) {
            return response()->json([
                'status' => false,
                'message' => 'يرجى كتابة سبب إلغاء الإجازة المعتمدة (5 أحرف على الأقل).',
                'errors' => ['cancellation_reason' => ['يرجى كتابة سبب إلغاء الإجازة المعتمدة (5 أحرف على الأقل).']],
            ], 422);
        }

        $cancelled = $this->requestService->cancelRequest(
            $leaveRequest,
            $actor,
            $request->input('cancellation_reason'),
            $hasApproverPrivilege
        );

        return $this->successResponse(
            (new LeaveRequestResource($cancelled))->resolve(),
            'تم إلغاء طلب الإجازة واسترداد الرصيد بنجاح.'
        );
    }

    public function calendar(FilterLeaveRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $startDate = $validated['start_date'] ?? Carbon::today()->startOfMonth()->format('Y-m-d');
        $endDate = $validated['end_date'] ?? Carbon::today()->endOfMonth()->format('Y-m-d');

        $data = $this->requestService->getCalendarData($startDate, $endDate, $validated);

        return $this->successResponse([
            'start_date' => $startDate,
            'end_date' => $endDate,
            ...$data,
        ], 'تم جلب تقويم إجازات الفريق بنجاح.');
    }
}
