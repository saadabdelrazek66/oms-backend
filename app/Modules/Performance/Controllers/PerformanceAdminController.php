<?php

namespace App\Modules\Performance\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Performance\Database\Seeders\PerformanceRuleSeeder;
use App\Modules\Performance\Enums\PointEntryStatus;
use App\Modules\Performance\Models\PerformanceMonthlySnapshot;
use App\Modules\Performance\Models\PerformancePointEntry;
use App\Modules\Performance\Models\PerformancePointRule;
use App\Modules\Performance\Requests\StoreManualPointEntryRequest;
use App\Modules\Performance\Requests\UpdatePointRuleRequest;
use App\Modules\Performance\Requests\WaivePointEntryRequest;
use App\Modules\Performance\Services\PerformanceReportingService;
use App\Modules\Performance\Services\PerformanceSweepService;
use App\Modules\Performance\Services\PointEvaluationEngine;
use App\Traits\ApiResponseTrait;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PerformanceAdminController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected PerformanceReportingService $reporting,
        protected PointEvaluationEngine $engine,
        protected PerformanceSweepService $sweepService
    ) {}

    public function team(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $data = $this->reporting->buildTeamLeaderboard(
            month: $validated['month'] ?? null,
            departmentId: isset($validated['department_id']) ? (int) $validated['department_id'] : null,
            search: $validated['search'] ?? null
        );

        return $this->successResponse($data, 'تم جلب لوحة نقاط وتقييم الفريق بنجاح.');
    }

    public function entries(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'source_type' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'string', 'max:20'],
            'polarity' => ['nullable', 'in:positive,negative'],
            'only_displaced' => ['nullable', 'in:0,1,true,false'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $entries = $this->reporting->listEntries([
            'user_id' => $validated['user_id'] ?? null,
            'month' => $validated['month'] ?? null,
            'source_type' => $validated['source_type'] ?? null,
            'status' => $validated['status'] ?? null,
            'polarity' => $validated['polarity'] ?? null,
            'only_displaced' => $request->boolean('only_displaced'),
            'exclude_managers' => true,
        ], (int) ($validated['per_page'] ?? 20));

        return $this->successResponse($entries, 'تم جلب سجل حركات النقاط بنجاح.');
    }

    public function storeManual(StoreManualPointEntryRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $targetUser = User::findOrFail((int) $validated['user_id']);
        if ($targetUser->isManager()) {
            return response()->json([
                'status' => false,
                'message' => 'لا يمكن تسجيل حركات نقاط لحساب مدير.',
            ], 422);
        }
        $workDate = !empty($validated['work_date']) ? Carbon::parse($validated['work_date']) : Carbon::today();

        $entry = $this->engine->recordManualAdjustment(
            targetUser: $targetUser,
            actor: $request->user(),
            points: (int) $validated['points'],
            reasonAr: (string) $validated['reason_ar'],
            workDate: $workDate
        );

        return $this->successResponse(
            $entry->load(['user:id,name,job_title', 'creator:id,name']),
            'تم تسجيل حركة النقاط اليدوية بنجاح.',
            201
        );
    }

    public function waive(WaivePointEntryRequest $request, int $id): JsonResponse
    {
        $entry = PerformancePointEntry::findOrFail($id);

        if ($entry->status === PointEntryStatus::REVERSED) {
            return response()->json(['status' => false, 'message' => 'لا يمكن إعفاء قيد ملغي بالفعل.'], 422);
        }

        if ($entry->status === PointEntryStatus::WAIVED) {
            return response()->json(['status' => false, 'message' => 'تم إعفاء هذا القيد مسبقاً.'], 422);
        }

        $updated = $this->engine->waiveEntry(
            entry: $entry,
            actor: $request->user(),
            reason: (string) $request->validated()['waived_reason']
        );

        return $this->successResponse($updated, 'تم إعفاء القيد وتحديث رصيد الموظف بنجاح.');
    }

    public function rules(): JsonResponse
    {
        if (PerformancePointRule::count() === 0) {
            (new PerformanceRuleSeeder())->run();
        }

        $rules = PerformancePointRule::query()
            ->with('updatedBy:id,name')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return $this->successResponse($rules, 'تم جلب قواعد النقاط بنجاح.');
    }

    public function updateRule(UpdatePointRuleRequest $request, int $rule): JsonResponse
    {
        $model = PerformancePointRule::findOrFail($rule);
        $data = $request->validated();
        $data['updated_by'] = $request->user()->id;

        $model->fill($data);
        $model->save();

        return $this->successResponse(
            $model->fresh('updatedBy:id,name'),
            'تم تحديث قاعدة النقاط بنجاح.'
        );
    }

    public function snapshots(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        $user = $request->user();
        $canViewTeam = $user->isManager() || $user->hasAnyPermission(['performance.view_team', 'performance.manage']);

        $query = PerformanceMonthlySnapshot::query()
            ->with(['user:id,name,job_title', 'closedBy:id,name'])
            ->orderByDesc('month')
            ->orderBy('rank');

        if (!empty($validated['month'])) {
            $query->where('month', $validated['month']);
        }

        if (!$canViewTeam) {
            $query->where('user_id', $user->id);
        }

        $items = $query->limit(200)->get();

        return $this->successResponse($items, 'تم جلب لقطات التقييم الشهرية بنجاح.');
    }

    public function generateSnapshots(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'lock' => ['nullable', 'boolean'],
        ]);

        $result = $this->sweepService->generateMonthlySnapshots(
            month: $validated['month'] ?? null,
            actor: $request->user(),
            lock: (bool) ($validated['lock'] ?? false)
        );

        return $this->successResponse($result, 'تم حفظ لقطة التقييم الشهرية بنجاح.');
    }

    public function sweepOverdue(Request $request): JsonResponse
    {
        $result = $this->sweepService->sweepOverdueItems();

        return $this->successResponse($result, 'تم فحص المهام المتأخرة المفتوحة مع مراعاة مواعيد التشفيت.');
    }
}
