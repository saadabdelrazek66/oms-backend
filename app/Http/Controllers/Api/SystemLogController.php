<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Services\SystemLogPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Spatie\Activitylog\Models\Activity;

class SystemLogController extends Controller
{
    public function __construct(
        private readonly SystemLogPresenter $presenter
    ) {}

    /**
     * جلب سجلات النظام مع الفلاتر والبحث وسياق الخطط والمنشورات
     */
    public function index(Request $request): JsonResponse
    {
        if (!$request->user()->isManager() && !$request->user()->hasPermission('logs.view')) {
            return response()->json(['message' => 'غير مصرح لك بالوصول لسجل النظام.'], 403);
        }

        $query = Activity::with('causer:id,name,role')
            ->select([
                'id',
                'log_name',
                'description',
                'event',
                'subject_type',
                'subject_id',
                'causer_type',
                'causer_id',
                'properties',
                'batch_uuid',
                'created_at',
            ])
            ->latest();

        // فلتر باسم الموظف
        if ($request->filled('user_id')) {
            $query->where('causer_id', $request->user_id);
        }

        // فلتر بصلاحية المستخدم (مدير / موظف)
        if ($request->filled('role')) {
            $query->whereHas('causer', function ($q) use ($request) {
                $q->where('role', $request->role);
            });
        }

        // فلتر الموديول
        if ($request->filled('module')) {
            $query->where('log_name', $request->module);
        }

        // فلتر الحدث
        if ($request->filled('event')) {
            $query->where('event', $request->event);
        }

        // فلتر برقم الخطة مباشرة
        if ($request->filled('plan_id') && is_numeric($request->plan_id)) {
            $planId = (int) $request->plan_id;
            $postIds = PlanPost::where('content_plan_id', $planId)->pluck('id');
            $query->where(function ($q) use ($planId, $postIds) {
                $q->where(function ($cp) use ($planId) {
                    $cp->where('subject_type', ContentPlan::class)
                        ->where('subject_id', $planId);
                })->orWhere('properties->context->plan_id', $planId);

                if ($postIds->isNotEmpty()) {
                    $q->orWhere(function ($pp) use ($postIds) {
                        $pp->where('subject_type', PlanPost::class)
                            ->whereIn('subject_id', $postIds);
                    });
                }
            });
        }

        // فلتر برقم المنشور مباشرة
        if ($request->filled('post_id') && is_numeric($request->post_id)) {
            $postId = (int) $request->post_id;
            $query->where(function ($q) use ($postId) {
                $q->where(function ($pp) use ($postId) {
                    $pp->where('subject_type', PlanPost::class)
                        ->where('subject_id', $postId);
                })->orWhere('properties->context->post_id', $postId);
            });
        }

        // بحث نصي أو بالرقم (ID / اسم الخطة / الوصف / المسار)
        if ($request->filled('search')) {
            $rawSearch = trim((string) $request->input('search'));
            $numericTerm = ltrim($rawSearch, '#');

            $matchingPlanIds = ContentPlan::withTrashed()
                ->where('name', 'like', "%{$rawSearch}%")
                ->limit(100)
                ->pluck('id');

            $matchingPostIds = $matchingPlanIds->isNotEmpty()
                ? PlanPost::whereIn('content_plan_id', $matchingPlanIds)->limit(300)->pluck('id')
                : collect();

            $query->where(function ($q) use ($rawSearch, $numericTerm, $matchingPlanIds, $matchingPostIds) {
                $q->where('description', 'like', "%{$rawSearch}%")
                    ->orWhere('log_name', 'like', "%{$rawSearch}%");

                if ($numericTerm !== '' && ctype_digit($numericTerm)) {
                    $idNum = (int) $numericTerm;
                    $q->orWhere('id', $idNum)
                        ->orWhere('subject_id', $idNum)
                        ->orWhere('properties->context->plan_id', $idNum)
                        ->orWhere('properties->context->post_id', $idNum);
                }

                if ($matchingPlanIds->isNotEmpty()) {
                    $q->orWhere(function ($cp) use ($matchingPlanIds) {
                        $cp->where('subject_type', ContentPlan::class)
                            ->whereIn('subject_id', $matchingPlanIds);
                    });
                }

                if ($matchingPostIds->isNotEmpty()) {
                    $q->orWhere(function ($pp) use ($matchingPostIds) {
                        $pp->where('subject_type', PlanPost::class)
                            ->whereIn('subject_id', $matchingPostIds);
                    });
                }
            });
        }

        // فلتر التاريخ
        if ($request->filled('date_from') && $request->filled('date_to')) {
            $query->whereBetween('created_at', [
                $request->date_from . ' 00:00:00',
                $request->date_to . ' 23:59:59',
            ]);
        }

        $perPage = min(50, max(5, (int) $request->input('per_page', 20)));
        $logs = $query->paginate($perPage);
        $presented = $this->presenter->presentCollection($logs->getCollection());
        $logs->setCollection($presented);

        return response()->json([
            'status' => 'success',
            'data' => $logs,
        ]);
    }

    /**
     * عرض التفاصيل الكاملة لسجل واحد عند فتح نافذة التفاصيل
     */
    public function show(Request $request, int $id): JsonResponse
    {
        if (!$request->user()->isManager() && !$request->user()->hasPermission('logs.view')) {
            return response()->json(['message' => 'غير مصرح لك بالوصول لسجل النظام.'], 403);
        }

        $log = Activity::with('causer:id,name,role')->findOrFail($id);

        return response()->json([
            'status' => 'success',
            'data' => $this->presenter->presentDetail($log),
        ]);
    }

    /**
     * 🔴 الجديد: حذف السجلات (بفترة زمنية أو الكل) 🔴
     */
    public function destroy(Request $request): JsonResponse
    {
        // حماية إضافية: المدير فقط من يحق له الحذف
        if ($request->user()->role->value !== 'manager') {
            return response()->json(['message' => 'غير مصرح لك بحذف السجلات'], 403);
        }

        // حالة 1: حذف الكل
        if ($request->boolean('delete_all')) {
            Activity::truncate(); // يمسح الجدول بالكامل ويعيد الترقيم لـ 1
            return response()->json(['message' => 'تم مسح جميع السجلات من النظام بنجاح.']);
        }

        // حالة 2: حذف بفترة زمنية محددة
        if ($request->filled('date_from') && $request->filled('date_to')) {
            $deleted = Activity::whereBetween('created_at', [
                $request->date_from . ' 00:00:00',
                $request->date_to . ' 23:59:59'
            ])->delete();

            return response()->json([
                'message' => "تم حذف عدد ({$deleted}) سجل في الفترة المحددة بنجاح."
            ]);
        }

        return response()->json(['message' => 'يرجى تحديد فترة زمنية أو اختيار حذف الكل.'], 400);
    }
}
