<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ContentPlanRequest;
use App\Models\ContentPlan;
use App\Models\User; // تمت الإضافة لجلب المديرين
use App\Services\CatalogCache;
use App\Services\ContentPlanService;
use App\Rules\ValidDriveFileLink;
use App\Enums\DriveLinkType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification; // تمت الإضافة
use App\Modules\Notifications\Notifications\SystemNotification; // تمت الإضافة
use App\Services\NotificationTemplateService;

class ContentPlanController extends Controller
{
    public function __construct(
        private ContentPlanService $service,
        private NotificationTemplateService $templateService
    ) {}

    public function index(Request $request)
    {
        $user = $request->user();

        $query = ContentPlan::active()
            ->select([
                'id',
                'name',
                'client_id',
                'plan_type',
                'total_estimated_hours',
                'start_date',
                'end_date',
                'planned_initial_delivery_date',
                'actual_initial_delivery_date',
                'requires_review',
                'status',
                'is_recurring',
                'allow_client_notify_by_employee',
                'client_approved_at',
                'required_brief_fields',
                'planned_delivery_date',
                'actual_delivery_date',
                'planned_review_date',
                'actual_review_date',
                'final_link',
                'reference_links',
                'notes',
                'created_at',
            ])
            ->with([
                'users:id,name,phone,role,job_title',
                'client:id,name,phones,group_links,logo',
                'client.driveLinks:id,client_id,title,url',
                'client.contacts:id,client_id,contact_name,contact_method,contact_details',
                'items:id,content_plan_id,plan_item_estimate_id,item_name,quantity,hours_per_unit,total_hours',
            ])
            ->withCount(['reviewHistories', 'clientFollowUps']);

        $userRole = is_object($user->role) ? ($user->role->value ?? '') : (string)($user->role ?? '');
        $isManager = in_array($userRole, ['manager', 'admin']) || ($user->job_title === 'Account Manager');

        if (!$isManager && $userRole === 'employee') {
            $query->whereHas('users', function ($q) use ($user) {
                $q->where('users.id', $user->id);
            });
        }

        if ($request->filled('plan_id')) {
            $query->where('id', $request->plan_id);
        }

        if ($request->filled('client_id')) {
            $query->where('client_id', $request->client_id);
        }

        if ($request->filled('status')) {
            $status = $request->status;
            if (in_array($status, ['in_review', 'under_review'])) {
                $query->whereIn('status', ['under_review', 'in_review']);
            } else {
                $query->where('status', $status);
            }
        }

        if ($request->filled('plan_type')) {
            $query->where('plan_type', 'like', '%' . $request->plan_type . '%');
        }

        if ($isManager && $request->filled('employee_id')) {
            $query->whereHas('users', function ($q) use ($request) {
                $q->where('users.id', $request->employee_id);
            });
        }

        if ($request->has('requires_review')) {
            $query->where('requires_review', $request->boolean('requires_review'));
        }

        if ($request->boolean('is_overdue')) {
            $query->where('planned_delivery_date', '<', now()->format('Y-m-d'))
                ->where('status', '!=', 'completed'); 
        }

        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->where(function ($q) use ($request) {
                $q->whereBetween('start_date', [$request->start_date, $request->end_date])
                    ->orWhereBetween('end_date', [$request->start_date, $request->end_date]);
            });
        }

        if ($request->filled('delivery_from') && $request->filled('delivery_to')) {
            $query->whereBetween('planned_delivery_date', [$request->delivery_from, $request->delivery_to]);
        }

