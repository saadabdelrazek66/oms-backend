<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Models\Project;
use App\Models\Task;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\User;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Services\CatalogCache;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class ManagerDashboardController extends Controller
{
    /**
     * جلب الرؤى والتحليلات الشاملة لداشبورد المدير (بدون جدول الموظفين)
     */
    /**
     * تحديد نطاق التاريخ بناءً على Time Horizon المطلوب
     */
    private function parseTimeHorizon(Request $request): array
    {
        $range = $request->input('range', 'all');
        $startDate = null;
        $endDate = null;
        $label = 'الكل (تراكمي)';

        switch ($range) {
            case 'today':
                $startDate = Carbon::today()->startOfDay();
                $endDate = Carbon::today()->endOfDay();
                $label = 'اليوم (' . $startDate->format('Y-m-d') . ')';
                break;
            case 'this_week':
                // أسبوع العمل العربي يبدأ السبت وينتهي الجمعة
                $startDate = Carbon::now()->startOfWeek(Carbon::SATURDAY)->startOfDay();
                $endDate = Carbon::now()->endOfWeek(Carbon::FRIDAY)->endOfDay();
                $label = 'هذا الأسبوع (' . $startDate->format('m/d') . ' إلى ' . $endDate->format('m/d') . ')';
                break;
            case 'this_month':
                $startDate = Carbon::now()->startOfMonth()->startOfDay();
                $endDate = Carbon::now()->endOfMonth()->endOfDay();
                $label = 'هذا الشهر (' . Carbon::now()->format('F Y') . ')';
                break;
            case 'all':
            default:
                $range = 'all';
                $startDate = null;
                $endDate = null;
                $label = 'الكل (تراكمي)';
                break;
        }

        return [
            'range' => $range,
            'label' => $label,
            'start_date' => $startDate,
            'end_date' => $endDate,
        ];
    }

    /**
     * جلب الرؤى والتحليلات الشاملة لداشبورد المدير (بدون جدول الموظفين)
     */
    public function index(Request $request): JsonResponse
    {
        if ($request->user()->role->value !== 'manager') {
            return response()->json(['message' => 'غير مصرح لك بالوصول'], 403);
        }

        $horizon = $this->parseTimeHorizon($request);
        if ($request->boolean('refresh')) {
            CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        }

        $todayKey = Carbon::today()->toDateString();
        $dataPayload = CatalogCache::rememberVersioned(
            CatalogCache::DOMAIN_MANAGER_DASHBOARD,
            "index_{$horizon['range']}_{$todayKey}",
            60,
            fn (): array => $this->buildDashboardData($horizon)
        );

        return response()->json([
            'status' => 'success',
            'data' => $dataPayload,
        ]);
    }

    private function buildDashboardData(array $horizon): array
    {
        $now = Carbon::now();
        $startDate = $horizon['start_date'];
        $endDate = $horizon['end_date'];

        // 1. إحصائيات المشاريع
        $projectQuery = Project::active();
        if ($startDate && $endDate) {
            $projectQuery->where(function($q) use ($startDate, $endDate) {
                $q->whereBetween('created_at', [$startDate, $endDate])
                  ->orWhere(function($sub) use ($startDate, $endDate) {
                      $sub->where('start_date', '<=', $endDate)
                          ->where(function($e) use ($startDate) {
                              $e->whereNull('end_date')->orWhere('end_date', '>=', $startDate);
                          });
                  });
            });
        }
        $projectStats = $projectQuery->selectRaw('
            COUNT(*) as total,
            SUM(CASE WHEN status = "جاري التنفيذ" THEN 1 ELSE 0 END) as active,
            SUM(CASE WHEN status = "مكتمل" THEN 1 ELSE 0 END) as completed,
            SUM(CASE WHEN status = "متوقف" THEN 1 ELSE 0 END) as stopped
        ')->first();

        // 2. إحصائيات خطط المحتوى التفصيلية
        $planQuery = ContentPlan::active();
        if ($startDate && $endDate) {
            $planQuery->where(function($q) use ($startDate, $endDate) {
                $q->whereBetween('created_at', [$startDate, $endDate])
                  ->orWhere(function($sub) use ($startDate, $endDate) {
                      $sub->where('start_date', '<=', $endDate)
                          ->where('end_date', '>=', $startDate);
                  });
            });
        }
        $planStats = $planQuery->selectRaw('
            COUNT(*) as total,
            SUM(CASE WHEN status = "pending" THEN 1 ELSE 0 END) as pending,
            SUM(CASE WHEN status = "under_review" THEN 1 ELSE 0 END) as under_review,
            SUM(CASE WHEN status = "reviewed" THEN 1 ELSE 0 END) as reviewed,
            SUM(CASE WHEN status = "completed" THEN 1 ELSE 0 END) as completed,
            SUM(CASE WHEN status = "rejected" THEN 1 ELSE 0 END) as rejected
        ')->first();

        // 3. إحصائيات المهام الشاملة
        $taskQuery = Task::whereProjectActive();
        if ($startDate && $endDate) {
            $taskQuery->where(function($q) use ($startDate, $endDate) {
                $q->whereBetween('due_date', [$startDate, $endDate])
                  ->orWhere(function($sub) use ($startDate, $endDate) {
                      $sub->whereNull('due_date')->whereBetween('created_at', [$startDate, $endDate]);
                  });
            });
        }
        $taskStats = $taskQuery->selectRaw('
            COUNT(*) as total,
            SUM(CASE WHEN status = "completed" THEN 1 ELSE 0 END) as completed,
            SUM(CASE WHEN status != "completed" AND due_date < ? THEN 1 ELSE 0 END) as overdue
        ', [$now])->first();

        // 4. إحصائيات المنشورات
        $postQuery = PlanPost::operationalActive();
        if ($startDate && $endDate) {
            $postQuery->where(function($q) use ($startDate, $endDate) {
                $q->whereBetween('target_date', [$startDate, $endDate])
                  ->orWhere(function($sub) use ($startDate, $endDate) {
                      $sub->whereNull('target_date')->whereBetween('deadline', [$startDate, $endDate]);
                  });
            });
        }
        $postStats = $postQuery->selectRaw('
            COUNT(*) as total,
            SUM(CASE WHEN delivered_at IS NOT NULL THEN 1 ELSE 0 END) as completed,
            SUM(CASE WHEN delivered_at IS NULL AND deadline < ? THEN 1 ELSE 0 END) as overdue,
            SUM(CASE WHEN finance_status = "ممول" THEN 1 ELSE 0 END) as funded,
            SUM(CASE WHEN finance_status = "غير ممول" THEN 1 ELSE 0 END) as unfunded,
            SUM(CASE WHEN review_status = "مرفوض" OR manager_review_status = "مرفوض" THEN 1 ELSE 0 END) as rejected
        ', [$now])->first();

        // 5. مركز قرارات واعتمادات المدير (Executive Action Hub)
        // أ. خطط المحتوى التي أصبحت under_review وبانتظار اعتماد المدير
        $plansAwaitingApprovalQuery = ContentPlan::active()->with(['client:id,name,logo'])
            ->withCount('posts')
            ->where('status', 'under_review');
        $allPlansUnderReviewCount = (clone $plansAwaitingApprovalQuery)->count();

        // ب. المنشورات المرفوضة التي أعاد المصممون رفعها للمراجعة، أو معتمدة من القسم وبانتظار اعتماد المدير
        $postsAwaitingManagerQuery = PlanPost::operationalActive()->with([
                'designer:id,name',
                'plan:id,name,client_id',
                'plan.client:id,name'
            ])
            ->where(function ($q) {
                $q->whereIn('manager_review_status', ['قيد الانتظار', 'معلق'])
                  ->where(function ($sub) {
                      $sub->where('review_status', 'معتمد')
                          ->orWhereNotNull('manager_rejection_history');
                  });
            });
        $allPostsAwaitingManagerCount = (clone $postsAwaitingManagerQuery)->count();

        // ج. المهام السريعة المسلمة (under_review / pending_review) مع الصوت والتفاصيل
        $quickTasksAwaitingReviewQuery = QuickTask::active()->with([
                'assignee:id,name,phone',
                'feedbackLogs' => fn($q) => $q->latest()->limit(1)
            ])
            ->whereIn('status', ['under_review', 'pending_review']);
        $allQuickTasksPendingCount = (clone $quickTasksAwaitingReviewQuery)->count();

        $totalAllTimePending = $allPlansUnderReviewCount + $allPostsAwaitingManagerCount + $allQuickTasksPendingCount;

        // تطبيق الفلتر الزمني على Action Hub إذا لم يكن 'all' (وتجنب تكرار COUNT عند range=all)
        if ($startDate && $endDate) {
            $plansAwaitingApprovalQuery->where(function ($q) use ($startDate, $endDate) {
                $q->whereBetween('updated_at', [$startDate, $endDate])
                  ->orWhereBetween('planned_review_date', [$startDate, $endDate]);
            });
            $postsAwaitingManagerQuery->where(function ($q) use ($startDate, $endDate) {
                $q->whereBetween('updated_at', [$startDate, $endDate])
                  ->orWhereBetween('target_date', [$startDate, $endDate]);
            });
            $quickTasksAwaitingReviewQuery->where(function ($q) use ($startDate, $endDate) {
                $q->whereBetween('updated_at', [$startDate, $endDate])
                  ->orWhereBetween('deadline', [$startDate, $endDate]);
            });

            $totalPlansUnderReview = (clone $plansAwaitingApprovalQuery)->count();
            $totalPostsAwaitingManager = (clone $postsAwaitingManagerQuery)->count();
            $totalQuickTasksPending = (clone $quickTasksAwaitingReviewQuery)->count();
        } else {
            $totalPlansUnderReview = $allPlansUnderReviewCount;
            $totalPostsAwaitingManager = $allPostsAwaitingManagerCount;
            $totalQuickTasksPending = $allQuickTasksPendingCount;
        }

        $plansAwaitingApproval = $plansAwaitingApprovalQuery
            ->latest('updated_at')
            ->take(8)
            ->get()
            ->map(function ($plan) {
                return [
                    'id' => $plan->id,
                    'name' => $plan->name ?: "خطة #{$plan->id}",
                    'client_name' => $plan->client ? $plan->client->name : 'عميل غير محدد',
                    'client_logo' => $plan->client && $plan->client->logo ? asset($plan->client->logo) : null,
                    'posts_count' => (int) $plan->posts_count,
                    'plan_type' => $plan->plan_type ?? 'خطة محتوى',
                    'planned_review_date' => $plan->planned_review_date ? $plan->planned_review_date->format('Y-m-d') : null,
                    'time_ago' => $plan->updated_at ? $plan->updated_at->diffForHumans() : '',
                    'url' => "/content-plans?plan_id={$plan->id}",
                ];
            });

        $postsAwaitingManager = $postsAwaitingManagerQuery
            ->latest('updated_at')
            ->take(8)
            ->get()
            ->map(function ($post) {
                $isResubmitted = !empty($post->manager_rejection_history);
                return [
                    'id' => $post->id,
                    'content_plan_id' => $post->content_plan_id,
                    'plan_name' => $post->plan ? $post->plan->name : "خطة #{$post->content_plan_id}",
                    'client_name' => ($post->plan && $post->plan->client) ? $post->plan->client->name : 'عميل غير محدد',
                    'designer_name' => $post->designer ? $post->designer->name : 'غير محدد',
                    'target_date' => $post->target_date ? Carbon::parse($post->target_date)->format('Y-m-d') : null,
                    'is_resubmitted' => $isResubmitted,
                    'review_status' => $post->review_status,
                    'manager_review_status' => $post->manager_review_status,
                    'time_ago' => $post->updated_at ? $post->updated_at->diffForHumans() : '',
                    'url' => "/plan-board/{$post->content_plan_id}?post_id={$post->id}",
                ];
            });

        $quickTasksAwaitingReview = $quickTasksAwaitingReviewQuery
            ->latest('updated_at')
            ->take(8)
            ->get()
            ->map(function ($qt) {
                $latestLog = $qt->feedbackLogs->first();
                $audioUrl = ($latestLog && $latestLog->voice_record_path) 
                    ? asset($latestLog->voice_record_path) 
                    : ($qt->voice_record_path ? asset($qt->voice_record_path) : null);
                $attachmentUrl = ($latestLog && $latestLog->attachment_path) 
                    ? asset($latestLog->attachment_path) 
                    : ($qt->attachment_path ? asset($qt->attachment_path) : null);

                return [
                    'id' => $qt->id,
                    'title' => $qt->title ?: "توجيه سريع #{$qt->id}",
                    'description' => $qt->description,
                    'feedback_notes' => $latestLog ? $latestLog->feedback_text : null,
                    'assignee_name' => $qt->assignee ? $qt->assignee->name : 'غير محدد',
                    'voice_record_url' => $audioUrl,
                    'attachment_url' => $attachmentUrl,
                    'deadline' => $qt->deadline ? $qt->deadline->format('Y-m-d H:i') : null,
                    'time_ago' => $qt->updated_at ? $qt->updated_at->diffForHumans() : '',
                    'url' => "/quick-tasks?task_id={$qt->id}",
                ];
            });

        $totalActionHubPending = $totalPlansUnderReview + $totalPostsAwaitingManager + $totalQuickTasksPending;

        return [
            'time_horizon' => [
                'range' => $horizon['range'],
                'label' => $horizon['label'],
                'start_date' => $startDate ? $startDate->format('Y-m-d') : null,
                'end_date' => $endDate ? $endDate->format('Y-m-d') : null,
            ],
            'overview' => [
                'projects' => [
                    'total' => (int) $projectStats->total,
                    'active' => (int) $projectStats->active,
                    'completed' => (int) $projectStats->completed,
                    'stopped' => (int) $projectStats->stopped,
                ],
            ],
            'plan_stats' => [
                'total' => (int) $planStats->total,
                'pending' => (int) $planStats->pending,
                'under_review' => (int) $planStats->under_review,
                'reviewed' => (int) $planStats->reviewed,
                'completed' => (int) $planStats->completed,
                'rejected' => (int) $planStats->rejected,
            ],
            'global_stats' => [
                'tasks' => [
                    'total' => (int) $taskStats->total,
                    'completed' => (int) $taskStats->completed,
                    'overdue' => (int) $taskStats->overdue,
                ],
                'posts' => [
                    'total' => (int) $postStats->total,
                    'completed' => (int) $postStats->completed,
                    'overdue' => (int) $postStats->overdue,
                    'funded' => (int) $postStats->funded,
                    'unfunded' => (int) $postStats->unfunded,
                    'rejected' => (int) $postStats->rejected,
                ]
            ],
            // ⭐ مركز قرارات واعتمادات المدير (Executive Action Hub)
            'action_hub' => [
                'total_pending' => $totalActionHubPending,
                'total_all_time' => $totalAllTimePending,
                'counts' => [
                    'plans' => $totalPlansUnderReview,
                    'posts' => $totalPostsAwaitingManager,
                    'quick_tasks' => $totalQuickTasksPending,
                ],
                'plans' => $plansAwaitingApproval,
                'posts' => $postsAwaitingManager,
                'quick_tasks' => $quickTasksAwaitingReview,
            ]
        ];
    }

    /**
     * جلب جدول الموظفين مع الـ Pagination والتفاصيل العميقة (مهام، تنفيذ، مراجعة)
     */
    public function leaderboard(Request $request): JsonResponse
    {
        if ($request->user()->role->value !== 'manager') {
            return response()->json(['message' => 'غير مصرح'], 403);
        }

        $horizon = $this->parseTimeHorizon($request);
        if ($request->boolean('refresh')) {
            CatalogCache::bump(CatalogCache::DOMAIN_MANAGER_DASHBOARD);
        }

        $todayKey = Carbon::today()->toDateString();
        $sortedRows = CatalogCache::rememberVersioned(
            CatalogCache::DOMAIN_MANAGER_DASHBOARD,
            "leaderboard_{$horizon['range']}_{$todayKey}",
            60,
            fn (): array => $this->buildLeaderboardRows($horizon)
        );

        $sorted = collect($sortedRows);
        $page = $request->get('page', 1);
        $perPage = 5;
        $paginated = new \Illuminate\Pagination\LengthAwarePaginator(
            $sorted->forPage($page, $perPage)->values(),
            $sorted->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return response()->json([
            'status' => 'success',
            'data' => $paginated,
            'time_horizon' => [
                'range' => $horizon['range'],
                'label' => $horizon['label'],
            ]
        ]);
    }

    private function buildLeaderboardRows(array $horizon): array
    {
        $now = Carbon::now();
        $startDate = $horizon['start_date'];
        $endDate = $horizon['end_date'];

        // 1. جلب الموظفين (بدون مديرين) بأقل أعمدة وتجميع المهام والمنشورات باستعلامات مجمّعة (بدون N+1)
        $usersList = User::unarchived()->where('role', '!=', 'manager')->get(['id', 'name', 'phone']);
        $userIds = $usersList->pluck('id')->all();

        $taskStatsByUser = collect();
        if (!empty($userIds)) {
            $taskAggQuery = Task::whereProjectActive()->whereIn('assigned_to', $userIds);
            if ($startDate && $endDate) {
                $taskStatsByUser = $taskAggQuery->selectRaw('
                    assigned_to,
                    SUM(CASE WHEN (due_date BETWEEN ? AND ?) OR (due_date IS NULL AND created_at BETWEEN ? AND ?) THEN 1 ELSE 0 END) as total_tasks,
                    SUM(CASE WHEN status = "completed" AND ((due_date BETWEEN ? AND ?) OR (due_date IS NULL AND created_at BETWEEN ? AND ?)) THEN 1 ELSE 0 END) as completed_tasks,
                    SUM(CASE WHEN status != "completed" AND due_date IS NOT NULL AND due_date < ? AND due_date >= ? THEN 1 ELSE 0 END) as overdue_tasks,
                    SUM(CASE WHEN status != "completed" AND ((due_date IS NULL AND created_at BETWEEN ? AND ?) OR (due_date >= ? AND due_date <= ?)) THEN 1 ELSE 0 END) as pending_tasks
                ', [
                    $startDate, $endDate, $startDate, $endDate,
                    $startDate, $endDate, $startDate, $endDate,
                    $now, $startDate,
                    $startDate, $endDate, $now, $endDate,
                ])->groupBy('assigned_to')->get()->keyBy('assigned_to');
            } else {
                $taskStatsByUser = $taskAggQuery->selectRaw('
                    assigned_to,
                    COUNT(*) as total_tasks,
                    SUM(CASE WHEN status = "completed" THEN 1 ELSE 0 END) as completed_tasks,
                    SUM(CASE WHEN status != "completed" AND due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END) as overdue_tasks,
                    SUM(CASE WHEN status != "completed" AND (due_date IS NULL OR due_date >= ?) THEN 1 ELSE 0 END) as pending_tasks
                ', [$now, $now])->groupBy('assigned_to')->get()->keyBy('assigned_to');
            }
        }

        $execStatsByUser = collect();
        if (!empty($userIds)) {
            $execAggQuery = PlanPost::operationalActive()->whereIn('designer_id', $userIds);
            if ($startDate && $endDate) {
                $execAggQuery->where(fn($q) => $q->whereBetween('target_date', [$startDate, $endDate])->orWhere(fn($sq) => $sq->whereNull('target_date')->whereBetween('deadline', [$startDate, $endDate])));
            }
            $execStatsByUser = $execAggQuery->selectRaw('
                designer_id,
                COUNT(*) as total,
                SUM(CASE WHEN delivered_at IS NOT NULL THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN delivered_at IS NULL AND (deadline IS NULL OR deadline >= ?) THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN delivered_at IS NULL AND deadline IS NOT NULL AND deadline < ? THEN 1 ELSE 0 END) as overdue
            ', [$now, $now])->groupBy('designer_id')->get()->keyBy('designer_id');
        }

        $revStatsByUser = [];
        if (!empty($userIds)) {
            $userLookup = array_flip($userIds);
            $revPostsQuery = PlanPost::operationalActive()->whereNotNull('reviewer_ids');
            if ($startDate && $endDate) {
                $revPostsQuery->where(fn($q) => $q->whereBetween('target_date', [$startDate, $endDate])->orWhere(fn($sq) => $sq->whereNull('target_date')->whereBetween('deadline', [$startDate, $endDate])));
            }
            $revPosts = $revPostsQuery->get(['id', 'reviewer_ids', 'delivered_at', 'deadline']);
            foreach ($revPosts as $post) {
                $rIds = is_array($post->reviewer_ids) ? $post->reviewer_ids : [];
                if (empty($rIds)) {
                    continue;
                }
                $isCompleted = !is_null($post->delivered_at);
                $isOverdue = !$isCompleted && $post->deadline && Carbon::parse($post->deadline)->lt($now);
                $isPending = !$isCompleted && !$isOverdue;

                foreach (array_unique(array_map('intval', $rIds)) as $rid) {
                    if (!isset($userLookup[$rid])) {
                        continue;
                    }
                    if (!isset($revStatsByUser[$rid])) {
                        $revStatsByUser[$rid] = ['total' => 0, 'completed' => 0, 'pending' => 0, 'overdue' => 0];
                    }
                    $revStatsByUser[$rid]['total']++;
                    if ($isCompleted) {
                        $revStatsByUser[$rid]['completed']++;
                    } elseif ($isOverdue) {
                        $revStatsByUser[$rid]['overdue']++;
                    } elseif ($isPending) {
                        $revStatsByUser[$rid]['pending']++;
                    }
                }
            }
        }

        $users = $usersList->map(function ($user) use ($taskStatsByUser, $execStatsByUser, $revStatsByUser) {
            $tStat = $taskStatsByUser->get($user->id);
            $eStat = $execStatsByUser->get($user->id);
            $rStat = $revStatsByUser[$user->id] ?? ['total' => 0, 'completed' => 0, 'pending' => 0, 'overdue' => 0];

            $totalTasks = (int) ($tStat->total_tasks ?? 0);
            $completedTasks = (int) ($tStat->completed_tasks ?? 0);
            $pendingTasks = (int) ($tStat->pending_tasks ?? 0);
            $overdueTasks = (int) ($tStat->overdue_tasks ?? 0);

            $execTotal = (int) ($eStat->total ?? 0);
            $execCompleted = (int) ($eStat->completed ?? 0);
            $execPending = (int) ($eStat->pending ?? 0);
            $execOverdue = (int) ($eStat->overdue ?? 0);

            $revTotal = (int) $rStat['total'];
            $revCompleted = (int) $rStat['completed'];
            $revPending = (int) $rStat['pending'];
            $revOverdue = (int) $rStat['overdue'];

            $overall_total = $totalTasks + $execTotal + $revTotal;
            $overall_completed = $completedTasks + $execCompleted + $revCompleted;
            $overall_pending = $pendingTasks + $execPending + $revPending;
            $overall_overdue = $overdueTasks + $execOverdue + $revOverdue;

            $overdueRate = $overall_total > 0 ? round(($overall_overdue / $overall_total) * 100) : 0;

            $health_status = 'safe';
            if ($overdueRate > 0 && $overdueRate <= 20) $health_status = 'warning';
            if ($overdueRate > 20) $health_status = 'danger';

            return [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'health_status' => $health_status,
                'overdue_rate' => $overdueRate,

                'metrics' => [
                    'total' => [
                        'overall' => $overall_total,
                        'tasks' => $totalTasks,
                        'exec_posts' => $execTotal,
                        'rev_posts' => $revTotal,
                    ],
                    'pending' => [
                        'overall' => $overall_pending,
                        'tasks' => $pendingTasks,
                        'exec_posts' => $execPending,
                        'rev_posts' => $revPending,
                    ],
                    'completed' => [
                        'overall' => $overall_completed,
                        'tasks' => $completedTasks,
                        'exec_posts' => $execCompleted,
                        'rev_posts' => $revCompleted,
                    ],
                    'overdue' => [
                        'overall' => $overall_overdue,
                        'tasks' => $overdueTasks,
                        'exec_posts' => $execOverdue,
                        'rev_posts' => $revOverdue,
                    ],
                ]
            ];
        });

        // 5. الترتيب
        return $users->sortByDesc('overdue_rate')->values()->all();
    }

    /**
     * جلب العناصر التفصيلية للكروت الإحصائية الذكية في الدرج الجانبي (Offcanvas Drilldown Drawer)
     */
    public function drilldown(Request $request): JsonResponse
    {
        if ($request->user()->role->value !== 'manager') {
            return response()->json(['message' => 'غير مصرح لك بالوصول'], 403);
        }

        $type = $request->input('type', 'overdue_tasks');
        $limit = min(200, max(10, (int) $request->input('limit', 100)));
        $horizon = $this->parseTimeHorizon($request);
        $startDate = $horizon['start_date'];
        $endDate = $horizon['end_date'];
        $now = Carbon::now();

        $items = collect();
        $totalCount = 0;
        $title = '';
        $icon = '';

        if ($type === 'overdue_tasks') {
            $title = 'المهام المتأخرة عن موعد التسليم';
            $icon = '🚨';
            $taskQuery = Task::whereProjectActive()->with([
                'project:id,name',
                'assignee:id,name,phone,job_title',
                'creator:id,name'
            ])
            ->where('status', '!=', 'completed')
            ->where('due_date', '<', $now);

            if ($startDate && $endDate) {
                $taskQuery->where(function($q) use ($startDate, $endDate) {
                    $q->whereBetween('due_date', [$startDate, $endDate])
                      ->orWhere(function($sub) use ($startDate, $endDate) {
                          $sub->whereNull('due_date')->whereBetween('created_at', [$startDate, $endDate]);
                      });
                });
            }

            $totalCount = (clone $taskQuery)->count();
            $tasks = $taskQuery->orderBy('due_date', 'asc')->take($limit)->get();

            $items = $tasks->map(function($task) use ($now) {
                $dueDate = $task->due_date ? Carbon::parse($task->due_date) : null;
                $daysOverdue = $dueDate ? (int) max(1, ceil($dueDate->diffInDays($now))) : 0;

                return [
                    'id' => $task->id,
                    'title' => $task->title,
                    'project_id' => $task->project_id,
                    'project_name' => $task->project?->name ?? 'مشروع عام',
                    'assignee_id' => $task->assignee?->id,
                    'assignee_name' => $task->assignee?->name ?? 'غير محدد',
                    'assignee_phone' => $task->assignee?->phone ?? null,
                    'assignee_job' => $task->assignee?->job_title ?? 'موظف',
                    'priority' => $task->priority ?? 'عادية',
                    'status' => $task->status,
                    'due_date' => $task->due_date ? Carbon::parse($task->due_date)->format('Y-m-d H:i') : null,
                    'due_date_raw' => $task->due_date ? Carbon::parse($task->due_date)->format('Y-m-d\TH:i') : null,
                    'days_overdue' => $daysOverdue,
                    'is_urgent' => (bool)$task->is_urgent,
                    'type' => 'task',
                ];
            });
        } elseif ($type === 'overdue_posts') {
            $title = 'المنشورات المتأخرة عن موعد التسليم';
            $icon = '⏳';
            $postQuery = PlanPost::operationalActive()->with([
                'plan:id,plan_type,client_id',
                'plan.client:id,name',
                'designer:id,name,phone,job_title',
                'reviewer:id,name,phone'
            ])
            ->whereNull('delivered_at')
            ->where('deadline', '<', $now);

            if ($startDate && $endDate) {
                $postQuery->where(function($q) use ($startDate, $endDate) {
                    $q->whereBetween('target_date', [$startDate, $endDate])
                      ->orWhere(function($sub) use ($startDate, $endDate) {
                          $sub->whereNull('target_date')->whereBetween('deadline', [$startDate, $endDate]);
                      });
                });
            }

            $totalCount = (clone $postQuery)->count();
            $posts = $postQuery->orderBy('deadline', 'asc')->take($limit)->get();

            $items = $posts->map(function($post) use ($now) {
                $deadline = $post->deadline ? Carbon::parse($post->deadline) : null;
                $daysOverdue = $deadline ? (int) max(1, ceil($deadline->diffInDays($now))) : 0;
                $displayTitle = $post->objective ?: ($post->detailed_idea ?: ($post->caption ?: "منشور رقم #{$post->id}"));

                return [
                    'id' => $post->id,
                    'title' => Str::limit($displayTitle, 90),
                    'plan_id' => $post->content_plan_id,
                    'plan_name' => $post->plan?->client?->name ?? ($post->plan?->plan_type ? "خطة {$post->plan->plan_type}" : "خطة #{$post->content_plan_id}"),
                    'post_type' => $post->post_type ?? 'منشور',
                    'designer_id' => $post->designer?->id,
                    'designer_name' => $post->designer?->name ?? 'غير محدد',
                    'designer_phone' => $post->designer?->phone ?? null,
                    'designer_job' => $post->designer?->job_title ?? 'مصمم',
                    'target_date' => $post->target_date ? Carbon::parse($post->target_date)->format('Y-m-d') : null,
                    'deadline' => $post->deadline ? Carbon::parse($post->deadline)->format('Y-m-d H:i') : null,
                    'days_overdue' => $daysOverdue,
                    'type' => 'post',
                ];
            });
        } elseif ($type === 'rejected_posts') {
            $title = 'المنشورات المرفوضة في المراجعة';
            $icon = '❌';
            $postQuery = PlanPost::operationalActive()->with([
                'plan:id,plan_type,client_id',
                'plan.client:id,name',
                'designer:id,name,phone,job_title',
                'reviewer:id,name,phone'
            ])
            ->where(function($q) {
                $q->where('review_status', 'مرفوض')
                  ->orWhere('manager_review_status', 'مرفوض');
            });

            if ($startDate && $endDate) {
                $postQuery->where(function($q) use ($startDate, $endDate) {
                    $q->whereBetween('target_date', [$startDate, $endDate])
                      ->orWhere(function($sub) use ($startDate, $endDate) {
                          $sub->whereNull('target_date')->whereBetween('deadline', [$startDate, $endDate]);
                      });
                });
            }

            $totalCount = (clone $postQuery)->count();
            $posts = $postQuery->orderBy('updated_at', 'desc')->take($limit)->get();

            $items = $posts->map(function($post) {
                $displayTitle = $post->objective ?: ($post->detailed_idea ?: ($post->caption ?: "منشور رقم #{$post->id}"));

                // استخراج سبب الرفض الأحدث
                $reason = null;
                if (!empty($post->manager_rejection_history) && is_array($post->manager_rejection_history)) {
                    $last = end($post->manager_rejection_history);
                    $reason = $last['reason'] ?? null;
                }
                if (!$reason && !empty($post->rejection_history) && is_array($post->rejection_history)) {
                    $last = end($post->rejection_history);
                    $reason = $last['reason'] ?? null;
                }

                return [
                    'id' => $post->id,
                    'title' => Str::limit($displayTitle, 90),
                    'plan_id' => $post->content_plan_id,
                    'plan_name' => $post->plan?->client?->name ?? ($post->plan?->plan_type ? "خطة {$post->plan->plan_type}" : "خطة #{$post->content_plan_id}"),
                    'post_type' => $post->post_type ?? 'منشور',
                    'designer_id' => $post->designer?->id,
                    'designer_name' => $post->designer?->name ?? 'غير محدد',
                    'designer_phone' => $post->designer?->phone ?? null,
                    'designer_job' => $post->designer?->job_title ?? 'مصمم',
                    'target_date' => $post->target_date ? Carbon::parse($post->target_date)->format('Y-m-d') : null,
                    'rejection_reason' => $reason ?: 'تعديلات مطلوبة بناءً على مراجعة الجودة',
                    'rejected_by' => $post->manager_review_status === 'مرفوض' ? 'المدير' : ($post->reviewer?->name ?? 'المراجع'),
                    'type' => 'rejected_post',
                ];
            });
        }

        return response()->json([
            'status' => 'success',
            'type' => $type,
            'title' => $title,
            'icon' => $icon,
            'count' => $items->count(),
            'total_count' => $totalCount,
            'data' => $items->values(),
            'time_horizon' => [
                'range' => $horizon['range'],
                'label' => $horizon['label'],
            ]
        ]);
    }
}
