<?php

namespace App\Modules\Performance\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Performance\Services\PerformanceReportingService;
use App\Traits\ApiResponseTrait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PerformanceEmployeeController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected PerformanceReportingService $reporting
    ) {}

    public function myPerformance(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'source_type' => ['nullable', 'string', 'max:32'],
            'status' => ['nullable', 'string', 'max:20'],
            'polarity' => ['nullable', 'in:positive,negative'],
            'only_displaced' => ['nullable', 'in:0,1,true,false'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $month = $validated['month'] ?? null;
        $summary = $this->reporting->buildUserSummary($user->id, $month);

        $entries = $this->reporting->listEntries([
            'user_id' => $user->id,
            'month' => $summary['month'],
            'source_type' => $validated['source_type'] ?? null,
            'status' => $validated['status'] ?? null,
            'polarity' => $validated['polarity'] ?? null,
            'only_displaced' => $request->boolean('only_displaced'),
        ], (int) ($validated['per_page'] ?? 20));

        return $this->successResponse([
            'summary' => $summary,
            'entries' => $entries,
        ], 'تم جلب ملخص وسجل نقاط الأداء بنجاح.');
    }
}