        if ($request->filled('review_from') && $request->filled('review_to')) {
            $query->whereBetween('planned_review_date', [$request->review_from, $request->review_to]);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('plan_type', 'like', "%{$search}%")
                    ->orWhere('notes', 'like', "%{$search}%")
                    ->orWhereHas('client', function($cq) use ($search) {
                        $cq->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $perPage = min(50, max(5, (int)$request->input('per_page', 15)));
        $plans = $query->orderBy('id', 'desc')->paginate($perPage);

        $plans->getCollection()->transform(function ($plan) {
            $driveLinks = $plan->client?->driveLinks;
            $plan->folders = $this->resolveDriveFoldersPayload(
                $driveLinks,
                [DriveLinkType::PLAN_REVIEW->value],
                [DriveLinkType::PLAN_FINAL_DELIVERY->value]
            );

            // Folders are already projected above; drop duplicate nested driveLinks from card payload.
            $plan->client?->unsetRelation('driveLinks');

            return $plan;
        });

        return response()->json($plans);
    }

    public function show(ContentPlan $content_plan)
    {
        $user = auth()->user();
        $isManager = $this->isPlanManager($user);
        $canViewFullPlan = $isManager || $user->hasPermission('plans.view');

        if (!$canViewFullPlan && !$this->userHasPlanAccess($content_plan, $user)) {
            return response()->json([
                'message' => 'عذراً، لا تملك صلاحية عرض هذه الخطة لأنك لست مكلفاً بأي مهام أو منشورات فيها.'
            ], 403);
        }

        if (!$isManager && $content_plan->requires_review && !in_array($content_plan->status, ['reviewed', 'completed'])) {
            return response()->json([
                'message' => 'عذراً، لا يمكن فتح لوحة المحتوى قبل اعتماد الخطة داخلياً من قِبل الإدارة.'
            ], 403);
        }

        if ($canViewFullPlan) {
            $content_plan->load([
                'users:id,name,phone,role,job_title',
                'client:id,name,phones,group_links,logo',
                'client.driveLinks:id,client_id,title,url',
                'client.contacts:id,client_id,contact_name,contact_method,contact_details',
                'reviewHistories:id,content_plan_id,reviewer_id,action,notes,created_at',
                'reviewHistories.reviewer:id,name',
                'clientFollowUps:id,content_plan_id,user_id,content,image_path,created_at',
                'clientFollowUps.user:id,name',
                'items:id,content_plan_id,plan_item_estimate_id,item_name,quantity,hours_per_unit,total_hours',
            ]);
        } else {
            // Scoped operational payload for executors/reviewers viewing the Posts Spreadsheet
            // without exposing plan management financials, client contacts, or internal notes.
            $content_plan->load([
                'users:id,name,role,job_title',
                'client:id,name,logo',
                'client.driveLinks:id,client_id,title,url',
                'items:id,content_plan_id,plan_item_estimate_id,item_name',
            ]);
        }

        $driveLinks = $content_plan->client?->driveLinks;

        $content_plan->folders = $this->resolveDriveFoldersPayload(
            $driveLinks,
            [DriveLinkType::PLAN_REVIEW->value],
            [DriveLinkType::PLAN_FINAL_DELIVERY->value]
        );

        // Posts Spreadsheet Board prioritizes post-level Drive folders (falling back to plan-level or matching review/delivery links)
        $content_plan->post_folders = $this->resolveDriveFoldersPayload(
            $driveLinks,
            [DriveLinkType::POST_REVIEW->value, DriveLinkType::PLAN_REVIEW->value],
            [DriveLinkType::POST_FINAL_DELIVERY->value, DriveLinkType::PLAN_FINAL_DELIVERY->value],
            true
        );

        $content_plan->client?->unsetRelation('driveLinks');

        if (!$canViewFullPlan) {
            $content_plan->makeHidden([
                'notes',
                'final_link',
                'total_estimated_hours',
                'planned_initial_delivery_date',
                'actual_initial_delivery_date',
                'planned_review_date',
                'actual_review_date',
                'planned_delivery_date',
                'client_approved_at',
                'is_client_approved',
            ]);
        }

        return response()->json([
            'data' => $content_plan
        ]);
    }

    /**
     * Lightweight endpoint for plan dropdown filters.
     */
    public function options(Request $request)
    {
        $user = $request->user();
        $userRole = is_object($user->role) ? ($user->role->value ?? '') : (string)($user->role ?? '');
        $isManager = in_array($userRole, ['manager', 'admin']) || ($user->job_title === 'Account Manager');

        $variant = $isManager ? 'mgr' : ('u_' . $user->id);

        $plans = CatalogCache::rememberVersioned(
            CatalogCache::DOMAIN_CONTENT_PLANS_OPTIONS,
            $variant,
            300,
            function () use ($user, $userRole, $isManager) {
                $query = ContentPlan::active()
                    ->select(['id', 'name', 'client_id', 'plan_type', 'start_date', 'end_date', 'client_approved_at'])
                    ->with(['client:id,name']);

                if (!$isManager && $userRole === 'employee') {
                    $query->where(function ($q) use ($user) {
                        $q->whereHas('users', fn ($uq) => $uq->where('users.id', $user->id))
                            ->orWhereHas('posts', function ($pq) use ($user) {
                                $pq->where('designer_id', $user->id)
                                    ->orWhereJsonContains('reviewer_ids', $user->id)
                                    ->orWhereJsonContains('reviewer_ids', (string) $user->id);
                            });
                    });
                }

                return $query->orderBy('id', 'desc')->get()->each(function ($plan) {
                    $plan->makeHidden(['is_client_approved', 'client_approved_at']);
                    $plan->client?->makeHidden('logo_url');
                })->toArray();
            }
        );

        return response()->json([
            'status' => 'success',
            'data' => $plans,
        ]);
    }

    public function boardPlans(Request $request)
    {
        $user = $request->user();
        $userRole = is_object($user->role) ? ($user->role->value ?? '') : (string)($user->role ?? '');
        $isManager = in_array($userRole, ['manager', 'admin']) || ($user->job_title === 'Account Manager');

        $query = ContentPlan::active()
            ->select([
                'id',
                'name',
                'client_id',
                'plan_type',
                'status',
                'requires_review',
                'start_date',
                'end_date',
                'total_estimated_hours',
                'actual_review_date',
                'client_approved_at',
            ])
            ->with([
                'client:id,name,logo',
                'items:id,content_plan_id,item_name,quantity,total_hours',
            ]);

        if (!$isManager) {
            $query->where(function ($q) {
                $q->where('requires_review', false)
                  ->orWhere(function ($sub) {
                      $sub->whereIn('status', ['reviewed', 'completed'])
                          ->whereNotNull('actual_review_date');
                  });
            });
        }

        if (!$isManager && $userRole === 'employee') {
            $query->where(function ($q) use ($user) {
                $q->whereHas('users', function ($userQuery) use ($user) {
                    $userQuery->where('users.id', $user->id);
                })
                ->orWhereHas('posts', function ($postQuery) use ($user) {
                    $postQuery->where('designer_id', $user->id)
                              ->orWhereJsonContains('reviewer_ids', $user->id)
                              ->orWhereJsonContains('reviewer_ids', (string)$user->id);
                });
            });
        }

        $plans = $query->orderBy('id', 'desc')->paginate(8);
        $plans->getCollection()->each->makeHidden(['client_approved_at', 'is_client_approved']);

        return response()->json($plans);
    }

    // ==========================================
    // 1. إضافة خطة جديدة (إشعار للموظفين)
    // ==========================================
    public function store(ContentPlanRequest $request)
    {
        $plan = $this->service->createPlan($request->validated());
        $plan->load([
            'client:id,name,phones,group_links,logo',
            'users:id,name,phone,role,job_title',
            'items:id,content_plan_id,plan_item_estimate_id,item_name,quantity,hours_per_unit,total_hours',
        ]);

        $planData = $this->buildPlanTemplateData(
            $plan,
            $plan->planned_initial_delivery_date ?? $plan->planned_delivery_date
        );

        $title = $this->templateService->renderTitle('plan_assigned', $planData) ?? 'إسناد خطة عمل جديدة 🆕';

        $body = $this->templateService->render('plan_assigned', $planData, false)
            ?? "تم تعيينك للعمل على خطة المحتوى الخاصة بالعميل {$plan->client->name}.";

        Notification::send($plan->users, new SystemNotification([
            'title' => $title,
            'body' => $body,
            'url' => "/plan-board/{$plan->id}",
            'icon' => 'document-add'
        ]));

        return response()->json([
            'message' => 'تم إنشاء الخطة بنجاح',
            'data' => $plan->load('reviewHistories.reviewer')
        ], 201);
    }

    // ==========================================
    // 2. تعديل خطة موجودة (إشعار للموظفين)
    // ==========================================
    public function update(ContentPlanRequest $request, ContentPlan $content_plan)
    {
        $plan = $this->service->updatePlan($content_plan, $request->validated());
        $plan->load([
            'client:id,name,phones,group_links,logo',
            'users:id,name,phone,role,job_title',
        ]);

        $planData = $this->buildPlanTemplateData(
            $plan,
            $plan->planned_initial_delivery_date ?? $plan->planned_delivery_date
        );
        $deadlineSuffix = ($planData['deadline'] ?? 'غير محدد') !== 'غير محدد'
            ? " (الموعد: {$planData['deadline']} - {$planData['time_remaining']})"
            : '';

        Notification::send($plan->users, new SystemNotification([
            'title' => 'تحديث في تفاصيل الخطة 🔄',
            'body' => "تم تعديل تفاصيل ومواعيد خطة العميل {$plan->client->name}.{$deadlineSuffix}",
            'url' => "/plan-board/{$plan->id}",
            'icon' => 'refresh'
        ]));

        return response()->json([
            'message' => 'تم التعديل بنجاح',
            'data' => $plan->load('reviewHistories.reviewer')
        ]);
    }

    public function destroy(ContentPlan $content_plan)
    {
        $content_plan->delete();
        return response()->json(['message' => 'تم الحذف بنجاح']);
    }

    // ==========================================
    // 3. التسليم للمراجعة (إشعار للمديرين)
    // ==========================================
    public function submitForReview(Request $request, ContentPlan $content_plan)
    {
        $user = $request->user();
        if (!$this->isPlanManager($user) && !$this->isPlanResponsibleUser($content_plan, $user)) {
            return response()->json([
                'message' => 'غير مصرح لك. تسليم الخطة للمراجعة مخصص للمسئول عن الخطة أو المدير فقط.'
            ], 403);
        }

        $validated = $request->validate([
            'link' => ['required', 'url', new \App\Rules\ValidDriveFileLink()],
            'notes' => ['nullable', 'string'],
        ], [
            'link.required' => 'يجب إرفاق لينك الخطة لإتمام عملية التسليم للمراجعة.',
            'link.url' => 'الرابط المدخل غير صالح.'
        ]);

        $plan = $this->service->submitForReview($content_plan, $request->user()->id, $validated['link'], $request->input('notes'));
        $plan->load('client');

        $planData = $this->buildPlanTemplateData(
            $plan,
            $plan->planned_review_date ?? $plan->planned_initial_delivery_date ?? $plan->planned_delivery_date,
            now(),
            [
                'submitter_name' => $request->user()->name,
                'employee_name' => $request->user()->name,
                'reviewer_name' => 'الإدارة',
                'file_link' => $validated['link'],
                'notes' => $request->input('notes') ?: 'لا توجد ملاحظات',
            ]
        );

        $title = $this->templateService->renderTitle('plan_review_needed', $planData) ?? 'خطة بانتظار المراجعة ⏳';

        $body = $this->templateService->render('plan_review_needed', $planData, false)
            ?? "قام {$request->user()->name} بتسليم خطة العميل {$plan->client->name} للمراجعة الداخلية.";

        $managers = User::where('role', 'manager')->get();
        Notification::send($managers, new SystemNotification([
            'title' => $title,
            'body' => $body,
            'url' => "/content-plans?plan_id={$plan->id}",
            'icon' => 'clock'
        ]));

        return response()->json([
            'message' => 'تم الإرسال للمراجعة الداخلية',
            'data' => $plan->load('reviewHistories.reviewer')
        ]);
    }

    // ==========================================
    // 4. التسليم النهائي (إشعار للمديرين)
    // ==========================================
    public function submitFinalDelivery(Request $request, ContentPlan $content_plan)
    {
        $user = $request->user();
        if (!$this->isPlanManager($user) && !$this->isPlanResponsibleUser($content_plan, $user)) {
            return response()->json([
                'message' => 'غير مصرح لك. التسليم النهائي للخطة مخصص للمسئول عن الخطة أو المدير فقط.'
            ], 403);
        }

        $validated = $request->validate([
            'link' => ['required', 'url', new \App\Rules\ValidDriveFileLink()],
            'notes' => ['nullable', 'string'],
        ], [
            'link.required' => 'مطلوب إرفاق لينك الخطة لإتمام تسليمها للعميل.',
            'link.url' => 'الرابط المدخل غير صالح.'
        ]);

        $plan = $this->service->submitFinalDelivery($content_plan, $validated['link'], $request->input('notes'));
        $plan->load('client');

        $planData = $this->buildPlanTemplateData(
            $plan,
            $plan->planned_delivery_date,
            $plan->actual_delivery_date ?? now(),
            [
                'manager_name' => 'الإدارة',
                'final_link' => $validated['link'],
                'drive_link' => $validated['link'],
                'notes' => $request->input('notes') ?: 'لا توجد ملاحظات',
            ]
        );

        $title = $this->templateService->renderTitle('manager_delivery', $planData) ?? 'تسليم نهائي مكتمل 🚀';

        $body = $this->templateService->render('manager_delivery', $planData, false)
            ?? "تم التسليم النهائي لخطة العميل {$plan->client->name} للعميل بنجاح.";

        $managers = User::where('role', 'manager')->get();
        Notification::send($managers, new SystemNotification([
            'title' => $title,
            'body' => $body,
            'url' => "/content-plans?plan_id={$plan->id}",
            'icon' => 'rocket'
        ]));

        return response()->json([
            'message' => 'تم التسليم النهائي بنجاح', 
            'data' => $plan->load('reviewHistories.reviewer')
        ]);
    }

    // ==========================================
    // 5. اعتماد الخطة (إشعار للموظفين)
    // ==========================================
    public function approvePlan(Request $request, ContentPlan $content_plan)
    {
        $plan = $this->service->approvePlan($content_plan, $request->user()->id);
        $plan->load(['client', 'users']);

        $planData = $this->buildPlanTemplateData(
            $plan,
            $plan->planned_delivery_date,
            null,
            [
                'manager_name' => $request->user()->name,
            ]
        );

        $title = $this->templateService->renderTitle('plan_approved_internal', $planData) ?? 'تم اعتماد الخطة بنجاح ✅';

        $body = $this->templateService->render('plan_approved_internal', $planData, false)
            ?? "تم اعتماد خطة العميل {$plan->client->name} وهي الآن جاهزة للتسليم النهائي.";

        Notification::send($plan->users, new SystemNotification([
            'title' => $title,
            'body' => $body,
            'url' => "/plan-board/{$plan->id}",
            'icon' => 'check-circle'
        ]));

        return response()->json([
            'message' => 'تم اعتماد الخطة وهي الآن جاهزة للتسليم', 
            'data' => $plan->load('reviewHistories.reviewer')
        ]);
    }

    // ==========================================
    // 6. رفض الخطة (إشعار للموظفين)
    // ==========================================
    public function rejectPlan(Request $request, ContentPlan $content_plan)
    {
        $request->validate(['notes' => 'required|string']);
        $plan = $this->service->rejectPlan($content_plan, $request->user()->id, $request->notes);
        $plan->load(['client', 'users']);

        $planData = $this->buildPlanTemplateData(
            $plan,
            $plan->planned_review_date ?? $plan->planned_delivery_date ?? $plan->planned_initial_delivery_date,
            null,
            [
                'manager_name' => $request->user()->name,
                'rejection_reason' => $request->notes,
                'rejection_notes' => $request->notes,
            ]
        );

        $title = $this->templateService->renderTitle('plan_rejected', $planData) ?? 'تعديلات مطلوبة على الخطة ⚠️';

        $body = $this->templateService->render('plan_rejected', $planData, false)
            ?? "قام المدير بإضافة ملاحظات على خطة العميل {$plan->client->name}، يرجى تعديلها.";

        Notification::send($plan->users, new SystemNotification([
            'title' => $title,
            'body' => $body,
            'url' => "/plan-board/{$plan->id}",
            'icon' => 'exclamation-circle'
        ]));

        return response()->json([
            'message' => 'تم رفض الخطة وإرسال الملاحظات', 
            'data' => $plan->load('reviewHistories.reviewer')
        ]);
    }

    public function updateDetails(Request $request, ContentPlan $content_plan)
    {
        $validated = $request->validate([
            'final_link' => 'nullable|url',
            'notes' => 'nullable|string'
        ]);

        $content_plan->update($validated);
        return response()->json(['message' => 'تم تحديث التفاصيل', 'data' => $content_plan]);
    }

    // ==========================================
    // 7. استنساخ الخطة (إشعار للموظفين)
    // ==========================================
    public function duplicate(Request $request, ContentPlan $contentPlan)
    {
        $user = auth()->user();
        $userRole = is_object($user->role) ? ($user->role->value ?? '') : (string)($user->role ?? '');
        $isManager = in_array($userRole, ['manager', 'admin']) || ($user->job_title === 'Account Manager');

        if (!$isManager) {
            return response()->json(['message' => 'صلاحية الاستنساخ مخصصة للمدير أو مدير الحسابات فقط.'], 403);
        }

        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'planned_delivery_date' => 'required|date',
            'planned_review_date' => ($contentPlan->requires_review ? 'required|' : 'nullable|') . 'date',
            'planned_initial_delivery_date' => 'nullable|date',
        ]);

        $validator->after(function ($v) use ($request, $contentPlan) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            \App\Http\Requests\ContentPlanRequest::validateScheduleDeadlines(
                $v,
                $request->all(),
                (bool) $contentPlan->requires_review
            );
        });

