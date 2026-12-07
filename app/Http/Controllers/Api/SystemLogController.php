<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Spatie\Activitylog\Models\Activity;

class SystemLogController extends Controller
{
    /**
     * جلب سجلات النظام مع الفلاتر (بما فيها الفلتر بالصلاحية)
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
                'causer_type',
                'causer_id',
                'properties',
                'created_at',
            ])
            ->latest();

        // فلتر باسم الموظف
        if ($request->filled('user_id')) {
            $query->where('causer_id', $request->user_id);
        }

        // 🔴 الجديد: فلتر بصلاحية المستخدم (مدير / موظف) 🔴
        if ($request->filled('role')) {
            $query->whereHas('causer', function($q) use ($request) {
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

        // فلتر التاريخ
        if ($request->filled('date_from') && $request->filled('date_to')) {
            $query->whereBetween('created_at', [
                $request->date_from . ' 00:00:00',
                $request->date_to . ' 23:59:59'
            ]);
        }

        $perPage = min(50, max(5, (int) $request->input('per_page', 20)));
        $logs = $query->paginate($perPage);

        $logs->getCollection()->transform(function ($log) {
            $props = $log->properties;
            $hasDetails = $props instanceof \Illuminate\Support\Collection
                ? $props->isNotEmpty()
                : !empty($props);

            return [
                'id' => $log->id,
                'description' => $log->description,
                'module' => $log->log_name,
                'event' => $log->event ?? 'custom',
                'causer' => $log->causer ? $log->causer->name : 'النظام',
                'causer_role' => $log->causer ? $log->causer->role : 'system', // إرجاع الدور للفرونت
                'causer_id' => $log->causer_id,
                'has_details' => $hasDetails,
                'created_at' => $log->created_at->format('Y-m-d h:i:s A'),
                'time_human' => $log->created_at->diffForHumans(),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $logs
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
            'data' => [
                'id' => $log->id,
                'description' => $log->description,
                'module' => $log->log_name,
                'event' => $log->event ?? 'custom',
                'causer' => $log->causer ? $log->causer->name : 'النظام',
                'causer_role' => $log->causer ? $log->causer->role : 'system',
                'causer_id' => $log->causer_id,
                'properties' => $log->properties,
                'has_details' => true,
                'created_at' => $log->created_at->format('Y-m-d h:i:s A'),
                'time_human' => $log->created_at->diffForHumans(),
            ],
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
