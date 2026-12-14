<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use App\Modules\Notifications\Notifications\SystemNotification;
use App\Models\User;
use App\Rules\ValidDriveFolderLink;
use App\Rules\ValidPlatformLink;

class PlanPostController extends Controller
{
   // 1. جلب جميع محتويات الخطة
    public function index(ContentPlan $plan)
    {
        $user = auth()->user();
        $isManager = $user->role->value === 'manager';

        // الحماية الأمنية: الموظف لا يمكنه فتح لوحة المحتوى قبل اعتماد الخطة داخلياً
        if (!$isManager && $plan->requires_review && !in_array($plan->status, ['reviewed', 'completed'])) {
            return response()->json([
                'message' => 'عذراً، لا يمكن فتح لوحة المحتوى قبل اعتماد الخطة داخلياً من قِبل الإدارة.'
            ], 403);
        }

        // 1. التحقق أولاً: هل المستخدم الحالي هو "مسئول" لهذه الخطة؟
        $isResponsible = DB::table('content_plan_user')
            ->where('content_plan_id', $plan->id)
            ->where('user_id', $user->id)
            ->where('task_role', 'responsible')
            ->exists();

        // نبدأ الاستعلام (استبعاد المنشورات المؤرشفة) وتحديد الأعمدة اللازمة للوحة فقط
        $query = $plan->posts()->active()->select([
            'id',
            'locked_fields',
            'content_plan_id',
            'target_date',
            'is_urgent',
            'is_displaced',
            'original_deadline',
            'displaced_reason',
            'estimated_hours',
            'designer_id',
            'reviewer_ids',
            'execution_started_at',
            'delivery_links',
            'delivered_at',
            'final_delivery_link',
            'final_delivered_at',
            'reviewers_statuses',
            'review_status',
            'department_approved_at',
            'manager_review_status',
            'manager_approved_at',
            'manager_rejection_history',
            'rejection_history',
            'deadline',
            'actual_publish_status',
            'published_links',
            'publishing_time',
            'publishing_platform',
            'finance_status',
            'finance_cost',
            'finance_days',
            'ad_platform',
            'post_type',
            'objective',
            'detailed_idea',
            'caption',
            'tov',
            'call_to_action',
            'hashtags',
            'reference_link',
            'notes',
            'created_at',
        ]);

        // 2. تطبيق فلتر الصفوف (اللوجيك الأمني)
        if (!$isManager && !$isResponsible) {
            // -- نحن الآن أمام موظف عادي (ليس مديراً وليس مسئولاً عن هذه الخطة) --

            if ($user->job_title === 'Media Buyer') {
                // الميديا باير يرى فقط المنشورات الممولة
                $query->where('finance_status', 'ممول');
            } else {
                // باقي الموظفين (مصمم، مونتير، الخ) يرون فقط ما تم تكليفهم به
                $query->where(function($q) use ($user) {
                    $q->where('designer_id', $user->id)
                      ->orWhereJsonContains('reviewer_ids', (string)$user->id)
                      ->orWhereJsonContains('reviewer_ids', (int)$user->id);
                });
            }
        }

        $posts = $query->orderBy('target_date', 'asc')->orderBy('id', 'asc')->get();

        $postIds = $posts->pluck('id')->all();
        $todayStr = \Carbon\Carbon::today()->toDateString();
        $allocsByPost = !empty($postIds)
            ? \App\Models\TaskWorkloadAllocation::where('allocatable_type', 'plan_post')
                ->whereIn('allocatable_id', $postIds)
                ->get(['id', 'allocatable_id', 'user_id', 'work_date', 'allocated_hours'])
                ->groupBy('allocatable_id')
            : collect();

        $posts->each(function ($post) use ($allocsByPost, $todayStr) {
            $postAllocs = $allocsByPost->get($post->id, collect())
                ->where('user_id', (int) ($post->designer_id ?? 0));
            $futureHours = (float) $postAllocs
                ->filter(fn ($a) => $a->work_date && \Carbon\Carbon::parse($a->work_date)->toDateString() > $todayStr)
                ->sum('allocated_hours');
            $post->shifted_hours_to_future = round($futureHours, 2);
            $post->is_partially_shifted = $futureHours > 0;
        });

        return response()->json([
            'data' => $posts,
            'is_responsible' => $isResponsible // سنستخدمها في الفرونت إند لإظهار الأعمدة
        ]);
    }

   // 2. إضافة صف جديد لليوم الواحد
    public function store(Request $request, ContentPlan $plan)
    {
        $request->validate([
            'target_date' => 'required|date',
            'is_urgent' => 'nullable|boolean'
        ]);

        $user = auth()->user();
        $isManager = $user->role->value === 'manager';

        if (!$isManager && $plan->requires_review && !in_array($plan->status, ['reviewed', 'completed'])) {
            return response()->json([
                'message' => 'عذراً، لا يمكن إضافة بوستات قبل اعتماد الخطة داخلياً من قِبل الإدارة.'
            ], 403);
        }

        $isUrgent = $request->boolean('is_urgent');

        // تطبيق الحد الأدنى لمهلة تسليم البريف من الإعدادات العامة (min_brief_lead_hours)
        $minLeadHours = (int) app(\App\Services\SettingService::class)->get('min_brief_lead_hours', 48);
        if (!$isManager && $minLeadHours > 0 && !$isUrgent) {
            $targetDateTime = \Carbon\Carbon::parse($request->target_date)->endOfDay();
            $earliestAllowed = now()->addHours($minLeadHours);
            if ($targetDateTime->lt($earliestAllowed)) {
                return response()->json([
                    'message' => "عذراً، تاريخ النشر المخطط أقرب من الحد الأدنى لمهلة البريف المعتمدة ({$minLeadHours} ساعة). يمكنك تحديد موعد بعد " . $earliestAllowed->format('Y-m-d') . " أو وسم المنشور كـ 'عاجل'."
                ], 422);
            }
        }

        $post = $plan->posts()->create([
            'target_date' => $request->target_date,
            'is_urgent' => $isUrgent, 
            'actual_publish_status' => 'لم يتم',
            'finance_status' => 'غير ممول',
        ]);

        // --- 🔔 إشعار: إضافة بوست جديد للخطة ---
        $plan->load(['users:id,name', 'client:id,name']);
        Notification::send($plan->users, new SystemNotification([
            'title' => $isUrgent ? 'بوست عاجل جديد 🚨' : 'إضافة بوست جديد 📝',
            'body' => "تم إضافة صف بوست جديد بتاريخ {$this->formatTargetDate($post->target_date)} في خطة العميل {$plan->client->name}.",
            'url' => "/plan-board/{$plan->id}", 
            'icon' => $isUrgent ? 'exclamation-triangle' : 'plus-circle'
        ]));

        return response()->json([
            'message' => 'تم إضافة صف جديد',
            'data' => $post->load(['designer:id,name', 'reviewer:id,name'])
        ]);
    }

    /**
     * عرض تفاصيل منشور واحد للمعاينة السريعة مع التحقق من الصلاحية
     */
    public function show(PlanPost $post)
    {
        $user = auth()->user();
        $isManager = $user->isManager() || $user->hasPermission('workload.manage') || $user->hasPermission('plans.view');
        $reviewerIds = is_array($post->reviewer_ids) ? array_map('intval', $post->reviewer_ids) : [];
        $isDesigner = (int) $post->designer_id === (int) $user->id;
        $isReviewer = in_array((int) $user->id, $reviewerIds, true);
        $isMediaBuyerAllowed = ($user->job_title === 'Media Buyer') && $post->finance_status === 'ممول';
        $isPlanMember = $post->content_plan_id
            ? DB::table('content_plan_user')
                ->where('content_plan_id', $post->content_plan_id)
                ->where('user_id', $user->id)
                ->exists()
            : false;

        if (!$isManager && !$isPlanMember && !$isDesigner && !$isReviewer && !$isMediaBuyerAllowed) {
            return response()->json([
                'message' => 'غير مصرح لك بعرض تفاصيل هذا المنشور.',
            ], 403);
        }

        $post->loadMissing(['contentPlan:id,name,client_id', 'contentPlan.client:id,name', 'designer:id,name']);

        $reviewerNames = !empty($reviewerIds)
            ? User::whereIn('id', $reviewerIds)->pluck('name')->values()->all()
            : [];

        $rejectionTimeline = [];
        foreach ((array) ($post->manager_rejection_history ?? []) as $entry) {
            if (is_array($entry)) {
                $rejectionTimeline[] = [
                    'scope' => 'manager',
                    'scope_label' => 'رفض المدير',
                    'reason' => $entry['reason'] ?? '',
                    'reviewer_name' => $entry['reviewer_name'] ?? 'المدير',
                    'date' => $entry['date'] ?? null,
                ];
            }
        }
        foreach ((array) ($post->rejection_history ?? []) as $entry) {
            if (is_array($entry)) {
                $rejectionTimeline[] = [
                    'scope' => 'department',
                    'scope_label' => 'رفض القسم',
                    'reason' => $entry['reason'] ?? '',
                    'reviewer_name' => $entry['reviewer_name'] ?? 'المراجع',
                    'date' => $entry['date'] ?? null,
                ];
            }
        }
        usort($rejectionTimeline, fn ($a, $b) => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));

