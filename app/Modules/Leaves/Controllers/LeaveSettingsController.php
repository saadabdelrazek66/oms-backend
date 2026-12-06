<?php

namespace App\Modules\Leaves\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\User;
use App\Modules\Leaves\Models\LeaveBalance;
use App\Modules\Leaves\Models\LeaveHoliday;
use App\Modules\Leaves\Models\LeaveType;
use App\Modules\Leaves\Requests\AdjustLeaveBalanceRequest;
use App\Modules\Leaves\Requests\InitializeYearBalancesRequest;
use App\Modules\Leaves\Requests\StoreLeaveHolidayRequest;
use App\Modules\Leaves\Requests\StoreLeaveTypeRequest;
use App\Modules\Leaves\Requests\UpdateLeaveBalanceRequest;
use App\Modules\Leaves\Requests\UpdateLeaveTypeRequest;
use App\Modules\Leaves\Requests\UpdateWeekendScheduleRequest;
use App\Modules\Leaves\Resources\LeaveBalanceLedgerResource;
use App\Modules\Leaves\Resources\LeaveBalanceResource;
use App\Modules\Leaves\Resources\LeaveHolidayResource;
use App\Modules\Leaves\Resources\LeaveTypeResource;
use App\Modules\Leaves\Services\LeaveBalanceService;
use App\Modules\Leaves\Services\LeaveWorkScheduleService;
use App\Traits\ApiResponseTrait;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveSettingsController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected LeaveBalanceService $balanceService,
        protected LeaveWorkScheduleService $scheduleService
    ) {}

    // --- 1. Leave Types ---

    public function listTypes(Request $request): JsonResponse
    {
        $query = LeaveType::query()->ordered();
        if ($request->boolean('active_only', false)) {
            $query->active();
        }

        return $this->successResponse(
            LeaveTypeResource::collection($query->get())->resolve(),
            'تم جلب أنواع الإجازات بنجاح.'
        );
    }

    public function storeType(StoreLeaveTypeRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['is_system'] = false;

        $type = LeaveType::create($data);

        return $this->successResponse(
            (new LeaveTypeResource($type))->resolve(),
            'تم إضافة نوع الإجازة بنجاح.',
            201
        );
    }

    public function updateType(UpdateLeaveTypeRequest $request, int $id): JsonResponse
    {
        $type = LeaveType::findOrFail($id);
        $data = $request->validated();
        unset($data['code'], $data['is_system']);

        $type->update($data);

        return $this->successResponse(
            (new LeaveTypeResource($type->fresh()))->resolve(),
            'تم تحديث إعدادات نوع الإجازة بنجاح.'
        );
    }

    public function destroyType(int $id): JsonResponse
    {
        $type = LeaveType::findOrFail($id);

        if ($type->is_system) {
            return response()->json(['status' => false, 'message' => 'لا يمكن حذف أنواع الإجازات الأساسية بالنظام؛ يمكنك تعطيلها بدلاً من الحذف.'], 422);
        }

        if ($type->requests()->exists() || $type->balances()->where(fn ($q) => $q->where('used_days', '>', 0)->orWhere('pending_days', '>', 0))->exists()) {
            return response()->json(['status' => false, 'message' => 'لا يمكن حذف نوع إجازة مرتبط بطلبات أو أرصدة مستخدمة؛ يمكنك تعطيله بدلاً من ذلك.'], 422);
        }

        $type->balances()->delete();
        $type->delete();

        return $this->successResponse(null, 'تم حذف نوع الإجازة بنجاح.');
    }

    // --- 2. Public Holidays ---

    public function listHolidays(Request $request): JsonResponse
    {
        $query = LeaveHoliday::query()
            ->with('creator:id,name')
            ->orderBy('holiday_date');

        if ($request->filled('year')) {
            $query->where('year', (int) $request->input('year'));
        }

        return $this->successResponse(
            LeaveHolidayResource::collection($query->get())->resolve(),
            'تم جلب جدول العطلات الرسمية بنجاح.'
        );
    }

    public function storeHoliday(StoreLeaveHolidayRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['year'] = (int) Carbon::parse($data['holiday_date'])->year;
        $data['created_by'] = $request->user()?->id;

        $holiday = LeaveHoliday::create($data)->load('creator:id,name');

        return $this->successResponse(
            (new LeaveHolidayResource($holiday))->resolve(),
            'تمت إضافة العطلة الرسمية بنجاح.',
            201
        );
    }

    public function updateHoliday(StoreLeaveHolidayRequest $request, int $id): JsonResponse
    {
        $holiday = LeaveHoliday::findOrFail($id);
        $data = $request->validated();
        $data['year'] = (int) Carbon::parse($data['holiday_date'])->year;

        $holiday->update($data);

        return $this->successResponse(
            (new LeaveHolidayResource($holiday->fresh('creator:id,name')))->resolve(),
            'تم تحديث العطلة الرسمية بنجاح.'
        );
    }

    public function destroyHoliday(int $id): JsonResponse
    {
        $holiday = LeaveHoliday::findOrFail($id);
        $holiday->delete();

        return $this->successResponse(null, 'تم حذف العطلة الرسمية بنجاح.');
    }

    // --- 3. Dynamic Department & Employee Schedules ---

    public function mySchedule(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing('departments:id,name,weekend_days');

        return $this->successResponse(
            $this->scheduleService->getUserSchedule($user),
            'تم جلب جدول الدوام والعطلة الفعلي بنجاح.'
        );
    }

    public function listDepartmentSchedules(): JsonResponse
    {
        return $this->successResponse([
            'company_weekend_days' => $this->scheduleService->getCompanyWeekendDays(),
            'departments' => $this->scheduleService->listDepartmentSchedules()->values()->all(),
        ], 'تم جلب جداول عطلات الأقسام بنجاح.');
    }

    public function updateDepartmentSchedule(UpdateWeekendScheduleRequest $request, int $id): JsonResponse
    {
        $department = Department::findOrFail($id);
        $updated = $this->scheduleService->updateDepartmentWeekendDays(
            $department,
            $request->validated('weekend_days')
        );

        return $this->successResponse([
            'id' => $updated->id,
            'name' => $updated->name,
            'weekend_days' => $updated->weekend_days,
            'inherits_company_default' => empty($updated->weekend_days),
        ], 'تم تحديث العطلة الأسبوعية للقسم بنجاح.');
    }

    public function listEmployeeSchedules(Request $request): JsonResponse
    {
        return $this->successResponse(
            $this->scheduleService->listEmployeeSchedules($request->only(['search', 'department_id']))->values()->all(),
            'تم جلب جداول عطلات الموظفين بنجاح.'
        );
    }

    public function updateEmployeeSchedule(UpdateWeekendScheduleRequest $request, int $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $updated = $this->scheduleService->updateEmployeeWeekendDays(
            $user,
            $request->validated('weekend_days')
        );

        return $this->successResponse([
            'id' => $updated->id,
            'name' => $updated->name,
            'effective_schedule' => $this->scheduleService->getUserSchedule($updated),
        ], 'تم تحديث جدول العطلة للموظف بنجاح.');
    }

    // --- 4. Balances & Audit Ledgers ---

    public function myBalances(Request $request): JsonResponse
    {
        $year = (int) $request->input('year', now()->year);
        $year = max(2020, min(2100, $year));
        $user = $request->user()->loadMissing('departments:id,name,weekend_days');

        return $this->successResponse([
            'year' => $year,
            'schedule' => $this->scheduleService->getUserSchedule($user),
            'balances' => $this->balanceService->getSegmentedBalancesForUser($user, $year),
        ], 'تم جلب رصيد الإجازات المقسم بنجاح.');
    }

    public function listBalances(Request $request): JsonResponse
    {
        $year = max(2020, min(2100, (int) $request->input('year', now()->year)));
        $balances = $this->balanceService->listAllBalances($year, $request->only(['user_id', 'leave_type_id', 'search']));

        return $this->successResponse([
            'year' => $year,
            'balances' => LeaveBalanceResource::collection($balances)->resolve(),
        ], 'تم جلب أرصدة الموظفين بنجاح.');
    }

    public function initializeYearBalances(InitializeYearBalancesRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->balanceService->initializeYearForAllEmployees(
            (int) $validated['year'],
            (bool) ($validated['prorate_new_hires'] ?? true),
            $validated['user_ids'] ?? [],
            $request->user()?->id
        );

        return $this->successResponse(
            $result,
            "تمت تهيئة أرصدة عام {$result['year']} لعدد {$result['employees_processed']} موظفاً (أُضيف {$result['balances_created']} رصيداً جديداً)."
        );
    }

    public function updateBalance(UpdateLeaveBalanceRequest $request, int $id): JsonResponse
    {
        $balance = LeaveBalance::findOrFail($id);
        $updated = $this->balanceService->updateAllocationOrCarryOver(
            $balance,
            $request->validated(),
            $request->user()?->id
        );

        return $this->successResponse(
            (new LeaveBalanceResource($updated))->resolve(),
            'تم تحديث مخصص الرصيد بنجاح.'
        );
    }

    public function adjustBalance(AdjustLeaveBalanceRequest $request, int $id): JsonResponse
    {
        $balance = LeaveBalance::findOrFail($id);
        $validated = $request->validated();

        $updated = $this->balanceService->adjustBalance(
            $balance,
            (string) $validated['days_delta'],
            (string) $validated['reason'],
            $request->user()?->id
        );

        return $this->successResponse(
            (new LeaveBalanceResource($updated))->resolve(),
            'تمت تسوية الرصيد وتوثيق الحركة في سجل التدقيق بنجاح.'
        );
    }

    public function listLedgers(Request $request): JsonResponse
    {
        $paginator = $this->balanceService->listLedgers($request->only(['user_id', 'year', 'leave_type_id', 'per_page']));

        return $this->successResponse([
            'data' => LeaveBalanceLedgerResource::collection($paginator->items())->resolve(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ], 'تم جلب سجل حركات الأرصدة بنجاح.');
    }
}
