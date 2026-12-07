<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\EmployeeDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        protected EmployeeDashboardService $dashboardService
    ) {}

    /**
     * جلب بيانات داشبورد الموظف بطريقة محسنة ومفصلة للمهام، المنشورات، والمهام السريعة
     */
    public function employeeDashboard(Request $request): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $this->dashboardService->buildForUser($request->user()),
        ]);
    }
}