        $validated = $validator->validate();

        $newPlan = $contentPlan->replicate();

        $newPlan->start_date = $validated['start_date'];
        $newPlan->end_date = $validated['end_date'];
        $newPlan->planned_delivery_date = $validated['planned_delivery_date'];

        if (isset($validated['planned_review_date'])) {
            $newPlan->planned_review_date = $validated['planned_review_date'];
        }
        if (isset($validated['planned_initial_delivery_date'])) {
            $newPlan->planned_initial_delivery_date = $validated['planned_initial_delivery_date'];
        }

        $newPlan->actual_initial_delivery_date = null;
        $newPlan->actual_delivery_date = null;
        $newPlan->actual_review_date = null;
        $newPlan->client_approved_at = null;
        $newPlan->final_link = null; 
        $newPlan->status = 'pending';

        $newPlan->save();

        $contentPlan->load('users');
        foreach ($contentPlan->users as $teamMember) {
            $newPlan->users()->attach($teamMember->id, [
                'task_role' => $teamMember->pivot->task_role
            ]);
        }

        $newPlan->load(['client', 'users']);

        Notification::send($newPlan->users, new SystemNotification([
            'title' => 'بدء خطة شهر جديد 📅',
            'body' => "تم استنساخ وتجديد خطة العميل {$newPlan->client->name} لشهر جديد وتم تعيينك بها.",
            'url' => "/plan-board/{$newPlan->id}",
            'icon' => 'calendar'
        ]));