        $estimatedHours = app(\App\Services\WorkloadCascadingService::class)->getPostEstimatedHours($post);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $post->id,
                'content_plan_id' => $post->content_plan_id,
                'plan_name' => $post->contentPlan?->name ?? 'خطة غير محددة',
                'client_name' => $post->contentPlan?->client?->name ?? '',
                'post_type' => $post->post_type,
                'publishing_platform' => $post->publishing_platform,
                'target_date' => $post->target_date?->format('Y-m-d'),
                'deadline' => $post->deadline?->format('Y-m-d H:i:s'),
                'estimated_hours' => $estimatedHours,
                'is_urgent' => (bool) $post->is_urgent,
                'designer_id' => $post->designer_id,
                'designer_name' => $post->designer?->name ?? 'غير محدد',
                'reviewer_names' => $reviewerNames,
                'objective' => $post->objective,
                'detailed_idea' => $post->detailed_idea,
                'caption' => $post->caption,
                'tov' => $post->tov,
                'call_to_action' => $post->call_to_action,
                'hashtags' => $post->hashtags,
                'notes' => $post->notes,
                'reference_link' => $post->reference_link,
                'delivery_links' => $post->delivery_links,
                'final_delivery_link' => $post->final_delivery_link,
                'published_links' => $post->published_links,
                'delivered_at' => $post->delivered_at?->format('Y-m-d H:i:s'),
                'final_delivered_at' => $post->final_delivered_at?->format('Y-m-d H:i:s'),
                'review_status' => $post->review_status,
                'manager_review_status' => $post->manager_review_status,
                'actual_publish_status' => $post->actual_publish_status,
                'rejection_timeline' => $rejectionTimeline,
            ],
        ]);
    }

    public function update(Request $request, PlanPost $post)
    {
        $request->validate([
            'finance_cost' => 'nullable|numeric|min:0',
            'finance_days' => 'nullable|integer|min:0',
            'tov' => 'nullable|string|max:5000',
        ]);

        $user = auth()->user();
        $isManager = $user->role->value === 'manager';
        $isExecutor = $user->id == $post->designer_id;
        $post->loadMissing('plan');
        $plan = $post->plan;

        if ($plan && !$isManager && $plan->requires_review && !in_array($plan->status, ['reviewed', 'completed'])) {
            return response()->json([
                'message' => 'عذراً، لا يمكن تعديل البوستات قبل اعتماد الخطة داخلياً من قِبل الإدارة.'
            ], 403);
        }

        // تحديد ما إذا كان المستخدم الحالي هو الأكونت مانجر (بالمسمى الوظيفي أو بالمسؤولية عن هذه الخطة)
        $isAccountManager = ($user->job_title === 'Account Manager') || ($plan && DB::table('content_plan_user')
            ->where('content_plan_id', $plan->id)
            ->where('user_id', $user->id)
            ->where('task_role', 'responsible')
            ->exists());

        // --- 0. حماية تحديث تاريخ النشر المخطط (target_date) ---
        if ($request->has('target_date')) {
            $request->validate([
                'target_date' => 'required|date',
            ]);

            // 1. يتقفل التحديث بعد التسليم النهائي للخطة
            $isPlanDelivered = $plan && ($plan->status === 'completed' || !is_null($plan->actual_delivery_date));
            if ($isPlanDelivered) {
                return response()->json([
                    'message' => 'عذراً، تم قفل تعديل تاريخ النشر المخطط نظراً لإتمام التسليم النهائي للخطة.'
                ], 403);
            }

            // 2. السماح فقط للمدير العام والأكونت مانجر
            if (!$isManager && !$isAccountManager) {
                return response()->json([
                    'message' => 'غير مصرح لك. صلاحية تحديث تاريخ النشر المخطط مخصصة للمدير العام أو الأكونت مانجر المسؤول فقط.'
                ], 403);
            }
        }

        // --- 1. قفل المراجعة الذكي (Review Lock-down) ---
        if (!$isManager && $isExecutor) {
            $isDelivered = !is_null($post->delivered_at);
            $isRejected = ($post->review_status === 'مرفوض' || $post->manager_review_status === 'مرفوض');
            $isFullyApproved = ($post->review_status === 'معتمد' && $post->manager_review_status === 'معتمد');

            if ($isDelivered && !$isRejected && !$isFullyApproved) {
                return response()->json([
                    'message' => 'عفواً، المنشور قيد المراجعة حالياً. تم قفل المنشور ولا يمكنك التعديل عليه إلا في حال تم رفضه.'
                ], 403);
            }

            // تطبيق إعداد القفل التلقائي بعد الاعتماد النهائي (auto_lock_on_approval)
            $autoLock = (bool) app(\App\Services\SettingService::class)->get('auto_lock_on_approval', true);
            if ($autoLock && $isFullyApproved) {
                return response()->json([
                    'message' => 'عذراً، تم اعتماد هذا المنشور نهائياً وهو مقفل الآن ضد أي تعديل وفقاً لسياسات المنظومة.'
                ], 403);
            }
        }

        // --- 2. حماية حقول التسليم والتحقق من وجود رابط تسليم فعلي ---
        if ($request->has('delivery_links') || $request->has('delivered_at')) {
            if (!$isManager && !$isExecutor) {
                return response()->json([
                    'message' => 'غير مصرح لك. فقط المنفذ المكلف أو المدير يمكنهم إضافة روابط التسليم.'
                ], 403);
            }
        }

        if ($request->filled('delivered_at')) {
            $effectiveDeliveryLinks = $request->has('delivery_links')
                ? $request->input('delivery_links')
                : $post->delivery_links;

            if (!$this->hasValidDeliveryLinkValue($effectiveDeliveryLinks)) {
                return response()->json([
                    'message' => 'لا يمكن تسجيل تسليم المنشور بدون إرفاق رابط تسليم صالح (يبدأ بـ http) في خانة التسليم.'
                ], 422);
            }
        }

        // --- 2.1. حماية التسليم النهائي للأرشفة (Final Archive Delivery) ---
        if ($request->has('final_delivery_link') || $request->has('final_delivered_at')) {
            // الشرط الأول: متاح فقط لمنفذ المنشور والمدير العام
            if (!$isManager && !$isExecutor) {
                return response()->json([
                    'message' => 'غير مصرح لك. إضافة رابط التسليم النهائي للأرشفة متاح فقط لمنفذ المنشور والمدير العام.'
                ], 403);
            }

            // الشرط الثاني: يجب اعتماد المنشور من القسم والمدير أولاً
            $isFullyApproved = ($post->review_status === 'معتمد' && $post->manager_review_status === 'معتمد');
            if (!$isFullyApproved) {
                return response()->json([
                    'message' => 'لا يمكن إضافة رابط التسليم النهائي للأرشفة إلا بعد موافقة واعتماد القسم والمدير على المنشور.'
                ], 422);
            }

            // الشرط الثالث: إذا تم تأكيد وتثبيت الرابط مسبقاً، التعديل متاح للمدير العام فقط
            $existingFinalLink = trim((string) $post->final_delivery_link);
            if ($existingFinalLink !== '' && !$isManager) {
                if ($request->has('final_delivery_link') && trim((string) $request->final_delivery_link) !== $existingFinalLink) {
                    return response()->json([
                        'message' => 'عذراً، تم تأكيد وتثبيت رابط الأرشفة مسبقاً. التعديل عليه مسموح للمدير فقط.'
                    ], 403);
                }
            }

            // الشرط الرابع: التحقق من الرابط أن يكون رابط مجلد على جوجل درايف
            if ($request->filled('final_delivery_link')) {
                $request->validate([
                    'final_delivery_link' => ['required', 'string', new ValidDriveFolderLink()],
                ]);
            }
        }

        // --- 2.2. التحقق الصارم من أسبقية موعد التسليم الابتدائي عن تاريخ النشر المخطط ---
        $checkTargetDate = $request->input('target_date', $post->target_date);
        $checkDeadline = $request->input('deadline', $post->deadline);

        if ($checkTargetDate && $checkDeadline) {
            $parsedTarget = \Carbon\Carbon::parse($checkTargetDate)->endOfDay();
            $parsedDeadline = \Carbon\Carbon::parse($checkDeadline);

            if ($parsedDeadline->gt($parsedTarget)) {
                return response()->json([
                    'message' => 'عذراً، لا يمكن أن يكون موعد التسليم الابتدائي (' . $parsedDeadline->format('Y-m-d') . ') بعد تاريخ النشر المخطط للمنشور (' . \Carbon\Carbon::parse($checkTargetDate)->format('Y-m-d') . '). يجب تسليم العمل قبل موعد نشره.'
                ], 422);
            }
        }

        // --- 3. حماية والتحقق من روابط النشر ---
        if ($request->has('published_links')) {
            $existingLinks = $post->published_links;
            $hasExistingLinks = is_array($existingLinks) && count(array_filter($existingLinks)) > 0;

            if ($hasExistingLinks && !$isManager) {
                return response()->json([
                    'message' => 'عذراً، الروابط مضافة مسبقاً. التعديل عليها مسموح للمدير فقط لحماية البيانات.'
                ], 403);
            }

            // التحقق من صحة روابط المنصات وأن كل رابط ينتمي لمنصته المحددة
            $incomingLinks = $request->published_links;
            if (is_string($incomingLinks)) {
                $incomingLinks = json_decode($incomingLinks, true) ?? [];
            }

            if (is_array($incomingLinks)) {
                foreach ($incomingLinks as $platform => $url) {
                    if (!empty($url)) {
                        $check = ValidPlatformLink::validateLink($platform, (string) $url);
                        if (!$check['valid']) {
                            return response()->json([
                                'message' => $check['message']
                            ], 422);
                        }
                    }
                }
            }
        }

        // --- 4. حماية النشر ---
        if ($request->has('actual_publish_status') && $request->actual_publish_status === 'تم النشر') {

            if ($post->review_status !== 'معتمد' || $post->manager_review_status !== 'معتمد') {
                return response()->json([
                    'message' => 'لا يمكن نشر المنشور قبل الحصول على موافقة جميع المراجعين واعتماد المدير النهائي.'
                ], 403);
            }

            $links = $request->has('published_links') ? $request->published_links : $post->published_links;
            $links = is_array($links) ? $links : [];

            $platforms = is_array($post->publishing_platform) ? $post->publishing_platform : json_decode($post->publishing_platform, true);
            $platforms = is_array($platforms) ? $platforms : [];

            $missingPlatforms = [];
            foreach ($platforms as $platform) {
                if (!isset($links[$platform]) || trim($links[$platform]) === '') {
                    $missingPlatforms[] = $platform;
                } else {
                    $check = ValidPlatformLink::validateLink($platform, (string) $links[$platform]);
                    if (!$check['valid']) {
                        return response()->json([
                            'message' => $check['message']
                        ], 422);
                    }
                }
            }

            if (count($missingPlatforms) > 0) {
                $missingStr = implode('، ', $missingPlatforms);
                return response()->json([
                    'message' => "لا يمكن إتمام النشر! يرجى إضافة روابط المنصات التالية: {$missingStr}"
                ], 403);
            }
        }

        // --- 5. تجهيز البيانات وتطبيق القفل الذكي ---
        $data = $request->all();

        if ($request->filled('final_delivery_link') && is_null($post->final_delivered_at) && !isset($data['final_delivered_at'])) {
            $data['final_delivered_at'] = now();
        }

        if (isset($data['review_status']) && $data['review_status'] === 'قيد الانتظار') {
            $data['department_approved_at'] = null;
        }
        if (isset($data['manager_review_status']) && $data['manager_review_status'] === 'قيد الانتظار') {
            $data['manager_approved_at'] = null;
        }

        $post->fill($data);

        // 🛡️ إذا قام المستخدم بتعديل موعد التسليم يدوياً، تلغى صفة الترحيل وتنظف التخصيصات حتى لا تتعارض لاحقاً
        $manualDeadlineUpdated = $request->has('deadline') && !$request->has('is_displaced');
        if ($manualDeadlineUpdated) {
            $post->is_displaced = false;
            $post->original_deadline = null;
            $post->displaced_reason = null;
        }

        $changedFields = array_keys($post->getDirty());
        $lockedFields = is_array($post->locked_fields) ? $post->locked_fields : (json_decode($post->locked_fields, true) ?? []);

        if (!$isManager) {
            // استثناء target_date للأكونت مانجر من الحقول المقفولة إذا تم تعيينه
            $lockedToCheck = $lockedFields;
            if ($isAccountManager) {
                $lockedToCheck = array_values(array_diff($lockedFields, ['target_date']));
            }

            $attemptedToChangeLocked = array_intersect($changedFields, $lockedToCheck);

            if (!empty($attemptedToChangeLocked)) {
                return response()->json([
                    'message' => 'عذراً، لا يمكنك التعديل لأن المدير قام بتثبيت واعتماد بعض هذه الحقول مسبقاً 🔒'
                ], 403);
            }
        } else {
            if (!empty($changedFields)) {
                $excludedFromLock = [
                    'review_status',
                    'manager_review_status',
                    'department_approved_at',
                    'manager_approved_at',
                    'actual_publish_status',
                    'delivered_at',
                    'target_date',
                    'final_delivery_link',
                    'final_delivered_at',
                    'is_urgent',
                    'is_displaced',
                    'original_deadline',
                    'displaced_reason',
                    'estimated_hours'
                ];

                $fieldsToLock = array_diff($changedFields, $excludedFromLock);
                $lockedFields = array_values(array_unique(array_merge($lockedFields, $fieldsToLock)));

                $post->locked_fields = $lockedFields;
            }
        }

        // رصد تغيرات الحالات للإشعارات
        $wasDelivered = !is_null($post->getOriginal('delivered_at'));
        $isDeliveredNow = !is_null($post->delivered_at);
        $shouldNotifyDelivery = !$wasDelivered && $isDeliveredNow;

        $wasManagerRejected = $post->getOriginal('manager_review_status') === 'مرفوض';
        $isManagerRejecting = $post->manager_review_status === 'مرفوض';
        $shouldNotifyRejection = !$wasManagerRejected && $isManagerRejecting;

        $wasManagerApproved = $post->getOriginal('manager_review_status') === 'معتمد';
        $isManagerApproved = $post->manager_review_status === 'معتمد';
        $shouldNotifyApproval = !$wasManagerApproved && $isManagerApproved;

        $wasPublished = $post->getOriginal('actual_publish_status') === 'تم النشر';
        $isPublished = $post->actual_publish_status === 'تم النشر';
        $shouldNotifyPublish = !$wasPublished && $isPublished;

        $wasUrgent = (bool) $post->getOriginal('is_urgent');
        $isUrgentNow = (bool) $post->is_urgent;

        $oldDesignerId = $post->getOriginal('designer_id');
        $newDesignerId = $post->designer_id;

        $oldDeadline = $post->getOriginal('deadline');
        $newDeadline = $post->deadline;

        $oldTargetDate = $post->getOriginal('target_date');
        $newTargetDate = $post->target_date;

        $dateChanged = ($oldDeadline != $newDeadline) || ($oldTargetDate != $newTargetDate);
        $designerChanged = ($oldDesignerId != $newDesignerId);
        $hoursOrTypeChanged = $post->isDirty('estimated_hours') || $post->isDirty('post_type');

        // --- 6. حفظ التعديلات نهائياً ---
        $post->save();

        // --- 6.1. تنظيف ومواءمة تخصيصات الساعات مع التعديلات ---
        $workloadService = app(\App\Services\WorkloadCascadingService::class);
        if ($manualDeadlineUpdated) {
            $workloadService->clearAllAllocations('plan_post', $post->id);
        }
        if ($designerChanged && $oldDesignerId) {
            $workloadService->clearAllAllocations('plan_post', $post->id, (int) $oldDesignerId);
            if ($post->is_displaced && !$manualDeadlineUpdated) {
                $post->is_displaced = false;
                $post->displaced_reason = null;
                $post->saveQuietly();
            }
        }
        if ($hoursOrTypeChanged && $newDesignerId) {
            $workloadService->reconcileEstimatedHours('plan_post', $post->id, (int) $newDesignerId, $workloadService->getPostEstimatedHours($post));
        }

        // --- 6.2. محرك الترحيل التلقائي للطوارئ والإرجاع الذكي الشامل ---
        $displacedItems = [];
        $rolledBackItems = [];
        $cascadeWarning = null;

        $postTitle = $post->post_type ? "منشور {$post->post_type}" : "منشور خطة #{$post->id}";
        $urgentDate = $post->deadline ? \Carbon\Carbon::parse($post->deadline) : ($post->target_date ? \Carbon\Carbon::parse($post->target_date) : now());

        // أ) عند تفعيل حالة الطوارئ لمنشور جديد أو غير عاجل سابقاً
        if (!$wasUrgent && $isUrgentNow) {
            if ($newDesignerId) {
                try {
                    $cascadeResult = $workloadService->autoCascadeWorkload((int) $newDesignerId, $urgentDate, $post, $postTitle);
                    $displacedItems = $cascadeResult['displaced_items'] ?? (is_array($cascadeResult) ? $cascadeResult : []);
                    $cascadeWarning = $cascadeResult['warning'] ?? null;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoCascadeWorkload for post {$post->id}: " . $e->getMessage());
                }
            }
        }
        // ب) عند إلغاء تفعيل حالة الطوارئ أو تسليم المنشور العاجل بنجاح
        elseif (($wasUrgent && !$isUrgentNow) || ($isUrgentNow && ($shouldNotifyDelivery || $shouldNotifyPublish))) {
            $designerToRollback = $newDesignerId ?: $oldDesignerId;
            if ($designerToRollback) {
                try {
                    $rollbackResult = $workloadService->autoRollbackWorkload((int) $designerToRollback, $post, $postTitle);
                    $rolledBackItems = $rollbackResult['rolled_back_items'] ?? [];
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoRollbackWorkload for post {$post->id}: " . $e->getMessage());
                }
            }
        }
        // جـ) إذا كان المنشور عاجلاً بالفعل وتغير المصمم أو التاريخ
        elseif ($wasUrgent && $isUrgentNow && ($designerChanged || $dateChanged)) {
            if ($designerChanged && $oldDesignerId) {
                try {
                    $rollbackResult = $workloadService->autoRollbackWorkload((int) $oldDesignerId, $post, $postTitle);
                    $rolledBackItems = array_merge($rolledBackItems, $rollbackResult['rolled_back_items'] ?? []);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoRollbackWorkload on designer change for post {$post->id}: " . $e->getMessage());
                }
            } elseif ($dateChanged && $newDesignerId) {
                try {
                    $rollbackResult = $workloadService->autoRollbackWorkload((int) $newDesignerId, $post, $postTitle);
                    $rolledBackItems = array_merge($rolledBackItems, $rollbackResult['rolled_back_items'] ?? []);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoRollbackWorkload on date change for post {$post->id}: " . $e->getMessage());
                }
            }

            if ($newDesignerId) {
                try {
                    $cascadeResult = $workloadService->autoCascadeWorkload((int) $newDesignerId, $urgentDate, $post, $postTitle);
                    $displacedItems = array_merge($displacedItems, $cascadeResult['displaced_items'] ?? []);
                    $cascadeWarning = $cascadeResult['warning'] ?? null;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error("Error in autoCascadeWorkload on urgent update for post {$post->id}: " . $e->getMessage());
                }
            }
        }

        // جلب معرف الخطة لتوجيه الإشعار الصحيح
        $post->loadMissing('contentPlan');
        $planId = $post->content_plan_id ?? ($post->contentPlan ? $post->contentPlan->id : null);
        $planUrl = $planId ? "/plan-board/{$planId}" : "/plan-contents";

        // --- 7. الإشعارات وتوليد حمولة الواتساب ---
        $whatsappPayload = null;
        $templateService = app(\App\Services\NotificationTemplateService::class);

        if ($shouldNotifyDelivery) {
            $whatsappPayload = $this->generateWhatsAppPayload('delivered', $post);

            // 🔔 إشعار: تسليم بوست للمراجعة (للمديرين)
            $templateData = $this->getPostTemplateData($post, 'delivered');
            $title = $templateService->renderTitle('post_delivered', $templateData) ?? 'بوست بانتظار المراجعة ⏳';
            $body = $templateService->render('post_delivered', $templateData, false) ?? "تم تسليم بوست جديد للمراجعة بتاريخ {$this->formatTargetDate($post->target_date)}.";

            $managers = User::where('role', 'manager')->get();
            Notification::send($managers, new SystemNotification([
                'title' => $title,
                'body' => $body,
                'url' => $planUrl,
                'icon' => 'clock'
            ]));

        } elseif ($shouldNotifyRejection) {
            $targetUserIds = [];

            if ($post->designer_id) $targetUserIds[] = $post->designer_id;

            $reviewers = is_array($post->reviewer_ids) ? $post->reviewer_ids : (json_decode($post->reviewer_ids, true) ?? []);
            if (is_array($reviewers)) {
                $targetUserIds = array_merge($targetUserIds, $reviewers);
            }

            if ($post->responsible_id) {
                $targetUserIds[] = $post->responsible_id;
            } else if ($post->contentPlan && $post->contentPlan->responsible_id) {
                $targetUserIds[] = $post->contentPlan->responsible_id;
            }

            $targetUserIds = array_unique(array_filter($targetUserIds));

            $phoneNumbers = User::whereIn('id', $targetUserIds)
                ->whereNotNull('phone')
                ->pluck('phone')
                ->unique()
                ->toArray();

            $whatsappPayload = $this->generateWhatsAppPayload('rejected', $post, $phoneNumbers);

            // 🔔 إشعار: رفض البوست وطلب التعديل (للمعنيين بالبوست)
            $templateData = $this->getPostTemplateData($post, 'rejected');
            $title = $templateService->renderTitle('post_rejected', $templateData) ?? 'تعديلات مطلوبة على البوست ⚠️';
            $body = $templateService->render('post_rejected', $templateData, false) ?? "تم رفض البوست الخاص بتاريخ {$this->formatTargetDate($post->target_date)}، يرجى التعديل.";

            $usersToNotify = User::whereIn('id', $targetUserIds)->get();
            Notification::send($usersToNotify, new SystemNotification([
                'title' => $title,
                'body' => $body,
                'url' => $planUrl,
                'icon' => 'exclamation-circle'
            ]));
        } 
        
        if ($shouldNotifyApproval) {
            // 🔔 إشعار: اعتماد البوست (للمصمم / المنفذ)
            if ($post->designer_id) {
                $designer = User::find($post->designer_id);
                if ($designer) {
                    $templateData = $this->getPostTemplateData($post, 'department_approved');
                    $title = $templateService->renderTitle('post_department_approved', $templateData) ?? 'تم اعتماد البوست ✅';
                    $body = $templateService->render('post_department_approved', $templateData, false) ?? "تم اعتماد البوست الخاص بتاريخ {$this->formatTargetDate($post->target_date)} وهو جاهز للنشر.";

                    Notification::send($designer, new SystemNotification([
                        'title' => $title,
                        'body' => $body,
                        'url' => $planUrl,
                        'icon' => 'check-circle'
                    ]));
                }
            }
        }

        if ($shouldNotifyPublish) {
            // 🔔 إشعار: نشر البوست (للمديرين)
            $managers = User::where('role', 'manager')->get();
            Notification::send($managers, new SystemNotification([
                'title' => 'تم نشر البوست بنجاح 🚀',
                'body' => "تم نشر البوست الخاص بتاريخ {$this->formatTargetDate($post->target_date)} على المنصات المطلوبة.",
                'url' => $planUrl,
                'icon' => 'rocket'
            ]));
        }

        // تنظيف حالة التشفيت بعد توليد الإشعارات لضمان ظهور الموعد الفعلي المرحّل في رسائل التسليم
        if ($shouldNotifyDelivery || $shouldNotifyPublish || $post->final_delivered_at) {
            $workloadService->cleanupCompletedTaskShiftState('plan_post', $post->id);
        }

        return response()->json([
            'message' => 'تم الحفظ',
            'data' => $post,
            'displaced_items' => $displacedItems ?? [],
            'cascade_warning' => $cascadeWarning ?? null,
            'rolled_back_items' => $rolledBackItems ?? [],
            'whatsapp_payload' => $whatsappPayload
        ]);
    }

    // 2. دالة المراجعة المزدوجة (إجماع المراجعين + المدير)
    public function review(Request $request, PlanPost $post)
    {
        $request->validate([
            'review_type' => 'required|in:reviewer,manager',
            'status' => 'required|in:معتمد,مرفوض',
            'reason' => 'required_if:status,مرفوض|nullable|string|max:1000'
        ]);

        $user = auth()->user();
        $userId = $user->id;

        $isManager = $user->role->value === 'manager';

        // ==========================================
        // ---- مسار مراجعة المدير (الاعتماد النهائي)
        // ==========================================
        if ($request->review_type == 'manager') {
            if (!$isManager) {
                return response()->json(['message' => 'غير مصرح لك. هذه المراجعة خاصة بالمدير فقط.'], 403);
            }

            // تطبيق إلزامية مراجعة رئيس/مراجعي القسم المعني أولاً (require_dept_review_first)
            $requireDeptFirst = (bool) app(\App\Services\SettingService::class)->get('require_dept_review_first', true);
            if ($requireDeptFirst && $request->status == 'معتمد' && $post->review_status !== 'معتمد') {
                return response()->json([
                    'message' => 'عذراً، سياسة المنظومة تلزم باعتماد رئيس ومراجعي القسم المعني أولاً قبل الاعتماد الإداري النهائي.'
                ], 422);
            }

            if ($request->status == 'مرفوض') {
                $history = $post->manager_rejection_history ?? [];
                $history[] = [
                    'reason' => $request->reason,
                    'date' => now()->format('Y-m-d H:i:s'),
                    'reviewer_name' => $user->name ?? 'المدير'
                ];
                $post->update([
                    'manager_review_status' => 'مرفوض',
                    'manager_rejection_history' => $history,
                    'manager_approved_at' => null
                ]);
            } else {
                $post->update([
                    'manager_review_status' => 'معتمد',
                    'manager_approved_at' => now()
                ]);
            }
        }

        // ==========================================
        // ---- مسار مراجعة القسم (تعدد المراجعين)
        // ==========================================
        else {
            $reviewerIds = $post->reviewer_ids ?? [];

            $isReviewer = in_array($userId, $reviewerIds);

            if (!$isReviewer && !$isManager) {
                return response()->json(['message' => 'غير مصرح لك. لست ضمن قائمة المراجعين لهذا المنشور.'], 403);
            }

            $statuses = $post->reviewers_statuses ?? [];

            // --- حالة الرفض ---
            if ($request->status == 'مرفوض') {
                $statuses[$userId] = 'مرفوض';

                $history = $post->rejection_history ?? [];
                $history[] = [
                    'reason' => $request->reason,
                    'date' => now()->format('Y-m-d H:i:s'),
                    'reviewer_name' => $user->name ?? 'المراجع'
                ];

                $post->update([
                    'reviewers_statuses' => $statuses,
                    'review_status' => 'مرفوض',
                    'rejection_history' => $history,
                    'department_approved_at' => null
                ]);
            }
            // --- حالة الموافقة ---
            else {
                $statuses[$userId] = 'معتمد';

                if ($isManager && !$isReviewer) {
                    $post->update([
                        'reviewers_statuses' => $statuses,
                        'review_status' => 'معتمد',
                        'department_approved_at' => now()
                    ]);
                } else {
                    $allApproved = true;
                    if (count($reviewerIds) === 0) {
                        $allApproved = false;
                    } else {
                        foreach ($reviewerIds as $rId) {
                            if (!isset($statuses[$rId]) || $statuses[$rId] !== 'معتمد') {
                                $allApproved = false;
                                break;
                            }
                        }
                    }

                    $post->update([
                        'reviewers_statuses' => $statuses,
                        'review_status' => $allApproved ? 'معتمد' : 'قيد الانتظار',
                        'department_approved_at' => $allApproved ? now() : null
                    ]);
                }
            }
        }

        // جلب الخطة لتوجيه رابط الإشعار
        $post->loadMissing('contentPlan');
        $planId = $post->content_plan_id ?? ($post->contentPlan ? $post->contentPlan->id : null);
        $planUrl = $planId ? "/plan-board/{$planId}" : "/plan-contents";

        // --- توليد إشعارات النظام والواتساب بناءً على النتيجة النهائية للعملية ---
        $whatsappPayload = null;
        $templateService = app(\App\Services\NotificationTemplateService::class);

        if ($request->status === 'مرفوض') {
            $whatsappPayload = $this->generateWhatsAppPayload('rejected', $post);
            
            // 🔔 إشعار: تم رفض البوست (للمصمم)
            if ($post->designer_id) {
                $designer = User::find($post->designer_id);
                if ($designer) {
                    $templateData = $this->getPostTemplateData($post, 'rejected');
                    $title = $templateService->renderTitle('post_rejected', $templateData) ?? 'تم رفض البوست ⚠️';
                    $body = $templateService->render('post_rejected', $templateData, false) ?? "تم رفض البوست الخاص بك لتاريخ {$this->formatTargetDate($post->target_date)}، يرجى مراجعة الملاحظات وتعديله.";

                    Notification::send($designer, new SystemNotification([
                        'title' => $title,
                        'body' => $body,
                        'url' => $planUrl,
                        'icon' => 'exclamation-circle'
                    ]));
                }
            }
        } else {
            if ($request->review_type == 'manager' && $post->manager_review_status === 'معتمد') {
                $whatsappPayload = $this->generateWhatsAppPayload('manager_approved', $post);
                
                // 🔔 إشعار: اعتماد نهائي من المدير (للمصمم)
                if ($post->designer_id) {
                    $designer = User::find($post->designer_id);
                    if ($designer) {
                        $templateData = $this->getPostTemplateData($post, 'manager_approved');
                        $title = $templateService->renderTitle('post_manager_approved', $templateData) ?? 'اعتماد نهائي للبوست ✅';
                        $body = $templateService->render('post_manager_approved', $templateData, false) ?? "تم الاعتماد النهائي للبوست بتاريخ {$this->formatTargetDate($post->target_date)} من قبل المدير.";

                        Notification::send($designer, new SystemNotification([
                            'title' => $title,
                            'body' => $body,
                            'url' => $planUrl,
                            'icon' => 'check-circle'
                        ]));
                    }
                }
            } elseif ($request->review_type == 'reviewer' && $post->review_status === 'معتمد') {
                $whatsappPayload = $this->generateWhatsAppPayload('department_approved', $post);
                
                // 🔔 إشعار: إجماع القسم واكتمال المراجعة (للمديرين)
                $templateData = $this->getPostTemplateData($post, 'department_approved');
                $title = $templateService->renderTitle('post_department_approved', $templateData) ?? 'بوست جاهز للاعتماد النهائي ⏳';
                $body = $templateService->render('post_department_approved', $templateData, false) ?? "تم اعتماد البوست بتاريخ {$this->formatTargetDate($post->target_date)} من قبل القسم وهو بانتظار مراجعتك النهائية.";

                $managers = User::where('role', 'manager')->get();
                Notification::send($managers, new SystemNotification([
                    'title' => $title,
                    'body' => $body,
                    'url' => $planUrl,
                    'icon' => 'clock'
                ]));
            }
        }

        return response()->json([
            'message' => 'تم تسجيل المراجعة بنجاح.',
            'data' => $post,
            'whatsapp_payload' => $whatsappPayload
        ]);
    }

    // 3. دالة إعادة الإرسال للمراجعة بعد الرفض والتعديل
    public function resubmit(Request $request, PlanPost $post)
    {
        $user = auth()->user();
        $isManager = $user->role->value === 'manager';
        $isExecutor = $user->id == $post->designer_id;

        if (!$isManager && !$isExecutor) {
            return response()->json([
                'message' => 'غير مصرح لك. فقط المنفذ المكلف بهذا المنشور أو المدير يمكنهم إعادة الإرسال.'
            ], 403);
        }

        $effectiveDeliveryLinks = $request->has('delivery_links')
            ? $request->input('delivery_links')
            : $post->delivery_links;

        if (!$this->hasValidDeliveryLinkValue($effectiveDeliveryLinks)) {
            return response()->json([
                'message' => 'لا يمكن إعادة إرسال المنشور للمراجعة بدون إرفاق رابط تسليم صالح (يبدأ بـ http).'
            ], 422);
        }

        $lockedFields = is_array($post->locked_fields) ? $post->locked_fields : (json_decode($post->locked_fields, true) ?? []);
        if (
            !$isManager
            && $request->has('delivery_links')
            && in_array('delivery_links', $lockedFields, true)
            && trim((string) $request->input('delivery_links')) !== trim((string) $post->delivery_links)
        ) {
            return response()->json([
                'message' => 'عذراً، لا يمكنك تعديل رابط التسليم لأنه مقفل ومثبت من قِبل المدير 🔒'
            ], 403);
        }

        $updateData = [
            'delivered_at' => now(),
            'review_status' => 'قيد الانتظار',
            'manager_review_status' => 'قيد الانتظار',
            'reviewers_statuses' => [],
            'department_approved_at' => null,
            'manager_approved_at' => null,
        ];
        if ($request->filled('delivery_links')) {
            $updateData['delivery_links'] = $request->input('delivery_links');
        }

        $post->update($updateData);

        $whatsappPayload = $this->generateWhatsAppPayload('resubmitted', $post);

        // جلب الخطة لتوجيه رابط الإشعار
        $post->loadMissing('contentPlan');
        $planId = $post->content_plan_id ?? ($post->contentPlan ? $post->contentPlan->id : null);
        $planUrl = $planId ? "/plan-board/{$planId}" : "/plan-contents";

        // 🔔 إشعار: إعادة تسليم بوست للمراجعة (للمديرين والمراجعين)
        $targetUserIds = is_array($post->reviewer_ids) ? $post->reviewer_ids : (json_decode($post->reviewer_ids, true) ?? []);
        
        $usersToNotify = User::whereIn('id', $targetUserIds)
                             ->orWhere('role', 'manager')
                             ->get()
                             ->unique('id'); // منع التكرار إذا كان المراجع هو نفسه مدير

        $templateData = $this->getPostTemplateData($post, 'resubmitted');
        $templateService = app(\App\Services\NotificationTemplateService::class);
        $title = $templateService->renderTitle('post_resubmitted', $templateData) ?? 'إعادة تسليم بوست 🔄';
        $body = $templateService->render('post_resubmitted', $templateData, false) ?? "تم تعديل وإعادة تسليم البوست الخاص بتاريخ {$this->formatTargetDate($post->target_date)} للمراجعة.";

        Notification::send($usersToNotify, new SystemNotification([
            'title' => $title,
            'body' => $body,
            'url' => $planUrl,
            'icon' => 'refresh'
        ]));

        return response()->json([
            'message' => 'تمت إعادة إرسال المنشور للمراجعة بنجاح.',
            'data' => $post,
            'whatsapp_payload' => $whatsappPayload
        ]);
    }

    // دالة بدء التنفيذ (التكليف) والتحقق الديناميكي من اكتمال الـ Brief
    public function startExecution(Request $request, PlanPost $post)
    {
        $user = auth()->user();
        $isManager = $user->role->value === 'manager';

        // 1. التحقق مما إذا كان المستخدم هو مسئول الخطة
        $isResponsible = DB::table('content_plan_user')
            ->where('content_plan_id', $post->content_plan_id)
            ->where('user_id', $user->id)
            ->where('task_role', 'responsible')
            ->exists();

        if (!$isManager && !$isResponsible) {
            return response()->json([
                'message' => 'غير مصرح لك. فقط مسئول الخطة أو المدير يمكنهم تكليف المنفذ.'
            ], 403);
        }

        if (empty($post->designer_id)) {
            return response()->json([
                'message' => 'لا يمكن بدء العمل قبل اختيار "المنفذ" أولاً.'
            ], 422);
        }

        // 2. تحميل الخطة والعميل لجلب إعدادات الحقول الإلزامية الخاصة بها ولاستخدامها في الإشعارات
        $post->loadMissing('contentPlan.client');
        $plan = $post->contentPlan;

        // 3. القائمة الرئيسية الشاملة لكل حقول الـ Brief (Master List)
        $allPossibleFields = [
            'reviewer_ids' => 'المراجعين',
            'deadline' => 'الديدلاين',
            'finance_status' => 'موقف التمويل',
            'publishing_platform' => 'منصة النشر',
            'post_type' => 'نوع المنشور',
            'objective' => 'الهدف',
            'detailed_idea' => 'شرح الفكرة تفصيلياً',
            'caption' => 'Caption',
            'tov' => 'TOV',
            'call_to_action' => 'Call to Action',
            'hashtags' => 'Hashtag'
        ];

        // 4. تحديد الحقول المطلوبة (Dynamic Validation Logic)
        $activeRequiredFields = [];
        $planSettings = $plan->required_brief_fields;

        if (is_null($planSettings)) {
            // الوضع الافتراضي: إذا لم يتم تخصيص إعدادات، نطلب جميع الحقول
            $activeRequiredFields = $allPossibleFields;
        } else {
            // الوضع المخصص: نطلب فقط الحقول التي اختارها العميل في المصفوفة
            foreach ($planSettings as $key) {
                if (array_key_exists($key, $allPossibleFields)) {
                    $activeRequiredFields[$key] = $allPossibleFields[$key];
                }
            }
        }

        // 5. حلقة التحقق (Validation Loop)
        $missingFields = [];
        foreach ($activeRequiredFields as $field => $label) {
            // التحقق من المصفوفات (مثل المراجعين)
            if (is_array($post->$field)) {
                if (count($post->$field) === 0) {
                    $missingFields[] = $label;
                }
            }
            // التحقق من النصوص العادية
            elseif (empty(trim($post->$field ?? ''))) {
                $missingFields[] = $label;
            }
        }

        // 6. إذا كان هناك حقول ناقصة، نرفض العملية
        if (count($missingFields) > 0) {
            $missingString = implode('، ', $missingFields);
            return response()->json([
                'message' => 'لا يمكن بدء العمل قبل استكمال الـ Brief. الحقول الناقصة: ' . $missingString
            ], 422);
        }

        // 7. نجاح التكليف
        $post->update(['execution_started_at' => now()]);

        // --- 🔔 إشعار: تكليف المنفذ ببدء العمل ---
        if ($post->designer_id) {
            $designer = User::find($post->designer_id);
            if ($designer) {
                $clientName = $plan && $plan->client ? $plan->client->name : 'العميل';
                $templateData = $this->getPostTemplateData($post, 'execution_started');
                $templateService = app(\App\Services\NotificationTemplateService::class);
                $title = $templateService->renderTitle('post_execution_started', $templateData) ?? 'تم تكليفك ببوست جديد 🚀';
                $body = $templateService->render('post_execution_started', $templateData, false) ?? "تم إعطاء إشارة البدء لك لتنفيذ بوست بتاريخ {$this->formatTargetDate($post->target_date)} الخاص بـ {$clientName}.";
                
                Notification::send($designer, new SystemNotification([
                    'title' => $title,
                    'body' => $body,
                    'url' => "/plan-board/{$plan->id}",
                    'icon' => 'play'
                ]));
            }
        }

        $whatsappPayload = $this->generateWhatsAppPayload('execution_started', $post);

        return response()->json([
            'message' => 'تم إعطاء إشارة البدء للمنفذ بنجاح 🚀',
            'data' => $post,
            'whatsapp_payload' => $whatsappPayload
        ]);
    }


    /**
     * تجهيز مصفوفة بيانات المتغيرات الشاملة لقوالب المنشورات
     */
    private function getPostTemplateData(PlanPost $post, ?string $event = null, array $extra = []): array
    {
        $post->loadMissing('contentPlan.client');
        $client = $post->contentPlan?->client;
        $clientName = $client?->name ?? 'العميل';
        $planName = $post->contentPlan?->name ?? 'غير محدد';
        $postType = $post->post_type ?? 'غير محدد';

        $plannedDate = $post->target_date ?? $post->deadline;
        $plannedDateStr = 'غير محدد';
        if ($plannedDate) {
            $plannedDateStr = is_string($plannedDate) ? $plannedDate : $plannedDate->format('Y-m-d');
        }

        $designer = $post->designer_id ? User::find($post->designer_id) : null;
        $designerName = $designer?->name ?? 'الزميل المنفذ';

        $lastRejection = '';
        $reviewerName = auth()->user()?->name ?? 'المراجع';
        $managerHistory = is_array($post->manager_rejection_history) ? $post->manager_rejection_history : [];
        $reviewerHistory = is_array($post->rejection_history) ? $post->rejection_history : [];
        if (count($managerHistory) > 0) {
            $lastItem = end($managerHistory);
            $lastRejection = is_array($lastItem) ? ($lastItem['reason'] ?? $lastItem['note'] ?? '') : (string)$lastItem;
            $reviewerName = is_array($lastItem) ? ($lastItem['reviewer_name'] ?? 'المدير') : 'المدير';
        } elseif (count($reviewerHistory) > 0) {
            $lastItem = end($reviewerHistory);
            $lastRejection = is_array($lastItem) ? ($lastItem['reason'] ?? $lastItem['note'] ?? '') : (string)$lastItem;
            $reviewerName = is_array($lastItem) ? ($lastItem['reviewer_name'] ?? 'المراجع') : 'المراجع';
        }

        $deliveryLinks = $post->delivery_links ?: ($post->reference_link ?: 'غير محدد');
        $planId = $post->content_plan_id ?? ($post->contentPlan ? $post->contentPlan->id : null);
        $planUrl = $planId ? url("/plan-board/{$planId}") : url("/content-plans");

        $completedAt = in_array($event, ['delivered', 'resubmitted', 'department_approved', 'manager_approved'], true)
            ? ($post->delivered_at ?? now())
            : null;
        $rawDeadline = $post->deadline ?? $post->target_date;
        $timeData = app(\App\Services\NotificationDeadlineFormatter::class)->forDeadline($rawDeadline, [
            'source_type' => 'plan_post',
            'source_id' => $post->id,
            'user' => $designer,
            'original_deadline' => $post->original_deadline,
            'is_displaced' => (bool)$post->is_displaced,
            'displaced_reason' => $post->displaced_reason,
            'completed_at' => $completedAt,
        ]);

        return array_merge([
            // أسماء المنفذ والمصمم
            'designer_name' => $designerName,
            'employee_name' => $designerName,
            'assignee_name' => $designerName,
            'user_name' => $designerName,

            // المراجع والمدير
            'reviewer_name' => $reviewerName,
            'manager_name' => auth()->user()?->name ?? 'المدير',

            // بيانات الخطة والمنشور والوقت
            'client_name' => $clientName,
            'plan_name' => $planName,
            'post_type' => $postType,
            'target_date' => $plannedDateStr,
            'planned_date' => $plannedDateStr,
            'deadline' => $timeData['deadline'],
            'time_remaining' => $timeData['time_remaining'],
            'deadline_status' => $timeData['deadline_status'],
            'shift_note' => $timeData['shift_note'],
            'sent_at' => $timeData['sent_at'],

            // الروابط
            'delivery_links' => $deliveryLinks,
            'reference_link' => $post->reference_link ?: '',
            'link' => $planUrl,
            'plan_url' => $planUrl,

            // الملاحظات وأسباب الرفض
            'rejection_notes' => $lastRejection ?: 'يرجى مراجعة سجل الرفض باللوحة',
            'rejection_reason' => $lastRejection ?: 'يرجى مراجعة سجل الرفض باللوحة',
            'notes' => $lastRejection ?: '',
        ], $extra);
    }

    // ==========================================
    // ---- دالة تجهيز إشعارات الواتساب (WhatsApp Payload)
    // ==========================================
    private function generateWhatsAppPayload($event, PlanPost $post, $phoneNumbers = null)
    {
        $templateKey = match ($event) {
            'execution_started' => 'post_execution_started',
            'delivered' => 'post_delivered',
            'rejected' => 'post_rejected',
            'resubmitted' => 'post_resubmitted',
            'department_approved' => 'post_department_approved',
            'manager_approved' => 'post_manager_approved',
            default => null
        };

        $templateService = app(\App\Services\NotificationTemplateService::class);
        if ($templateKey) {
            $template = $templateService->getTemplate($templateKey);
            if ($template && !$template->is_enabled) {
                // القالب معطل صراحة من المدير
                return null;
            }
        }

        $payload = [
            'message' => '',
            'recipients' => [],
            'manager_phone' => null
        ];

        // 1. جلب رقم المدير (لاستخدامه كـ CC دائماً)
        $manager = \App\Models\User::where('role', 'manager')->first();
        if ($manager && $manager->phone) {
            $payload['manager_phone'] = $manager->phone;
        }

        // --- استعلامات مساعدة ---
        $designer = \App\Models\User::find($post->designer_id);

        $responsibleRecord = \Illuminate\Support\Facades\DB::table('content_plan_user')
            ->where('content_plan_id', $post->content_plan_id)
            ->where('task_role', 'responsible')
            ->first();
        $responsibleUser = $responsibleRecord ? \App\Models\User::find($responsibleRecord->user_id) : null;

        $templateData = $this->getPostTemplateData($post, $event);

        if ($templateKey) {
            $rendered = $templateService->render($templateKey, $templateData, true);
            if (!empty($rendered)) {
                $payload['message'] = $rendered;
            }
        }

        // تجهيز البديل الكلاسيكي في حال عدم وجود قالب
        $planName = $templateData['plan_name'];
        $postType = $templateData['post_type'];
        $plannedDateStr = $templateData['target_date'];
        $postContext = "\n\n📌 *تفاصيل المنشور:*\n";
        $postContext .= "▪️ الخطة: {$planName}\n";
        $postContext .= "▪️ النوع: {$postType}\n";
        $postContext .= "▪️ الموعد المخطط: {$plannedDateStr}\n";
        if (($templateData['deadline'] ?? 'غير محدد') !== 'غير محدد') {
            $postContext .= "▪️ الديدلاين: {$templateData['deadline']} ({$templateData['time_remaining']})\n";
        }
        $postContext .= "\n";

        // 2. صياغة الرسالة وتحديد المستلمين بناءً على الحدث
        switch ($event) {
            case 'execution_started':
                if (empty($payload['message'])) {
                    $payload['message'] = "🚀 *تكليف بمهمة جديدة*\nمرحباً {$designer?->name}،\nتم تكليفك بمنشور جديد وبدأ احتساب وقت التنفيذ." . $postContext . "يرجى مراجعة لوحة العمل للبدء.";
                }
                if ($designer && $designer->phone) {
                    $payload['recipients'][] = ['name' => $designer->name, 'phone' => $designer->phone, 'role' => 'المنفذ'];
                }
                break;

            case 'delivered':
                $reviewers = \App\Models\User::whereIn('id', is_array($post->reviewer_ids) ? $post->reviewer_ids : (json_decode($post->reviewer_ids, true) ?? []))->get();
                if (empty($payload['message'])) {
                    $payload['message'] = "✅ *طلب مراجعة منشور*\nمرحباً،\nقام المنفذ بتسليم المنشور وهو جاهز الآن لمراجعتك." . $postContext . "*روابط التسليم:* {$post->delivery_links}";
                }
                foreach ($reviewers as $rev) {
                    if ($rev->phone) {
                        $payload['recipients'][] = ['name' => $rev->name, 'phone' => $rev->phone, 'role' => 'المراجع'];
                    }
                }
                break;

            case 'rejected':
                if (empty($payload['message'])) {
                    $payload['message'] = "❌ *تنبيه رفض منشور*\nمرحباً،\nعذراً، تم رفض المنشور من قِبل المدير وإعادته لتصحيح الملاحظات." . $postContext . "يرجى من الأطراف المعنية (المنفذ والمراجعين) الاطلاع على (سجل الرفض) في اللوحة للبدء في التعديل فوراً.";
                }

                $notifiedIds = [];
                if ($designer && $designer->phone) {
                    $payload['recipients'][] = ['name' => $designer->name, 'phone' => $designer->phone, 'role' => 'المنفذ'];
                    $notifiedIds[] = $designer->id;
                }

                $reviewerIds = is_array($post->reviewer_ids) ? $post->reviewer_ids : (json_decode($post->reviewer_ids, true) ?? []);
                if (count($reviewerIds) > 0) {
                    $reviewers = \App\Models\User::whereIn('id', $reviewerIds)->get();
                    foreach ($reviewers as $rev) {
                        if ($rev->phone && !in_array($rev->id, $notifiedIds)) {
                            $payload['recipients'][] = ['name' => $rev->name, 'phone' => $rev->phone, 'role' => 'المراجع'];
                            $notifiedIds[] = $rev->id;
                        }
                    }
                }

                if ($responsibleUser && $responsibleUser->phone && !in_array($responsibleUser->id, $notifiedIds)) {
                    $payload['recipients'][] = ['name' => $responsibleUser->name, 'phone' => $responsibleUser->phone, 'role' => 'مسئول الخطة'];
                }
                break;

            case 'resubmitted':
                $reviewers = \App\Models\User::whereIn('id', is_array($post->reviewer_ids) ? $post->reviewer_ids : (json_decode($post->reviewer_ids, true) ?? []))->get();
                if (empty($payload['message'])) {
                    $payload['message'] = "🔄 *إعادة إرسال للمراجعة*\nمرحباً،\nقام المنفذ بتصحيح الملاحظات وإعادة إرسال المنشور لمراجعته من جديد." . $postContext . "*روابط التسليم:* {$post->delivery_links}";
                }
                foreach ($reviewers as $rev) {
                    if ($rev->phone) {
                        $payload['recipients'][] = ['name' => $rev->name, 'phone' => $rev->phone, 'role' => 'المراجع'];
                    }
                }
                break;

            case 'department_approved':
                if (empty($payload['message'])) {
                    $payload['message'] = "🎉 *تمت الموافقة المبدئية*\nمرحباً،\nتمت الموافقة على المنشور من قبل جميع المراجعين (موافقة القسم). وهو الآن في انتظار الاعتماد النهائي من المدير." . $postContext . "عمل رائع! 👏";
                }
                if ($designer && $designer->phone) {
                    $payload['recipients'][] = ['name' => $designer->name, 'phone' => $designer->phone, 'role' => 'المنفذ'];
                }
                if ($responsibleUser && $responsibleUser->phone && $responsibleUser->id !== $designer?->id) {
                    $payload['recipients'][] = ['name' => $responsibleUser->name, 'phone' => $responsibleUser->phone, 'role' => 'مسئول الخطة'];
                }
                break;

            case 'manager_approved':
                if (empty($payload['message'])) {
                    $payload['message'] = "🌟 *تم الاعتماد النهائي*\nمرحباً،\nتم اعتماد المنشور نهائياً من قبل المدير وهو جاهز للنشر أو الجدولة." . $postContext . "تسلم إيديكم جميعاً! 🚀";
                }
                if ($designer && $designer->phone) {
                    $payload['recipients'][] = ['name' => $designer->name, 'phone' => $designer->phone, 'role' => 'المنفذ'];
                }
                if ($responsibleUser && $responsibleUser->phone && $responsibleUser->id !== $designer?->id) {
                    $payload['recipients'][] = ['name' => $responsibleUser->name, 'phone' => $responsibleUser->phone, 'role' => 'مسئول الخطة'];
                }
                break;
        }

        if (empty($payload['message'])) {
            return null;
        }

        return $payload;
    }


    // ==========================================
    // ---- دالة جلب مهام الموظفين (Workspace) مع الفلاتر الذكية والشارات
    // ==========================================
    public function getUserTasks(Request $request)
    {
        $user = auth()->user();
        $isManager = $user->isManager() || $user->hasPermission('workload.manage');

        // --- 1. اللوجيك الأمني لتحديد الموظف المستهدف ---
        $targetUserId = ($isManager && $request->filled('user_id')) ? (int) $request->user_id : $user->id;

        // جلب بيانات الموظف المستهدف لمعرفة مسماه الوظيفي (سواء كان هو نفسه أو مدير يستعرض مهامه)
        $targetUser = ($targetUserId === $user->id) ? $user : \App\Models\User::find($targetUserId);
        if (!$targetUser) {
            $targetUser = $user;
            $targetUserId = $user->id;
        }
        $isMediaBuyer = $targetUser && $targetUser->job_title === 'Media Buyer';

        // --- 2. بناء الاستعلام الأساسي للأدوار (مع جلب علاقة الخطة لاسمها واستبعاد المؤرشف) ---
        $baseScopeQuery = PlanPost::operationalActive();

        if ($isMediaBuyer) {
            // 🔴 إذا كان الموظف Media Buyer: نجلب له كل المنشورات الممولة فقط (بصرف النظر عن التكليف)
            $baseScopeQuery->where('finance_status', 'ممول');
        } else {
            // 🔵 باقي الموظفين: نجلب لهم المهام التي تم تكليفهم بها كمنفذين أو مراجعين
            $baseScopeQuery->where(function ($q) use ($targetUserId) {
                $q->where('designer_id', $targetUserId)
                    ->orWhereJsonContains('reviewer_ids', (string) $targetUserId)
                    ->orWhereJsonContains('reviewer_ids', (int) $targetUserId);
            });
        }

        // فلتر الدور الاختياري (منفذ / مراجع)
        if ($request->filled('role_filter') && !$isMediaBuyer) {
            if ($request->role_filter === 'designer') {
                $baseScopeQuery->where('designer_id', $targetUserId);
            } elseif ($request->role_filter === 'reviewer') {
                $baseScopeQuery->where(function ($q) use ($targetUserId) {
                    $q->whereJsonContains('reviewer_ids', (string) $targetUserId)
                      ->orWhereJsonContains('reviewer_ids', (int) $targetUserId);
                });
            }
        }

        $query = (clone $baseScopeQuery)
            ->select([
                'id',
                'content_plan_id',
                'designer_id',
                'reviewer_ids',
                'reviewers_statuses',
                'post_type',
                'publishing_platform',
                'is_urgent',
                'is_displaced',
                'original_deadline',
                'displaced_reason',
                'target_date',
                'deadline',
                'execution_started_at',
                'delivered_at',
                'final_delivered_at',
                'actual_publish_status',
                'review_status',
                'manager_review_status',
                'estimated_hours',
                'created_at',
            ])
            ->with(['contentPlan:id,name,client_id', 'contentPlan.client:id,name']);

        // --- 3. تطبيق الفلاتر الشاملة (Filters) ---

        // أ. موقف التسليم (الرفض يتطلب إعادة تسليم لذا يتبع قيد التسليم لا المسلمة)
        if ($request->filled('delivery_status')) {
            if ($request->delivery_status === 'delivered') {
                $query->where(function ($q) {
                    $q->whereNotNull('final_delivered_at')
                      ->orWhere('actual_publish_status', 'تم النشر')
                      ->orWhere(function ($sub) {
                          $sub->whereNotNull('delivered_at')
                              ->where(function ($r) {
                                  $r->whereNull('manager_review_status')->orWhere('manager_review_status', '!=', 'مرفوض');
                              })
                              ->where(function ($r) {
                                  $r->whereNull('review_status')->orWhere('review_status', '!=', 'مرفوض');
                              });
                      });
                });
            } elseif ($request->delivery_status === 'pending') {
                $query->whereNull('final_delivered_at')
                    ->where(function ($q) {
                        $q->whereNull('actual_publish_status')->orWhere('actual_publish_status', '!=', 'تم النشر');
                    })
                    ->where(function ($q) {
                        $q->whereNull('delivered_at')
                          ->orWhere('manager_review_status', 'مرفوض')
                          ->orWhere('review_status', 'مرفوض');
                    });
            }
        }

        // ب. حالة مراجعة القسم
        if ($request->filled('review_status')) {
            $query->where('review_status', $request->review_status);
        }

        // ج. حالة مراجعة المدير
        if ($request->filled('manager_review_status')) {
            $query->where('manager_review_status', $request->manager_review_status);
        }

        // د. حالة النشر الفعلي
        if ($request->filled('actual_publish_status')) {
            $query->where('actual_publish_status', $request->actual_publish_status);
        }

        // هـ. نوع المنشور
        if ($request->filled('post_type')) {
            $query->where('post_type', $request->post_type);
        }

        // و. خطة المحتوى
        if ($request->filled('content_plan_id')) {
            $query->where('content_plan_id', $request->content_plan_id);
        }

        // ز. فلتر النطاق الزمني للديدلاين (من - إلى) مع الرجوع لـ target_date عند غياب deadline
        if ($request->filled('deadline_from')) {
            $query->whereRaw('DATE(COALESCE(deadline, target_date)) >= ?', [$request->deadline_from]);
        }
        if ($request->filled('deadline_to')) {
            $query->whereRaw('DATE(COALESCE(deadline, target_date)) <= ?', [$request->deadline_to]);
        }

        // ح. البحث النصي عبر المنشور أو المنصة أو اسم الخطة
        if ($request->filled('search')) {
            $term = '%' . trim((string) $request->search) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('post_type', 'like', $term)
                    ->orWhere('publishing_platform', 'like', $term)
                    ->orWhere('objective', 'like', $term)
                    ->orWhere('detailed_idea', 'like', $term)
                    ->orWhere('caption', 'like', $term)
                    ->orWhereHas('contentPlan', function ($planQ) use ($term) {
                        $planQ->where('name', 'like', $term);
                    });
            });
        }

        // --- 3.5 حساب الإحصائيات الإجمالية الدقيقة لكل الصفوف المطابقة قبل تطبيق quick_tab ---
        $now = \Carbon\Carbon::now();
        $statsRows = (clone $query)->get([
            'id',
            'designer_id',
            'reviewer_ids',
            'reviewers_statuses',
            'is_urgent',
            'target_date',
            'deadline',
            'delivered_at',
            'final_delivered_at',
            'actual_publish_status',
            'review_status',
            'manager_review_status',
        ]);

        $stats = [
            'total' => $statsRows->count(),
            'delivered' => 0,
            'pending_delivery' => 0,
            'rejected' => 0,
            'overdue' => 0,
            'needs_my_review' => 0,
            'urgent' => 0,
            'needs_attention' => 0,
        ];
        $needsMyReviewIds = [];
        $needsAttentionIds = [];

        foreach ($statsRows as $row) {
            $isCompletedOrPublished = !is_null($row->final_delivered_at) || $row->actual_publish_status === 'تم النشر';
            $isRejected = !$isCompletedOrPublished && ($row->manager_review_status === 'مرفوض' || $row->review_status === 'مرفوض');
            $isDeliveredEffective = ($isCompletedOrPublished || !is_null($row->delivered_at)) && !$isRejected;

            if ($isDeliveredEffective) {
                $stats['delivered']++;
            } else {
                $stats['pending_delivery']++;
            }

            if ($isRejected) {
                $stats['rejected']++;
            }

            $effectiveDeadline = $row->deadline ?? ($row->target_date ? \Carbon\Carbon::parse($row->target_date)->endOfDay() : null);
            $isOverdue = !$isCompletedOrPublished && is_null($row->delivered_at) && $effectiveDeadline && \Carbon\Carbon::parse($effectiveDeadline)->lt($now);
            if ($isOverdue) {
                $stats['overdue']++;
            }

            if ((bool) $row->is_urgent) {
                $stats['urgent']++;
            }

            if ($isRejected || $isOverdue) {
                $stats['needs_attention']++;
                $needsAttentionIds[] = $row->id;
            }

            $reviewerIdsList = is_array($row->reviewer_ids) ? array_map('intval', $row->reviewer_ids) : [];
            $isRowReviewer = in_array((int) $targetUserId, $reviewerIdsList, true);
            if ($isRowReviewer && !is_null($row->delivered_at) && !$isCompletedOrPublished && !$isRejected && $row->manager_review_status !== 'معتمد') {
                $statusesMap = is_array($row->reviewers_statuses) ? $row->reviewers_statuses : [];
                $myReviewStatus = $statusesMap[(string) $targetUserId] ?? $statusesMap[(int) $targetUserId] ?? null;
                if (!in_array($myReviewStatus, ['معتمد', 'مرفوض'], true)) {
                    $stats['needs_my_review']++;
                    $needsMyReviewIds[] = $row->id;
                }
            }
        }

        // تنبيه بوجود مهام متأخرة أو مرفوضة خارج نطاق التاريخ المختار (مثل الشهر السابق)
        $outsideRangeAttentionCount = 0;
        if ($request->filled('deadline_from')) {
            $outsideQuery = (clone $baseScopeQuery)
                ->whereRaw('DATE(COALESCE(deadline, target_date)) < ?', [$request->deadline_from])
                ->whereNull('final_delivered_at')
                ->where(function ($q) {
                    $q->whereNull('actual_publish_status')->orWhere('actual_publish_status', '!=', 'تم النشر');
                })
                ->where(function ($q) use ($now) {
                    $q->where('manager_review_status', 'مرفوض')
                      ->orWhere('review_status', 'مرفوض')
                      ->orWhere(function ($sub) use ($now) {
                          $sub->whereNull('delivered_at')
                              ->whereRaw('COALESCE(deadline, target_date) < ?', [$now->toDateTimeString()]);
                      });
                });
            $outsideRangeAttentionCount = $outsideQuery->count();
        }

        // تطبيق فلتر التبويب السريع (quick_tab)
        $quickTab = (string) $request->input('quick_tab', 'all');
        if ($quickTab === 'needs_attention') {
            $query->whereIn('id', !empty($needsAttentionIds) ? $needsAttentionIds : [0]);
        } elseif ($quickTab === 'urgent') {
            $query->where('is_urgent', true);
        } elseif ($quickTab === 'pending_delivery') {
            $query->whereNull('final_delivered_at')
                ->where(function ($q) {
                    $q->whereNull('actual_publish_status')->orWhere('actual_publish_status', '!=', 'تم النشر');
                })
                ->where(function ($q) {
                    $q->whereNull('delivered_at')
                      ->orWhere('manager_review_status', 'مرفوض')
                      ->orWhere('review_status', 'مرفوض');
                });
        } elseif ($quickTab === 'needs_review') {
            $query->whereIn('id', !empty($needsMyReviewIds) ? $needsMyReviewIds : [0]);
        }

        // --- 4. الترتيب الذكي (Smart Sorting) ---
        // الترتيب الافتراضي:
        // 1. المرفوض أولاً (لأنه يحتاج تعديل فوري)
        // 2. المهام التي لم تُسلم وتاريخها يقترب
        // 3. المهام المسلمة في الأسفل
        $query->orderByRaw("
            CASE
                WHEN manager_review_status = 'مرفوض' OR review_status = 'مرفوض' THEN 1
                WHEN delivered_at IS NULL THEN 2
                ELSE 3
            END
        ")
            ->orderByRaw('COALESCE(deadline, target_date) IS NULL') // التي بلا ديدلاين في الأسفل
            ->orderByRaw('COALESCE(deadline, target_date) asc');

        // --- 5. التقسيم لصفحات (Pagination) ---
        $tasks = $query->paginate(12);

        // --- 6. جلب أسماء الأطراف بذكاء ---
        $userIds = collect();
        foreach ($tasks->items() as $task) {
            if ($task->designer_id) {
                $userIds->push($task->designer_id);
            }
            if (!empty($task->reviewer_ids) && is_array($task->reviewer_ids)) {
                foreach ($task->reviewer_ids as $rId) {
                    $userIds->push($rId);
                }
            }
        }
        $userIds = $userIds->unique()->filter();
        $usersMap = \App\Models\User::whereIn('id', $userIds)->pluck('name', 'id');

        // --- 7. حقن البيانات الإضافية والشارات الذكية (Smart Badges) ---
        $todayStr = \Carbon\Carbon::today()->toDateString();
        $postIds = collect($tasks->items())->pluck('id')->all();
        $allocsByPost = !empty($postIds)
            ? \App\Models\TaskWorkloadAllocation::where('user_id', $targetUserId)
                ->where('allocatable_type', 'plan_post')
                ->whereIn('allocatable_id', $postIds)
                ->get(['id', 'allocatable_id', 'user_id', 'work_date', 'allocated_hours', 'is_shifted', 'shifted_from_date'])
                ->groupBy('allocatable_id')
            : collect();
        $workloadService = app(\App\Services\WorkloadCascadingService::class);
        $estimatesCache = \App\Models\PlanItemEstimate::all(['name', 'estimated_hours']);

        // جلب ملخص الهدف وأسباب الرفض للصفوف الـ 12 المعروضة فقط دون تضخيم استجابة القائمة بأعمدة النصوص الثقيلة
        $extraMetaByPost = !empty($postIds)
            ? PlanPost::whereIn('id', $postIds)
                ->get(['id', 'objective', 'rejection_history', 'manager_rejection_history'])
                ->keyBy('id')
            : collect();

        $availablePostTypes = collect()
            ->concat($estimatesCache->pluck('name'))
            ->concat((clone $baseScopeQuery)->whereNotNull('post_type')->distinct()->pluck('post_type'))
            ->map(fn ($t) => trim((string) $t))
            ->filter(fn ($t) => $t !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();

        $tasks->getCollection()->transform(function ($task) use (
            $usersMap, $now, $todayStr, $allocsByPost, $workloadService, $estimatesCache,
            $extraMetaByPost, $targetUserId, $isMediaBuyer
        ) {
            // إضافة الأسماء والدور الفعلي في المنشور
            $task->designer_name = $usersMap[$task->designer_id] ?? 'غير معروف';
            $revNames = [];
            $reviewerIdsList = is_array($task->reviewer_ids) ? array_map('intval', $task->reviewer_ids) : [];
            if (!empty($task->reviewer_ids) && is_array($task->reviewer_ids)) {
                foreach ($task->reviewer_ids as $rId) {
                    if (isset($usersMap[$rId])) {
                        $revNames[] = $usersMap[$rId];
                    }
                }
            }
            $task->reviewer_names = $revNames;

            if ((int) $task->designer_id === (int) $targetUserId) {
                $task->role_in_post = 'designer';
            } elseif (in_array((int) $targetUserId, $reviewerIdsList, true)) {
                $task->role_in_post = 'reviewer';
            } elseif ($isMediaBuyer) {
                $task->role_in_post = 'media_buyer';
            } else {
                $task->role_in_post = 'observer';
            }

            $statusesMap = is_array($task->reviewers_statuses) ? $task->reviewers_statuses : [];
            $task->my_review_status = ($task->role_in_post === 'reviewer')
                ? ($statusesMap[(string) $targetUserId] ?? $statusesMap[(int) $targetUserId] ?? 'قيد الانتظار')
                : null;

            // اسم الخطة واسم العميل
            $task->plan_name = $task->contentPlan ? $task->contentPlan->name : 'خطة غير محددة';
            $task->client_name = $task->contentPlan?->client?->name ?? '';

            // استخلاص حالة الرفض وآخر سبب رفض + مقتطف الهدف دون إرجاع الحقول الثقيلة
            $isCompletedOrPublished = !is_null($task->final_delivered_at) || $task->actual_publish_status === 'تم النشر';
            $isRejected = !$isCompletedOrPublished && ($task->manager_review_status === 'مرفوض' || $task->review_status === 'مرفوض');
            $task->is_rejected = $isRejected;
            $task->needs_resubmission = $isRejected && !is_null($task->delivered_at);

            $extraMeta = $extraMetaByPost->get($task->id);
            $objText = trim((string) ($extraMeta?->objective ?? ''));
            $task->objective_excerpt = $objText !== '' ? \Illuminate\Support\Str::limit(strip_tags($objText), 90) : null;

            $latestRejection = null;
            if ($isRejected && $extraMeta) {
                $mgrHist = is_array($extraMeta->manager_rejection_history) ? $extraMeta->manager_rejection_history : [];
                $deptHist = is_array($extraMeta->rejection_history) ? $extraMeta->rejection_history : [];
                $candidates = [];
                if ($task->manager_review_status === 'مرفوض' && !empty($mgrHist)) {
                    $candidates[] = end($mgrHist);
                }
                if ($task->review_status === 'مرفوض' && !empty($deptHist)) {
                    $candidates[] = end($deptHist);
                }
                if (empty($candidates)) {
                    $allHist = array_merge($deptHist, $mgrHist);
                    if (!empty($allHist)) {
                        $candidates[] = end($allHist);
                    }
                }
                if (!empty($candidates)) {
                    usort($candidates, fn ($a, $b) => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));
                    $latestRejection = $candidates[0];
                }
            }
            $task->latest_rejection_reason = is_array($latestRejection) ? ($latestRejection['reason'] ?? null) : null;
            $task->latest_rejection_by = is_array($latestRejection) ? ($latestRejection['reviewer_name'] ?? null) : null;
            $task->latest_rejection_at = is_array($latestRejection) ? ($latestRejection['date'] ?? null) : null;

            // --- نظام الشارات الذكية (Badges) ---
            $badges = [];
            $isDelivered = !is_null($task->delivered_at);
            $effectiveDeadline = $task->deadline ?? $task->target_date;
            $effectiveDeadlineDate = $effectiveDeadline ? \Carbon\Carbon::parse($effectiveDeadline)->toDateString() : null;
            $deadline = $effectiveDeadline ? \Carbon\Carbon::parse($effectiveDeadline) : null;
            $task->effective_deadline = $effectiveDeadline;

            // شارة الرفض (الأهم)
            if ($isRejected) {
                $badges[] = ['type' => 'danger', 'text' => 'مرفوض ❌', 'color' => '#dc3545'];
            }
            // شارة الاعتماد النهائي
            elseif ($task->manager_review_status === 'معتمد') {
                $badges[] = ['type' => 'success', 'text' => 'معتمد 🌟', 'color' => '#198754'];
            }
            // شارة قيد المراجعة
            elseif ($isDelivered) {
                $badges[] = ['type' => 'info', 'text' => 'قيد المراجعة ⏳', 'color' => '#0dcaf0'];
            }
            // شارات المهام الجارية
            else {
                if ($deadline) {
                    if ($deadline->isPast()) {
                        $badges[] = ['type' => 'danger', 'text' => 'متأخر ⚠️', 'color' => '#dc3545'];
                    } elseif ($deadline->isToday()) {
                        $badges[] = ['type' => 'warning', 'text' => 'تسليم اليوم 🔔', 'color' => '#ffc107'];
                    }
                }
                // إذا تم إنشاؤها في آخر 48 ساعة ولم تُسلم بعد
                if ($task->created_at && $task->created_at->diffInHours($now) <= 48) {
                    $badges[] = ['type' => 'primary', 'text' => 'مهمة جديدة ✨', 'color' => '#0d6efd'];
                }
            }

            // معلومات الساعات اليومية والمرحلة (لا تحتسب ساعات اليوم إلا إذا كانت مجدولة أو ديدلاينها اليوم!)
            $postAllocs = $allocsByPost->get($task->id, collect());
            $allocToday = $postAllocs->first(function ($a) use ($todayStr) {
                return $a->work_date && \Carbon\Carbon::parse($a->work_date)->toDateString() === $todayStr;
            });

            $totalEst = $workloadService->resolvePostEstimatedHoursFast($task, $estimatesCache);
            $task->total_estimated_hours = $totalEst;
            $isTaskCompleted = $workloadService->isItemCompleted($task, 'plan_post');

            if ($allocToday) {
                $task->allocated_hours_today = $isTaskCompleted ? 0.0 : round((float) $allocToday->allocated_hours, 2);
                $task->is_scheduled_today = !$isTaskCompleted && ($task->allocated_hours_today > 0);
                $task->is_shifted_to_today = !$isTaskCompleted && !empty($allocToday->shifted_from_date);
                $task->shifted_from_date = (!$isTaskCompleted && $allocToday->shifted_from_date)
                    ? \Carbon\Carbon::parse($allocToday->shifted_from_date)->toDateString()
                    : null;
            } elseif (!$isTaskCompleted && $effectiveDeadlineDate === $todayStr) {
                $otherAllocs = (float) $postAllocs
                    ->filter(fn ($a) => $a->work_date && \Carbon\Carbon::parse($a->work_date)->toDateString() !== $todayStr)
                    ->sum('allocated_hours');
                $task->allocated_hours_today = max(0.0, round($totalEst - $otherAllocs, 2));
                $task->is_scheduled_today = ($task->allocated_hours_today > 0);
                $task->is_shifted_to_today = false;
                $task->shifted_from_date = null;
            } else {
                $task->allocated_hours_today = 0.0;
                $task->is_scheduled_today = false;
                $task->is_shifted_to_today = false;
                $task->shifted_from_date = null;
            }

            $futureAllocs = $isTaskCompleted
                ? collect()
                : $postAllocs
                    ->filter(fn ($a) => $a->work_date && \Carbon\Carbon::parse($a->work_date)->toDateString() > $todayStr)
                    ->sortBy('work_date')
                    ->values();
            $futureShifted = (float) $futureAllocs->sum('allocated_hours');
            $task->shifted_hours_to_future = round($futureShifted, 2);
            $task->is_partially_shifted = ($futureShifted > 0);
            $task->shifted_to_date = ($futureShifted > 0 && $futureAllocs->first())
                ? \Carbon\Carbon::parse($futureAllocs->first()->work_date)->toDateString()
                : null;
            $task->shifted_targets = $futureAllocs->map(fn ($a) => [
                'date' => \Carbon\Carbon::parse($a->work_date)->toDateString(),
                'hours' => round((float) $a->allocated_hours, 2),
            ])->all();

            $task->smart_badges = $badges;
            return $task;
        });

        return response()->json([
            'message' => 'تم جلب المهام بنجاح',
            'target_user_id' => $targetUserId,
            'is_manager' => $isManager,
            'stats' => $stats,
            'outside_range_attention_count' => $outsideRangeAttentionCount,
            'available_post_types' => $availablePostTypes,
            'tasks' => $tasks
        ]);
    }


// ==========================================
// ---- دالة حذف منشور (صف) - للمدير والأكونت مانجر المسؤول
// ==========================================
    public function destroy(PlanPost $post)
    {
        $user = auth()->user();
        $isManager = $user->role->value === 'manager';

        // --- 1. جلب الخطة المرتبطة بالمنشور ---
        $post->loadMissing('plan');
        $plan = $post->plan;

        if (!$plan) {
            return response()->json([
                'message' => 'تعذر العثور على الخطة المرتبطة بهذا المنشور.'
            ], 404);
        }

        // --- 2. التحقق من جدول (content_plan_user) لمعرفة هل المستخدم الحالي هو المسؤول ---
        $isAccountManagerForThisPlan = DB::table('content_plan_user')
            ->where('content_plan_id', $plan->id)
            ->where('user_id', $user->id)
            ->where('task_role', 'responsible')
            ->exists();

        // --- 3. جدار الحماية: المنع إذا لم يكن مديراً ولا الأكونت مانجر الخاص بالخطة ---
        if (!$isManager && !$isAccountManagerForThisPlan) {
            return response()->json([
                'message' => 'غير مصرح لك. صلاحية الحذف مخصصة للمدير العام أو الأكونت مانجر المسؤول عن هذه الخطة فقط.'
            ], 403);
        }

        try {
            $isUrgent = (bool) $post->is_urgent;
            $designerId = $post->designer_id;
            $postTitle = $post->post_type ? "منشور {$post->post_type}" : "منشور خطة #{$post->id}";

            $workloadService = app(\App\Services\WorkloadCascadingService::class);
            $workloadService->clearAllAllocations('plan_post', $post->id);

            // تنفيذ عملية الحذف
            $post->delete();

            // ↩️ إذا كان المنشور المحذوف عاجلاً، نعيد المهام التي كانت مرحّلة بسببه
            if ($isUrgent && $designerId) {
                try {
                    $workloadService->autoRollbackWorkload((int) $designerId, $post, $postTitle);
                } catch (\Throwable $re) {
                    \Illuminate\Support\Facades\Log::error("Error in autoRollbackWorkload on delete for post {$post->id}: " . $re->getMessage());
                }
            }

            return response()->json([
                'message' => 'تم حذف الصف بنجاح.'
            ], 200);

        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('خطأ في حذف منشور الخطة: ' . $e->getMessage());

            return response()->json([
                'message' => 'حدث خطأ أثناء محاولة الحذف.'
            ], 500);
        }
    }

    // ==========================================
    // ---- دالة فك القفل عن حقل معين (للمدير فقط)
    // ==========================================
    public function unlockField(Request $request, PlanPost $post)
    {
        $user = auth()->user();

        // 1. حماية: المدير فقط من يملك المفتاح
        if ($user->role->value !== 'manager') {
            return response()->json(['message' => 'غير مصرح لك بفك القفل.'], 403);
        }

        $fieldName = $request->input('field_name');
        if (!$fieldName) {
            return response()->json(['message' => 'اسم الحقل مطلوب.'], 400);
        }

        // 2. قراءة الحقول المقفولة الحالية
        $lockedFields = is_array($post->locked_fields) ? $post->locked_fields : (json_decode($post->locked_fields, true) ?? []);

        // 3. إزالة الحقل المستهدف من المصفوفة
        $lockedFields = array_values(array_filter($lockedFields, function ($field) use ($fieldName) {
            return $field !== $fieldName;
        }));

        // 4. الحفظ
        $post->locked_fields = $lockedFields;
        // نستخدم save صريحة بدون إطلاق أحداث الـ update العادية حتى لا نُرسل إشعارات واتساب بالخطأ
        $post->saveQuietly();

        return response()->json([
            'message' => 'تم فك القفل بنجاح 🔓',
            'locked_fields' => $lockedFields
        ]);
    }
    /**
     * استرجاع الموعد الأصلي للمنشور المرحّل يدوياً
     */
    public function restoreDeadline(PlanPost $post)
    {
        $user = auth()->user();
        if (!$user || (!$user->isManager() && !$user->hasPermission('workload.manage'))) {
            return response()->json([
                'message' => 'غير مصرح لك باسترجاع موعد التسليم.',
            ], 403);
        }

        if (!$post->is_displaced || !$post->original_deadline) {
            return response()->json([
                'message' => 'هذا المنشور ليس مرحلاً أو لا يمتلك موعداً أصلياً مسجلاً.',
            ], 422);
        }

        $post->deadline = $post->original_deadline;
        $post->original_deadline = null;
        $post->is_displaced = false;
        $post->displaced_reason = null;
        $post->saveQuietly();

        app(\App\Services\WorkloadCascadingService::class)->clearAllAllocations('plan_post', $post->id);

        return response()->json([
            'message' => 'تم استرجاع موعد التسليم الأصلي بنجاح ↩️',
            'data' => $post,
        ]);
    }

    /**
     * تنسيق تاريخ البوست لرسائل الإشعارات بدون أوقات لتجنب انعكاس الترتيب في النصوص العربية
     */
    private function formatTargetDate($date): string
    {
        if (!$date) {
            return 'غير محدد';
        }

        try {
            return \Carbon\Carbon::parse($date)->format('Y-m-d');
        } catch (\Throwable $e) {
            return (string) $date;
        }
    }

    /**
     * التحقق من وجود رابط تسليم فعلي غير فارغ يحتوي على URL يبدأ بـ http أو https
     */
    private function hasValidDeliveryLinkValue(mixed $value): bool
    {
        if (!is_string($value) && !is_numeric($value)) {
            return false;
        }

        $trimmed = trim((string) $value);
        if ($trimmed === '') {
            return false;
        }

        return (bool) preg_match('/https?:\/\/[^\s]+/i', $trimmed);
    }
}