        return response()->json([
            'message' => 'تم استنساخ الخطة بنجاح لبدء شهر جديد 🚀',
            'data' => $newPlan
        ], 201);
    }
    
    public function toggleRecurrence(Request $request, ContentPlan $contentPlan)
    {
        $user = auth()->user();
        $userRole = is_object($user->role) ? ($user->role->value ?? '') : (string)($user->role ?? '');
        $isManager = in_array($userRole, ['manager', 'admin']) || ($user->job_title === 'Account Manager');

        if (!$isManager) {
            return response()->json([
                'message' => 'صلاحية التحكم في التكرار التلقائي مخصصة للمدير أو مدير الحسابات فقط.'
            ], 403);
        }

        $contentPlan->is_recurring = !$contentPlan->is_recurring;
        $contentPlan->save();

        $statusAr = $contentPlan->is_recurring ? 'مُفعل 🟢' : 'مُتوقف 🔴';

        return response()->json([
            'message' => "تم تحديث إعدادات الخطة. التكرار التلقائي الآن: {$statusAr}",
            'data' => [
                'id' => $contentPlan->id,
                'is_recurring' => $contentPlan->is_recurring
            ]
        ], 200);
    }

    public function toggleClientNotifyPermission(Request $request, ContentPlan $contentPlan)
    {
        $user = auth()->user();
        $userRole = is_object($user->role) ? ($user->role->value ?? '') : (string)($user->role ?? '');
        $isManager = in_array($userRole, ['manager', 'admin']) || ($user->job_title === 'Account Manager');

        if (!$isManager) {
            return response()->json([
                'message' => 'صلاحية التحكم في إتاحة الزر مخصصة للمدير أو مدير الحسابات فقط.'
            ], 403);
        }

        $contentPlan->allow_client_notify_by_employee = !$contentPlan->allow_client_notify_by_employee;
        $contentPlan->save();

        $statusAr = $contentPlan->allow_client_notify_by_employee ? 'متاح للموظف المسئول 🟢' : 'خاص بالمدير فقط 🔒';

        return response()->json([
            'message' => "تم تحديث صلاحية الزر: {$statusAr}",
            'data' => [
                'id' => $contentPlan->id,
                'allow_client_notify_by_employee' => (bool)$contentPlan->allow_client_notify_by_employee,
            ]
        ]);
    }

    public function toggleClientApproval(Request $request, ContentPlan $contentPlan)
    {
        $user = auth()->user();
        $isManager = $this->isPlanManager($user);
        $isResponsible = $this->isPlanResponsibleUser($contentPlan, $user);

        if (!$isManager && !$isResponsible) {
            return response()->json([
                'message' => 'عذراً، لا تمتلك الصلاحية لتسجيل اعتماد العميل على هذه الخطة.'
            ], 403);
        }

        if ($contentPlan->client_approved_at) {
            $contentPlan->client_approved_at = null;
            $contentPlan->save();
            $message = 'تم إلغاء اعتماد العميل.';
        } else {
            $contentPlan->client_approved_at = now();
            $contentPlan->save();
            $message = 'تم تسجيل اعتماد العميل بنجاح وتم فتح مرحلة التسليم النهائي ✅';

            $planData = $this->buildPlanTemplateData($contentPlan, $contentPlan->planned_delivery_date);

            $title = $this->templateService->renderTitle('client_plan_approved', $planData) ?? 'اعتماد العميل للخطة ✅';

            $body = $this->templateService->render('client_plan_approved', $planData, false)
                ?? "تم اعتماد خطة العميل ({$contentPlan->client->name}) بنجاح. أصبحت مرحلة التسليم النهائي متاحة الآن.";

            // إشعار أعضاء فريق العمل
            Notification::send($contentPlan->users, new SystemNotification([
                'title' => $title,
                'body' => $body,
                'url' => "/content-plans?plan_id={$contentPlan->id}",
                'icon' => 'check-circle'
            ]));
        }

        $contentPlan->load(['client', 'users']);

        return response()->json([
            'message' => $message,
            'data' => $contentPlan
        ]);
    }

    private function isPlanManager(User $user): bool
    {
        $userRole = is_object($user->role) ? ($user->role->value ?? '') : (string) ($user->role ?? '');
        return in_array($userRole, ['manager', 'admin'], true) || ($user->job_title === 'Account Manager');
    }

    private function isPlanResponsibleUser(ContentPlan $plan, User $user): bool
    {
        return $plan->users()
            ->where('users.id', $user->id)
            ->wherePivot('task_role', 'responsible')
            ->exists();
    }

    private function userHasPlanAccess(ContentPlan $plan, User $user): bool
    {
        if ($plan->users()->where('users.id', $user->id)->exists()) {
            return true;
        }

        $hasAssignedPost = $plan->posts()->where(function ($q) use ($user) {
            $q->where('designer_id', $user->id)
                ->orWhereJsonContains('reviewer_ids', $user->id)
                ->orWhereJsonContains('reviewer_ids', (string) $user->id);
        })->exists();

        if ($hasAssignedPost) {
            return true;
        }

        if ($user->job_title === 'Media Buyer') {
            return $plan->posts()->where('finance_status', 'ممول')->exists();
        }

        return false;
    }

    /**
     * تجهيز متغيرات قوالب إشعارات خطط المحتوى شاملة بيانات الموعد والوقت المتبقي
     */
    private function buildPlanTemplateData(ContentPlan $plan, $stageDeadline = null, $completedAt = null, array $extra = []): array
    {
        $plan->loadMissing(['client', 'users:id,name']);
        $employeeNames = $plan->users?->pluck('name')->filter()->implode('، ');
        $targetDeadline = $stageDeadline ?? $plan->planned_delivery_date ?? $plan->planned_initial_delivery_date;

        $timeData = app(\App\Services\NotificationDeadlineFormatter::class)->forDeadline($targetDeadline, [
            'completed_at' => $completedAt,
        ]);

        return array_merge([
            'client_name' => $plan->client?->name ?? '',
            'plan_name' => $plan->name ?? '',
            'employee_name' => $employeeNames ?: 'الزميل',
            'link' => url("/plan-board/{$plan->id}"),
            'file_link' => $plan->final_link ?? $plan->initial_link ?? url("/plan-board/{$plan->id}"),
            'final_link' => $plan->final_link ?? url("/plan-board/{$plan->id}"),
            'drive_link' => $plan->final_link ?? $plan->initial_link ?? url("/plan-board/{$plan->id}"),
        ], $timeData, $extra);
    }

    private function resolveDriveFoldersPayload($driveLinks, array $reviewTitles, array $finalTitles, bool $allowKeywordFallback = false): array
    {
        if (!$driveLinks) {
            return ['review_link' => null, 'final_delivery_link' => null];
        }

        $pickUrl = function (array $exactTitles, array $keywords) use ($driveLinks, $allowKeywordFallback): ?string {
            foreach ($exactTitles as $title) {
                $match = $driveLinks->firstWhere('title', $title);
                $url = $match ? ($match->url ?? $match->link ?? null) : null;
                if (is_string($url) && trim($url) !== '') {
                    return trim($url);
                }
            }

            if ($allowKeywordFallback) {
                foreach ($driveLinks as $item) {
                    $t = (string) ($item->title ?? '');
                    foreach ($keywords as $kw) {
                        if ($t !== '' && str_contains($t, $kw)) {
                            $url = $item->url ?? $item->link ?? null;
                            if (is_string($url) && trim($url) !== '') {
                                return trim($url);
                            }
                        }
                    }
                }
            }

            return null;
        };

        return [
            'review_link' => $pickUrl($reviewTitles, ['مراجعة']),
            'final_delivery_link' => $pickUrl($finalTitles, ['تسليم نهائي']),
        ];
    }
}
