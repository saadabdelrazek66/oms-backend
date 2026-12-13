<?php

namespace App\Modules\Archive\Controllers;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\ClientCredential;
use App\Models\ContentPlan;
use App\Models\Department;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\User;
use App\Modules\Archive\Models\ArchiveExternalItem;
use App\Modules\Archive\Models\ArchiveFolder;
use App\Modules\Archive\Services\ArchiveLifecycleService;
use App\Modules\Archive\Services\AutoArchiveService;
use App\Modules\Pricing\Models\PricingService;
use App\Modules\Pricing\Models\Quotation;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Modules\Subscriptions\Models\Subscription;
use App\Services\SettingService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ArchiveController extends Controller
{
    private const MODULE_META = [
        'projects' => [
            'class' => Project::class,
            'item_type' => 'project',
            'label' => 'مشروع',
            'with' => ['archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'name', 'status', 'start_date', 'end_date', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived'],
        ],
        'content_plans' => [
            'class' => ContentPlan::class,
            'item_type' => 'content_plan',
            'label' => 'خطة محتوى',
            'with' => ['client:id,name', 'archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'client_id', 'name', 'plan_type', 'status', 'end_date', 'planned_delivery_date', 'final_link', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived'],
        ],
        'plan_posts' => [
            'class' => PlanPost::class,
            'item_type' => 'plan_post',
            'label' => 'منشور',
            'with' => ['plan:id,name,client_id', 'plan.client:id,name', 'designer:id,name', 'archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'content_plan_id', 'designer_id', 'objective', 'detailed_idea', 'post_type', 'actual_publish_status', 'target_date', 'deadline', 'final_delivery_link', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived'],
        ],
        'quick_tasks' => [
            'class' => QuickTask::class,
            'item_type' => 'quick_task',
            'label' => 'مهمة سريعة',
            'with' => ['assignee:id,name', 'creator:id,name', 'archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'created_by', 'assigned_to', 'title', 'status', 'deadline', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived'],
        ],
        'clients' => [
            'class' => Client::class,
            'item_type' => 'client',
            'label' => 'عميل',
            'with' => ['salesRep:id,name', 'archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'name', 'sales_rep_id', 'phones', 'emails', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived', 'created_at'],
        ],
        'client_credentials' => [
            'class' => ClientCredential::class,
            'item_type' => 'client_credential',
            'label' => 'حساب خزنة',
            'with' => ['client:id,name', 'archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'client_id', 'platform', 'login_url', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived', 'created_at'],
        ],
        'quotations' => [
            'class' => Quotation::class,
            'item_type' => 'quotation',
            'label' => 'عرض سعر',
            'with' => ['client:id,name', 'archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'quotation_number', 'document_type', 'status', 'title', 'client_id', 'client_name', 'client_company', 'total_amount', 'currency', 'issue_date', 'valid_until', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived'],
        ],
        'pricing_services' => [
            'class' => PricingService::class,
            'item_type' => 'pricing_service',
            'label' => 'خدمة تسعير',
            'with' => ['category:id,name', 'archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'category_id', 'code', 'name', 'billing_type', 'unit_price', 'currency', 'is_active', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived', 'created_at'],
        ],
        'subscriptions' => [
            'class' => Subscription::class,
            'item_type' => 'subscription',
            'label' => 'اشتراك',
            'with' => ['archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'name', 'category', 'provider_name', 'domain_or_identifier', 'amount', 'currency', 'billing_cycle', 'status', 'next_expiry_date', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived'],
        ],
        'departments' => [
            'class' => Department::class,
            'item_type' => 'department',
            'label' => 'قسم',
            'with' => ['archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'name', 'description', 'weekend_days', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived', 'created_at'],
        ],
        'users' => [
            'class' => User::class,
            'item_type' => 'user',
            'label' => 'مستخدم',
            'with' => ['departments:id,name', 'archivedByUser:id,name', 'archiveFolder:id,name'],
            'columns' => ['id', 'name', 'email', 'role', 'job_title', 'work_type', 'hire_date', 'archive_folder_id', 'archived_at', 'archived_by', 'archive_reason', 'is_auto_archived', 'created_at'],
        ],
    ];

    private const ARABIC_MONTHS = [
        1 => 'يناير',
        2 => 'فبراير',
        3 => 'مارس',
        4 => 'أبريل',
        5 => 'مايو',
        6 => 'يونيو',
        7 => 'يوليو',
        8 => 'أغسطس',
        9 => 'سبتمبر',
        10 => 'أكتوبر',
        11 => 'نوفمبر',
        12 => 'ديسمبر',
    ];

    public function __construct(
        private ArchiveLifecycleService $lifecycleService,
        private AutoArchiveService $autoArchiveService
    ) {}

    /**
     * GET /api/archive/stats
     */
    public function stats()
    {
        ArchiveFolder::ensureSystemFolders();

        $counts = [];
        $totalSystem = 0;

        foreach (self::MODULE_META as $moduleKey => $meta) {
            /** @var class-string<Model> $class */
            $class = $meta['class'];
            $count = $class::archived()->count();
            $counts[$moduleKey] = $count;
            $totalSystem += $count;
        }

        $externalCount = ArchiveExternalItem::count();
        $customFoldersCount = ArchiveFolder::where('is_system', false)->count();
        $autoEnabled = (bool) SettingService::get('auto_archive_enabled', true);

        return response()->json([
            'counts' => array_merge($counts, [
                'external_items' => $externalCount,
                'custom_folders' => $customFoldersCount,
                'total_items' => $totalSystem + $externalCount,
            ]),
            'auto_archive_enabled' => $autoEnabled,
        ]);
    }

    /**
     * GET /api/archive/tree
     */
    public function tree(Request $request)
    {
        ArchiveFolder::ensureSystemFolders();

        $folders = ArchiveFolder::orderByDesc('is_system')
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name', 'module_key', 'is_system', 'color', 'icon', 'description']);

        $includeVault = $this->canViewVault($request->user());
        $directCounts = $this->computeFolderItemCounts($includeVault);
        $byParent = $folders->groupBy(fn ($f) => $f->parent_id ?? 0);

        $buildTree = function ($parentId) use (&$buildTree, $byParent, $directCounts) {
            return ($byParent->get($parentId) ?? collect())->map(function (ArchiveFolder $folder) use (&$buildTree, $directCounts) {
                $children = $buildTree($folder->id)->values();
                $directCount = (int) ($directCounts[$folder->id] ?? 0);
                $totalCount = $directCount + (int) $children->sum('total_items_count');

                return [
                    'id' => $folder->id,
                    'parent_id' => $folder->parent_id,
                    'name' => $folder->name,
                    'module_key' => $folder->module_key,
                    'is_system' => (bool) $folder->is_system,
                    'color' => $folder->color,
                    'icon' => $folder->icon,
                    'description' => $folder->description,
                    'direct_items_count' => $directCount,
                    'total_items_count' => $totalCount,
                    'items_count' => $totalCount,
                    'children_count' => $children->count(),
                    'children' => $children,
                ];
            })->values();
        };

        $defaultFolders = $folders
            ->where('is_system', true)
            ->whereNull('parent_id')
            ->whereNotNull('module_key')
            ->pluck('id', 'module_key')
            ->all();

        return response()->json([
            'tree' => $buildTree(0),
            'default_folders' => $defaultFolders,
            'can_create_folders' => $this->canCreateFolders($request->user()),
        ]);
    }

    /**
     * GET /api/archive/browse
     */
    public function browse(Request $request)
    {
        ArchiveFolder::ensureSystemFolders();

        $folderId = $request->filled('folder_id') ? (int) $request->input('folder_id') : null;
        $year = $request->filled('year') ? (int) $request->input('year') : null;
        $month = $request->filled('month') ? (int) $request->input('month') : null;
        $search = trim((string) $request->input('search', ''));
        $typeFilter = trim((string) $request->input('type', 'all'));
        $autoFilter = trim((string) $request->input('auto_filter', 'all'));
        $sort = trim((string) $request->input('sort', 'newest'));

        $currentFolder = null;
        $breadcrumbs = [];

        if ($folderId !== null) {
            $currentFolder = ArchiveFolder::findOrFail($folderId);
            $breadcrumbs = $currentFolder->getBreadcrumbs();

            if ($year !== null) {
                $breadcrumbs[] = [
                    'id' => $currentFolder->id,
                    'name' => (string) $year,
                    'icon' => '📅',
                    'is_virtual' => true,
                    'year' => $year,
                    'month' => null,
                ];
                if ($month !== null && isset(self::ARABIC_MONTHS[$month])) {
                    $breadcrumbs[] = [
                        'id' => $currentFolder->id,
                        'name' => self::ARABIC_MONTHS[$month] . " {$year}",
                        'icon' => '🗓️',
                        'is_virtual' => true,
                        'year' => $year,
                        'month' => $month,
                    ];
                }
            }
        }

        $includeVault = $this->canViewVault($request->user());
        $totalsByFolder = $this->computeRecursiveFolderTotals($includeVault);

        // 1. Subfolders inside current folder (or root folders if folder_id is null)
        $foldersQuery = ArchiveFolder::query();
        if ($search !== '') {
            $foldersQuery->where('name', 'like', "%{$search}%");
        } elseif ($year === null && $month === null) {
            if ($folderId === null) {
                $foldersQuery->whereNull('parent_id');
            } else {
                $foldersQuery->where('parent_id', $folderId);
            }
        } else {
            // Inside virtual Year/Month directory -> no duplicate real folder list
            $foldersQuery->whereRaw('1 = 0');
        }

        $folders = $foldersQuery
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name', 'slug', 'module_key', 'is_system', 'color', 'icon', 'description', 'created_at'])
            ->map(function (ArchiveFolder $f) use ($totalsByFolder) {
                $counts = $totalsByFolder[$f->id] ?? ['direct' => 0, 'total' => 0];
                return [
                    'id' => $f->id,
                    'parent_id' => $f->parent_id,
                    'name' => $f->name,
                    'slug' => $f->slug,
                    'module_key' => $f->module_key,
                    'is_system' => (bool) $f->is_system,
                    'color' => $f->color,
                    'icon' => $f->icon,
                    'description' => $f->description,
                    'direct_items_count' => $counts['direct'],
                    'total_items_count' => $counts['total'],
                    'items_count' => $counts['total'],
                    'created_at' => $f->created_at?->format('Y-m-d H:i:s'),
                ];
            })
            ->values();

        // 2. Collect archived system items
        $systemItems = collect();
        $shouldIncludeSystem = !in_array($typeFilter, ['external_file', 'external_link', 'external_note'], true);

        if ($shouldIncludeSystem) {
            $targetModules = array_keys(self::MODULE_META);
            if (array_key_exists($typeFilter, self::MODULE_META)) {
                $targetModules = [$typeFilter];
            }

            foreach ($targetModules as $moduleKey) {
                if ($moduleKey === 'client_credentials' && !$this->canViewVault($request->user())) {
                    continue;
                }

                $meta = self::MODULE_META[$moduleKey];
                /** @var class-string<Model> $class */
                $class = $meta['class'];

                $q = $class::archived()->with($meta['with']);

                if ($search === '' && $currentFolder !== null) {
                    $q->where('archive_folder_id', $currentFolder->id);
                } elseif ($search === '' && $currentFolder === null) {
                    // At Root (without search), items sit inside their folders rather than cluttering Drive Root
                    continue;
                }

                if ($autoFilter === 'auto') {
                    $q->where('is_auto_archived', true);
                } elseif ($autoFilter === 'manual') {
                    $q->where('is_auto_archived', false);
                }

                $rows = $q->get($meta['columns'])->map(fn (Model $item) => $this->serializeSystemItem($item, $moduleKey));
                $systemItems = $systemItems->concat($rows);
            }
        }

        // 3. Collect external vault items (visible at root if folder_id === null, inside target folder, or in global search)
        $externalItems = collect();
        $shouldIncludeExternal = !array_key_exists($typeFilter, self::MODULE_META);

        if ($shouldIncludeExternal && $autoFilter !== 'auto') {
            $extQ = ArchiveExternalItem::with(['creator:id,name', 'folder:id,name']);

            if ($search !== '') {
                $extQ->where(function ($q) use ($search) {
                    $q->where('title', 'like', "%{$search}%")
                      ->orWhere('description', 'like', "%{$search}%")
                      ->orWhere('file_name', 'like', "%{$search}%");
                });
            } elseif ($year === null && $month === null) {
                if ($folderId === null) {
                    $extQ->whereNull('folder_id');
                } else {
                    $extQ->where('folder_id', $folderId);
                }
            } else {
                $extQ->where('folder_id', $folderId);
            }

            if ($typeFilter === 'external_file') {
                $extQ->where('item_type', 'file');
            } elseif ($typeFilter === 'external_link') {
                $extQ->where('item_type', 'link');
            } elseif ($typeFilter === 'external_note') {
                $extQ->where('item_type', 'note');
            }

            $externalItems = $extQ
                ->get(['id', 'folder_id', 'created_by', 'item_type', 'title', 'file_name', 'external_url', 'description', 'mime_type', 'file_size', 'tags', 'reference_date', 'created_at'])
                ->map(fn (ArchiveExternalItem $ext) => $this->serializeExternalItem($ext));
        }

        $allItems = $systemItems->concat($externalItems);

        // Apply text search across serialized system items when searching globally
        if ($search !== '') {
            $needle = mb_strtolower($search);
            $allItems = $allItems->filter(function (array $item) use ($needle) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $item['title'] ?? '',
                    $item['subtitle'] ?? '',
                    $item['archive_reason'] ?? '',
                    $item['meta']['client_name'] ?? '',
                ])));
                return str_contains($haystack, $needle);
            });
        }

        // 4. Build virtual Year / Month folders inside System Root folders (when not searching)
        $virtualFolders = collect();
        if ($search === '' && $currentFolder !== null && $currentFolder->is_system && $currentFolder->module_key) {
            if ($year === null) {
                $virtualFolders = $allItems
                    ->groupBy(fn ($i) => $this->extractYear($i['reference_date'] ?: $i['archived_at']))
                    ->sortKeysDesc()
                    ->map(fn ($group, $yr) => [
                        'is_virtual' => true,
                        'kind' => 'year',
                        'year' => (int) $yr,
                        'month' => null,
                        'name' => (string) $yr,
                        'icon' => '📅',
                        'items_count' => $group->count(),
                    ])
                    ->values();
            } elseif ($month === null) {
                $yearItems = $allItems->filter(
                    fn ($i) => $this->extractYear($i['reference_date'] ?: $i['archived_at']) === $year
                );
                $virtualFolders = $yearItems
                    ->groupBy(fn ($i) => $this->extractMonth($i['reference_date'] ?: $i['archived_at']))
                    ->sortKeysDesc()
                    ->map(fn ($group, $mo) => [
                        'is_virtual' => true,
                        'kind' => 'month',
                        'year' => $year,
                        'month' => (int) $mo,
                        'name' => (self::ARABIC_MONTHS[(int) $mo] ?? (string) $mo) . " {$year}",
                        'icon' => '🗓️',
                        'items_count' => $group->count(),
                    ])
                    ->values();
            }
        }

        // Filter items by selected virtual Year / Month
        if ($year !== null) {
            $allItems = $allItems->filter(function ($i) use ($year, $month) {
                $dateStr = $i['reference_date'] ?: $i['archived_at'];
                if ($this->extractYear($dateStr) !== $year) {
                    return false;
                }
                if ($month !== null && $this->extractMonth($dateStr) !== $month) {
                    return false;
                }
                return true;
            });
        }

        // Sort items
        $sortedItems = match ($sort) {
            'oldest' => $allItems->sortBy('archived_at')->values(),
            'name' => $allItems->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            default => $allItems->sortByDesc('archived_at')->values(),
        };

        return response()->json([
            'current_folder' => $currentFolder ? [
                'id' => $currentFolder->id,
                'parent_id' => $currentFolder->parent_id,
                'name' => $currentFolder->name,
                'module_key' => $currentFolder->module_key,
                'is_system' => (bool) $currentFolder->is_system,
                'color' => $currentFolder->color,
                'icon' => $currentFolder->icon,
                'description' => $currentFolder->description,
            ] : null,
            'breadcrumbs' => $breadcrumbs,
            'folders' => $folders,
            'virtual_folders' => $virtualFolders,
            'items' => $sortedItems,
        ]);
    }

    /**
     * POST /api/archive/folders
     */
    public function storeFolder(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'parent_id' => ['nullable', 'integer', 'exists:archive_folders,id'],
            'color' => ['nullable', 'string', 'max:32'],
            'icon' => ['nullable', 'string', 'max:16'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        $cleanName = trim($validated['name']);
        $parentId = isset($validated['parent_id']) ? (int) $validated['parent_id'] : null;

        if ($this->hasSiblingWithName($cleanName, $parentId)) {
            return response()->json([
                'message' => 'يوجد مجلد بنفس الاسم داخل هذا المسار بالفعل.',
            ], 422);
        }

        $baseSlug = Str::slug($cleanName) ?: 'folder-' . Str::lower(Str::random(6));
        $slug = $baseSlug;
        $counter = 2;
        while (ArchiveFolder::where('slug', $slug)->exists()) {
            $slug = "{$baseSlug}-{$counter}";
            $counter++;
        }

        $folder = ArchiveFolder::create([
            'parent_id' => $parentId,
            'name' => $cleanName,
            'slug' => $slug,
            'module_key' => null,
            'is_system' => false,
            'color' => $validated['color'] ?? '#6366f1',
            'icon' => $validated['icon'] ?? '📁',
            'description' => $validated['description'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        activity('Archive')
            ->causedBy($request->user())
            ->performedOn($folder)
            ->log("إنشاء مجلد أرشيف مخصص: {$folder->name}");

        return response()->json([
            'message' => 'تم إنشاء المجلد بنجاح.',
            'data' => [
                'id' => $folder->id,
                'parent_id' => $folder->parent_id,
                'name' => $folder->name,
                'slug' => $folder->slug,
                'module_key' => $folder->module_key,
                'is_system' => false,
                'color' => $folder->color,
                'icon' => $folder->icon,
                'description' => $folder->description,
                'direct_items_count' => 0,
                'total_items_count' => 0,
                'items_count' => 0,
                'children_count' => 0,
                'children' => [],
                'breadcrumbs' => $folder->getBreadcrumbs(),
            ],
        ], 201);
    }

    /**
     * PUT /api/archive/folders/{folder}
     */
    public function updateFolder(Request $request, ArchiveFolder $folder)
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'parent_id' => ['nullable', 'integer', 'exists:archive_folders,id'],
            'color' => ['nullable', 'string', 'max:32'],
            'icon' => ['nullable', 'string', 'max:16'],
            'description' => ['nullable', 'string', 'max:500'],
        ]);

        if ($folder->is_system && array_key_exists('parent_id', $validated) && $validated['parent_id'] !== $folder->parent_id) {
            return response()->json([
                'message' => 'لا يمكن نقل مجلدات النظام الرئيسية.',
            ], 422);
        }

        if (array_key_exists('parent_id', $validated) && $validated['parent_id'] !== null) {
            $newParentId = (int) $validated['parent_id'];
            if ($newParentId === $folder->id || $this->isDescendantFolder($folder->id, $newParentId)) {
                return response()->json([
                    'message' => 'لا يمكن نقل المجلد داخل نفسه أو أحد مجلداته الفرعية.',
                ], 422);
            }
        }

        $targetName = array_key_exists('name', $validated) ? trim($validated['name']) : $folder->name;
        $targetParentId = array_key_exists('parent_id', $validated) ? ($validated['parent_id'] !== null ? (int) $validated['parent_id'] : null) : $folder->parent_id;

        if ($this->hasSiblingWithName($targetName, $targetParentId, $folder->id)) {
            return response()->json([
                'message' => 'يوجد مجلد بنفس الاسم داخل هذا المسار بالفعل.',
            ], 422);
        }

        $payload = collect($validated)->only(['name', 'parent_id', 'color', 'icon', 'description'])->all();
        if (isset($payload['name'])) {
            $payload['name'] = trim($payload['name']);
        }
        $folder->fill($payload);
        $folder->save();

        activity('Archive')
            ->causedBy($request->user())
            ->performedOn($folder)
            ->log("تعديل مجلد الأرشيف: {$folder->name}");

        return response()->json([
            'message' => 'تم تحديث المجلد بنجاح.',
            'data' => $folder,
        ]);
    }

    /**
     * DELETE /api/archive/folders/{folder}
     */
    public function destroyFolder(Request $request, ArchiveFolder $folder)
    {
        if ($folder->is_system) {
            return response()->json([
                'message' => 'لا يمكن حذف مجلدات النظام الرئيسية.',
            ], 422);
        }

        if ($folder->children()->exists() || $folder->externalItems()->exists()) {
            return response()->json([
                'message' => 'يرجى تفريغ المجلد من المجلدات الفرعية والملفات الخارجية أولاً قبل حذفه.',
            ], 422);
        }

        DB::transaction(function () use ($folder) {
            ArchiveFolder::ensureSystemFolders();
            $rootMap = ArchiveFolder::where('is_system', true)
                ->whereNull('parent_id')
                ->pluck('id', 'module_key')
                ->all();

            // Return any archived system items inside this custom folder back to their module root folder
            foreach (self::MODULE_META as $moduleKey => $meta) {
                /** @var class-string<Model> $class */
                $class = $meta['class'];
                $fallbackRootId = $rootMap[$moduleKey] ?? null;
                $class::where('archive_folder_id', $folder->id)
                    ->update(['archive_folder_id' => $fallbackRootId]);
            }

            $folder->delete();
        });

        activity('Archive')
            ->causedBy($request->user())
            ->log("حذف مجلد الأرشيف المخصص: {$folder->name}");

        return response()->json([
            'message' => 'تم حذف المجلد بنجاح.',
        ]);
    }

    /**
     * POST /api/archive/external-items
     */
    public function storeExternalItem(Request $request)
    {
        $validated = $request->validate([
            'folder_id' => ['nullable', 'integer', 'exists:archive_folders,id'],
            'item_type' => ['required', Rule::in(['file', 'link', 'note'])],
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:5000'],
            'reference_date' => ['nullable', 'date'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['string', 'max:40'],
            'external_url' => [
                Rule::requiredIf($request->input('item_type') === 'link'),
                'nullable',
                'url',
                'max:1000',
            ],
            'file' => [
                Rule::requiredIf($request->input('item_type') === 'file'),
                'nullable',
                'file',
                'max:25600', // 25 MB
                'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv,zip,rar,png,jpg,jpeg,webp,mp4,mov,mp3,wav,ogg',
            ],
        ]);

        if (($validated['item_type'] ?? '') === 'link' && !empty($validated['external_url'])) {
            $scheme = strtolower((string) parse_url($validated['external_url'], PHP_URL_SCHEME));
            if (!in_array($scheme, ['http', 'https'], true)) {
                return response()->json([
                    'message' => 'يُسمح فقط بروابط http و https المعتمدة.',
                ], 422);
            }
        }

        $fileData = [
            'file_path' => null,
            'file_name' => null,
            'mime_type' => null,
            'file_size' => null,
        ];

        if ($validated['item_type'] === 'file' && $request->hasFile('file')) {
            $uploaded = $request->file('file');
            $originalName = $this->sanitizeFilename($uploaded->getClientOriginalName());
            $ext = strtolower($uploaded->getClientOriginalExtension() ?: 'bin');
            $storedName = Str::uuid()->toString() . '.' . $ext;
            $storedPath = $uploaded->storeAs('archive_vault/' . date('Y/m'), $storedName, 'local');

            $fileData = [
                'file_path' => $storedPath,
                'file_name' => $originalName,
                'mime_type' => $uploaded->getMimeType() ?: 'application/octet-stream',
                'file_size' => $uploaded->getSize(),
            ];
        }

        $item = ArchiveExternalItem::create([
            'folder_id' => $validated['folder_id'] ?? null,
            'item_type' => $validated['item_type'],
            'title' => trim($validated['title']),
            'description' => $validated['description'] ?? null,
            'file_path' => $fileData['file_path'],
            'file_name' => $fileData['file_name'],
            'mime_type' => $fileData['mime_type'],
            'file_size' => $fileData['file_size'],
            'external_url' => $validated['item_type'] === 'link' ? $validated['external_url'] : null,
            'tags' => $validated['tags'] ?? null,
            'reference_date' => $validated['reference_date'] ?? now()->toDateString(),
            'created_by' => $request->user()->id,
        ]);

        $item->load(['creator:id,name', 'folder:id,name']);

        activity('Archive')
            ->causedBy($request->user())
            ->performedOn($item)
            ->log("أرشفة عنصر خارجي ({$item->item_type}): {$item->title}");

        return response()->json([
            'message' => 'تم حفظ العنصر في الأرشيف بنجاح.',
            'data' => $this->serializeExternalItem($item),
        ], 201);
    }

    /**
     * GET /api/archive/external-items/{item}/download
     */
    public function downloadExternalItem(Request $request, ArchiveExternalItem $item)
    {
        if ($item->item_type !== 'file' || empty($item->file_path)) {
            return response()->json(['message' => 'هذا العنصر لا يحتوي على ملف قابل للتحميل.'], 404);
        }

        if (!Storage::disk('local')->exists($item->file_path)) {
            return response()->json(['message' => 'الملف المطلوب غير موجود على الخادم.'], 404);
        }

        $downloadName = $this->sanitizeFilename($item->file_name ?: ('archive-file-' . $item->id));

        if ($request->boolean('inline')) {
            $safeInlineMimes = ['application/pdf', 'image/png', 'image/jpeg', 'image/webp', 'video/mp4', 'audio/mpeg', 'audio/wav', 'audio/ogg'];
            $mime = (string) ($item->mime_type ?? '');
            if (in_array($mime, $safeInlineMimes, true)) {
                return Storage::disk('local')->response($item->file_path, $downloadName, [
                    'Content-Type' => $mime,
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }
        }

        return Storage::disk('local')->download($item->file_path, $downloadName, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * DELETE /api/archive/external-items/{item}
     */
    public function destroyExternalItem(Request $request, ArchiveExternalItem $item)
    {
        if ($item->item_type === 'file' && !empty($item->file_path)) {
            Storage::disk('local')->delete($item->file_path);
        }

        $title = $item->title;
        $item->delete();

        activity('Archive')
            ->causedBy($request->user())
            ->log("حذف عنصر خارجي من الأرشيف: {$title}");

        return response()->json([
            'message' => 'تم حذف العنصر من الأرشيف.',
        ]);
    }

    /**
     * POST /api/archive/items/archive
     */
    public function archiveItems(Request $request)
    {
        $targets = $this->validateTargetItems($request);
        if ($this->targetsIncludeModule($targets, 'client_credentials') && !$this->canManageVault($request->user())) {
            return response()->json([
                'message' => 'غير مصرح لك بأرشفة حسابات خزنة العملاء؛ يتطلب صلاحية إدارة الخزنة (vault.manage).',
            ], 403);
        }

        $extra = $request->validate([
            'folder_id' => ['nullable', 'integer', 'exists:archive_folders,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $folderId = isset($extra['folder_id']) ? (int) $extra['folder_id'] : null;
        $reason = $extra['reason'] ?? 'أرشفة يدوية';
        $userId = $request->user()->id;

        $archivedCount = 0;
        $cleanedAllocations = 0;
        $skipped = 0;
        $warnings = [];
        $resolvedFolderIds = [];

        foreach ($targets as $target) {
            $model = $this->findTargetModel($target['module_key'], $target['id']);
            if (!$model) {
                $skipped++;
                continue;
            }
            if ($model->isArchived()) {
                $skipped++;
                continue;
            }

            if ($model instanceof User) {
                if ((int) $model->id === (int) $userId) {
                    return response()->json([
                        'message' => 'لا يمكنك أرشفة حسابك الحالي أثناء تسجيل الدخول.',
                    ], 422);
                }

                $hasAnotherManager = User::unarchived()
                    ->where('role', Role::MANAGER->value)
                    ->where('id', '!=', $model->id)
                    ->exists();
                if ($model->isManager() && !$hasAnotherManager) {
                    return response()->json([
                        'message' => 'لا يمكن أرشفة آخر مدير نشط في المنظومة.',
                    ], 422);
                }
            }

            if ($model instanceof Department) {
                $activeUsersCount = $model->users()->unarchived()->count();
                $activeProjectsCount = $model->projects()->unarchived()->count();
                if ($activeUsersCount > 0 || $activeProjectsCount > 0) {
                    $warnings[] = "تنبيه: القسم ({$model->name}) ما زال مرتبطاً بـ {$activeUsersCount} مستخدم نشط و {$activeProjectsCount} مشروع نشط.";
                }
            }

            $res = $this->lifecycleService->archive($model, $userId, $reason, $folderId, false);
            $archivedCount++;
            $cleanedAllocations += (int) ($res['cleaned_allocations'] ?? 0);
            if (!empty($res['folder_id'])) {
                $resolvedFolderIds[] = (int) $res['folder_id'];
            }
        }

        $primaryFolderId = $folderId ?? ($resolvedFolderIds[0] ?? null);
        $folderMeta = null;
        if ($primaryFolderId !== null) {
            $targetFolder = ArchiveFolder::find($primaryFolderId);
            if ($targetFolder) {
                $folderMeta = [
                    'id' => $targetFolder->id,
                    'name' => $targetFolder->name,
                    'icon' => $targetFolder->icon,
                    'color' => $targetFolder->color,
                    'breadcrumbs' => $targetFolder->getBreadcrumbs(),
                ];
            }
        }

        if ($archivedCount > 0) {
            activity('Archive')
                ->causedBy($request->user())
                ->log("أرشفة يدوية لعدد ({$archivedCount}) عنصر إلى الأرشيف المركزي.");
        }

        return response()->json([
            'message' => $archivedCount > 0
                ? "تمت أرشفة {$archivedCount} عنصر بنجاح."
                : 'لم يتم العثور على عناصر نشطة للأرشفة.',
            'archived_count' => $archivedCount,
            'skipped_count' => $skipped,
            'cleaned_allocations' => $cleanedAllocations,
            'folder_id' => $primaryFolderId,
            'folder' => $folderMeta,
            'warnings' => $warnings,
        ]);
    }

    /**
     * POST /api/archive/items/restore
     */
    public function restoreItems(Request $request)
    {
        $targets = $this->validateTargetItems($request);
        if ($this->targetsIncludeModule($targets, 'client_credentials') && !$this->canManageVault($request->user())) {
            return response()->json([
                'message' => 'غير مصرح لك باستعادة حسابات خزنة العملاء؛ يتطلب صلاحية إدارة الخزنة (vault.manage).',
            ], 403);
        }

        $restoredCount = 0;
        $skipped = 0;

        foreach ($targets as $target) {
            $model = $this->findTargetModel($target['module_key'], $target['id']);
            if (!$model || !$model->isArchived()) {
                $skipped++;
                continue;
            }

            $this->lifecycleService->restore($model);
            $restoredCount++;
        }

        if ($restoredCount > 0) {
            activity('Archive')
                ->causedBy($request->user())
                ->log("استعادة ({$restoredCount}) عنصر من الأرشيف إلى النظام النشط.");
        }

        return response()->json([
            'message' => $restoredCount > 0
                ? "تمت استعادة {$restoredCount} عنصر إلى صفحاتها التشغيلية بنجاح."
                : 'لم يتم العثور على عناصر مؤرشفة للاستعادة.',
            'restored_count' => $restoredCount,
            'skipped_count' => $skipped,
        ]);
    }

    /**
     * POST /api/archive/items/move
     */
    public function moveItems(Request $request)
    {
        $validated = $request->validate([
            'folder_id' => ['nullable', 'integer', 'exists:archive_folders,id'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.module_key' => ['required', 'string', Rule::in(array_merge(array_keys(self::MODULE_META), ['external']))],
            'items.*.id' => ['required', 'integer', 'min:1'],
        ]);

        $targetFolderId = isset($validated['folder_id']) ? (int) $validated['folder_id'] : null;
        $movedCount = 0;

        foreach ($validated['items'] as $entry) {
            if ($entry['module_key'] === 'external') {
                $ext = ArchiveExternalItem::find((int) $entry['id']);
                if ($ext) {
                    $ext->folder_id = $targetFolderId;
                    $ext->save();
                    $movedCount++;
                }
                continue;
            }

            if ($targetFolderId === null) {
                ArchiveFolder::ensureSystemFolders();
                $resolvedId = ArchiveFolder::where('module_key', $entry['module_key'])
                    ->where('is_system', true)
                    ->whereNull('parent_id')
                    ->value('id');
            } else {
                $resolvedId = $targetFolderId;
            }

            $model = $this->findTargetModel($entry['module_key'], (int) $entry['id']);
            if ($model && $model->isArchived()) {
                $model->archive_folder_id = $resolvedId;
                $model->saveQuietly();
                $movedCount++;
            }
        }

        if ($movedCount > 0) {
            activity('Archive')
                ->causedBy($request->user())
                ->log("نقل ({$movedCount}) عنصر داخل مجلدات الأرشيف.");
        }

        return response()->json([
            'message' => "تم نقل {$movedCount} عنصر بنجاح.",
            'moved_count' => $movedCount,
        ]);
    }

    /**
     * POST /api/archive/run-auto
     */
    public function runAutoArchive(Request $request)
    {
        $validated = $request->validate([
            'dry_run' => ['nullable', 'boolean'],
            'force' => ['nullable', 'boolean'],
        ]);

        $result = $this->autoArchiveService->run(
            (bool) ($validated['dry_run'] ?? false),
            (bool) ($validated['force'] ?? false),
            $request->user()->id
        );

        return response()->json([
            'message' => ($result['skipped'] ?? false)
                ? 'الأرشفة التلقائية معطلة حالياً في الإعدادات.'
                : (($result['dry_run'] ?? false)
                    ? "معاينة: يوجد {$result['total']} عنصر مؤهل للأرشفة التلقائية."
                    : "تم فحص الأرشيف التلقائي وأرشفة {$result['total']} عنصر."),
            'result' => $result,
        ]);
    }

    private function validateTargetItems(Request $request): array
    {
        $validModules = array_keys(self::MODULE_META);

        if ($request->has('items')) {
            $data = $request->validate([
                'items' => ['required', 'array', 'min:1', 'max:100'],
                'items.*.module_key' => ['required', Rule::in($validModules)],
                'items.*.id' => ['required', 'integer', 'min:1'],
            ]);
            return array_map(fn ($i) => [
                'module_key' => $i['module_key'],
                'id' => (int) $i['id'],
            ], $data['items']);
        }

        $data = $request->validate([
            'module_key' => ['required', Rule::in($validModules)],
            'id' => ['required', 'integer', 'min:1'],
        ]);

        return [[
            'module_key' => $data['module_key'],
            'id' => (int) $data['id'],
        ]];
    }

    private function findTargetModel(string $moduleKey, int $id): ?Model
    {
        $meta = self::MODULE_META[$moduleKey] ?? null;
        if (!$meta) {
            return null;
        }

        /** @var class-string<Model> $class */
        $class = $meta['class'];
        return $class::find($id);
    }

    private function computeFolderItemCounts(bool $includeVault = true): array
    {
        $counts = [];

        $addCounts = function ($rows) use (&$counts) {
            foreach ($rows as $row) {
                if ($row->folder_id !== null) {
                    $fid = (int) $row->folder_id;
                    $counts[$fid] = ($counts[$fid] ?? 0) + (int) $row->agg_count;
                }
            }
        };

        foreach (self::MODULE_META as $moduleKey => $meta) {
            if ($moduleKey === 'client_credentials' && !$includeVault) {
                continue;
            }
            /** @var class-string<Model> $class */
            $class = $meta['class'];
            $rows = $class::archived()
                ->whereNotNull('archive_folder_id')
                ->selectRaw('archive_folder_id as folder_id, COUNT(*) as agg_count')
                ->groupBy('archive_folder_id')
                ->get();
            $addCounts($rows);
        }

        $extRows = ArchiveExternalItem::whereNotNull('folder_id')
            ->selectRaw('folder_id, COUNT(*) as agg_count')
            ->groupBy('folder_id')
            ->get();
        $addCounts($extRows);

        return $counts;
    }

    /**
     * Compute both direct and recursive (including descendant subfolders) item counts per folder ID.
     *
     * @return array<int, array{direct: int, total: int}>
     */
    private function computeRecursiveFolderTotals(bool $includeVault = true): array
    {
        $directCounts = $this->computeFolderItemCounts($includeVault);
        $folders = ArchiveFolder::get(['id', 'parent_id']);
        $childrenByParent = $folders->groupBy(fn ($f) => $f->parent_id ?? 0);

        $memo = [];
        $calcTotal = function (int $folderId, array $visiting = []) use (&$calcTotal, &$memo, $childrenByParent, $directCounts): int {
            if (isset($memo[$folderId])) {
                return $memo[$folderId];
            }
            if (in_array($folderId, $visiting, true)) {
                return 0;
            }
            $visiting[] = $folderId;
            $sum = (int) ($directCounts[$folderId] ?? 0);
            foreach ($childrenByParent->get($folderId) ?? [] as $child) {
                $sum += $calcTotal((int) $child->id, $visiting);
            }
            return $memo[$folderId] = $sum;
        };

        $totals = [];
        foreach ($folders as $f) {
            $fid = (int) $f->id;
            $totals[$fid] = [
                'direct' => (int) ($directCounts[$fid] ?? 0),
                'total' => $calcTotal($fid),
            ];
        }

        return $totals;
    }

    private function hasSiblingWithName(string $name, ?int $parentId, ?int $ignoreFolderId = null): bool
    {
        $normalized = mb_strtolower(trim($name));
        $siblings = ArchiveFolder::query()
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
            ->when($ignoreFolderId !== null, fn ($q) => $q->where('id', '!=', $ignoreFolderId))
            ->get(['id', 'name']);

        return $siblings->contains(fn (ArchiveFolder $s) => mb_strtolower(trim($s->name)) === $normalized);
    }

    private function canCreateFolders(?User $user): bool
    {
        if (!$user) {
            return false;
        }
        return $user->isManager() || $user->hasPermission('archive.vault');
    }

    private function serializeSystemItem(Model $item, string $moduleKey): array
    {
        $title = "عنصر #{$item->id}";
        $subtitle = '';
        $rawStatus = $item->status ?? '';
        $status = $rawStatus instanceof \BackedEnum ? (string) $rawStatus->value : (string) $rawStatus;
        $statusLabel = $status;
        $refDate = null;
        $openRoute = '/';
        $clientName = null;

        if ($item instanceof Project) {
            $title = $item->name;
            $subtitle = trim(($item->start_date ?: '') . ($item->end_date ? " → {$item->end_date}" : ''));
            $refDate = $item->end_date ?: $item->start_date;
            $openRoute = "/projects?project_id={$item->id}";
        } elseif ($item instanceof ContentPlan) {
            $clientName = $item->client?->name;
            $title = $item->name ?: "خطة محتوى #{$item->id}";
            $subtitle = implode(' • ', array_filter([$clientName, $item->plan_type]));
            $statusMap = [
                'pending' => 'قيد الإعداد',
                'under_review' => 'قيد المراجعة',
                'reviewed' => 'معتمدة داخلياً',
                'completed' => 'مكتملة',
                'rejected' => 'مرفوضة',
            ];
            $statusLabel = $statusMap[$status] ?? $status;
            $refDate = $item->end_date ?: $item->planned_delivery_date?->format('Y-m-d');
            $openRoute = "/content-plans?plan_id={$item->id}";
        } elseif ($item instanceof PlanPost) {
            $clientName = $item->plan?->client?->name;
            $planName = $item->plan?->name;
            $title = $item->objective ?: ($item->detailed_idea ? Str::limit($item->detailed_idea, 70) : ($item->post_type ? "{$item->post_type} #{$item->id}" : "منشور #{$item->id}"));
            $subtitle = implode(' • ', array_filter([$clientName, $planName, $item->designer?->name]));
            $status = (string) ($item->actual_publish_status ?: 'لم يتم');
            $statusLabel = $status;
            $refDate = $item->target_date?->format('Y-m-d') ?: $item->deadline?->format('Y-m-d');
            $openRoute = "/plan-board/{$item->content_plan_id}?post_id={$item->id}";
        } elseif ($item instanceof QuickTask) {
            $title = $item->title ?: "مهمة سريعة #{$item->id}";
            $subtitle = implode(' • ', array_filter([
                $item->assignee?->name ? "لـ: {$item->assignee->name}" : null,
                $item->creator?->name ? "من: {$item->creator->name}" : null,
            ]));
            $qtStatusMap = [
                'pending' => 'جديدة',
                'in_progress' => 'قيد التنفيذ',
                'under_review' => 'تحت المراجعة',
                'rejected' => 'مرفوضة',
                'completed' => 'مكتملة',
            ];
            $statusLabel = $qtStatusMap[$status] ?? $status;
            $refDate = $item->deadline?->format('Y-m-d');
            $openRoute = "/quick-tasks?task_id={$item->id}";
        } elseif ($item instanceof Client) {
            $clientName = $item->name;
            $title = $item->name ?: "عميل #{$item->id}";
            $firstPhone = is_array($item->phones) ? ($item->phones[0] ?? null) : null;
            $firstEmail = is_array($item->emails) ? ($item->emails[0] ?? null) : null;
            $subtitle = implode(' • ', array_filter([
                $item->salesRep?->name ? "المبيعات: {$item->salesRep->name}" : null,
                $firstPhone,
                $firstEmail,
            ]));
            $status = 'archived';
            $statusLabel = 'عميل مؤرشف';
            $refDate = $item->created_at?->format('Y-m-d');
            $openRoute = "/clients?client_id={$item->id}";
        } elseif ($item instanceof ClientCredential) {
            $clientName = $item->client?->name;
            $platform = $item->platform ?: 'منصة';
            $title = $clientName ? "{$platform} — {$clientName}" : $platform;
            $subtitle = implode(' • ', array_filter([
                $clientName ? "العميل: {$clientName}" : null,
                $item->login_url,
            ]));
            $status = 'archived';
            $statusLabel = 'حساب خزنة مؤرشف';
            $refDate = $item->created_at?->format('Y-m-d');
            $openRoute = "/client-vault?client_id={$item->client_id}";
        } elseif ($item instanceof Quotation) {
            $clientName = $item->client?->name ?: $item->client_name ?: $item->client_company;
            $docLabel = ($item->document_type?->value ?? (string) $item->document_type) === 'invoice' ? 'فاتورة' : 'عرض سعر';
            $title = trim(($item->quotation_number ? "{$item->quotation_number} — " : '') . ($item->title ?: $docLabel));
            $subtitle = implode(' • ', array_filter([
                $clientName,
                $item->total_amount !== null ? "{$item->total_amount} {$item->currency}" : null,
            ]));
            $statusLabel = (is_object($item->status) && method_exists($item->status, 'label'))
                ? $item->status->label()
                : $status;
            $refDate = $item->issue_date ? Carbon::parse($item->issue_date)->format('Y-m-d') : null;
            $openRoute = "/pricing?tab=quotations&quotation_id={$item->id}";
        } elseif ($item instanceof PricingService) {
            $title = trim(($item->code ? "[{$item->code}] " : '') . ($item->name ?: "خدمة #{$item->id}"));
            $subtitle = implode(' • ', array_filter([
                $item->category?->name,
                $item->unit_price !== null ? "{$item->unit_price} {$item->currency}" : null,
            ]));
            $status = $item->is_active ? 'active' : 'inactive';
            $statusLabel = $item->is_active ? 'مفعل (مؤرشف)' : 'متوقف';
            $refDate = $item->created_at?->format('Y-m-d');
            $openRoute = "/pricing?tab=catalog&service_id={$item->id}";
        } elseif ($item instanceof Subscription) {
            $title = $item->name ?: "اشتراك #{$item->id}";
            $subtitle = implode(' • ', array_filter([
                $item->provider_name,
                $item->domain_or_identifier,
                $item->amount !== null ? "{$item->amount} {$item->currency}" : null,
            ]));
            $statusLabel = (is_object($item->status) && method_exists($item->status, 'label'))
                ? $item->status->label()
                : $status;
            $refDate = $item->next_expiry_date ? Carbon::parse($item->next_expiry_date)->format('Y-m-d') : null;
            $openRoute = "/subscriptions?subscription_id={$item->id}";
        } elseif ($item instanceof Department) {
            $title = $item->name ?: "قسم #{$item->id}";
            $subtitle = $item->description ? Str::limit($item->description, 80) : 'قسم تنظيمي';
            $status = 'archived';
            $statusLabel = 'قسم مؤرشف';
            $refDate = $item->created_at?->format('Y-m-d');
            $openRoute = "/departments?department_id={$item->id}";
        } elseif ($item instanceof User) {
            $title = $item->name ?: "مستخدم #{$item->id}";
            $deptNames = $item->departments?->pluck('name')->filter()->implode('، ');
            $subtitle = implode(' • ', array_filter([
                $item->job_title,
                $deptNames ?: null,
                $item->email,
            ]));
            $roleValue = is_object($item->role) ? ($item->role->value ?? '') : (string) ($item->role ?? '');
            $status = $roleValue ?: 'employee';
            $statusLabel = $roleValue === 'manager' ? 'مدير مؤرشف' : 'موظف مؤرشف';
            $refDate = $item->hire_date ? Carbon::parse($item->hire_date)->format('Y-m-d') : $item->created_at?->format('Y-m-d');
            $openRoute = "/users?user_id={$item->id}";
        }

        return [
            'uid' => "{$moduleKey}:{$item->id}",
            'item_kind' => 'system',
            'module_key' => $moduleKey,
            'item_type' => self::MODULE_META[$moduleKey]['item_type'],
            'item_label' => self::MODULE_META[$moduleKey]['label'],
            'id' => $item->id,
            'folder_id' => $item->archive_folder_id,
            'folder_name' => $item->archiveFolder?->name,
            'title' => $title,
            'subtitle' => $subtitle,
            'status' => $status,
            'status_label' => $statusLabel,
            'archived_at' => $item->archived_at?->format('Y-m-d H:i:s'),
            'archived_by_name' => $item->archivedByUser?->name,
            'archive_reason' => $item->archive_reason,
            'is_auto_archived' => (bool) $item->is_auto_archived,
            'reference_date' => $refDate,
            'meta' => [
                'client_name' => $clientName,
                'open_route' => $openRoute,
                'final_link' => $item instanceof ContentPlan ? $item->final_link : ($item instanceof PlanPost ? $item->final_delivery_link : null),
            ],
        ];
    }

    private function serializeExternalItem(ArchiveExternalItem $item): array
    {
        return [
            'uid' => "external:{$item->id}",
            'item_kind' => 'external',
            'module_key' => 'external',
            'item_type' => $item->item_type, // file, link, note
            'item_label' => match ($item->item_type) {
                'file' => 'ملف مرفق',
                'link' => 'رابط خارجي',
                default => 'ملاحظة أرشيف',
            },
            'id' => $item->id,
            'folder_id' => $item->folder_id,
            'folder_name' => $item->folder?->name,
            'title' => $item->title,
            'subtitle' => $item->file_name ?: ($item->external_url ?: Str::limit((string) $item->description, 80)),
            'status' => $item->item_type,
            'status_label' => $item->item_type === 'file' ? 'ملف محفوظ' : ($item->item_type === 'link' ? 'رابط' : 'ملاحظة'),
            'archived_at' => $item->created_at?->format('Y-m-d H:i:s'),
            'archived_by_name' => $item->creator?->name,
            'archive_reason' => $item->description,
            'is_auto_archived' => false,
            'reference_date' => $item->reference_date?->format('Y-m-d') ?: $item->created_at?->format('Y-m-d'),
            'meta' => [
                'external_url' => $item->external_url,
                'file_name' => $item->file_name,
                'mime_type' => $item->mime_type,
                'file_size' => $item->file_size,
                'tags' => $item->tags ?? [],
                'description' => $item->description,
                'download_url' => $item->item_type === 'file' ? "/api/archive/external-items/{$item->id}/download" : null,
            ],
        ];
    }

    private function isDescendantFolder(int $ancestorId, int $candidateId): bool
    {
        $visited = [];
        $current = ArchiveFolder::find($candidateId);
        while ($current && !in_array($current->id, $visited, true)) {
            if ($current->parent_id === $ancestorId) {
                return true;
            }
            $visited[] = $current->id;
            $current = $current->parent;
        }
        return false;
    }

    private function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', $filename));
        $clean = preg_replace('/[^\p{L}\p{N}\s\.\-_()]/u', '_', $base);
        return trim((string) $clean) ?: 'file';
    }

    private function extractYear(?string $dateStr): int
    {
        if (!$dateStr) {
            return (int) date('Y');
        }
        try {
            return Carbon::parse($dateStr)->year;
        } catch (\Throwable) {
            return (int) date('Y');
        }
    }

    private function extractMonth(?string $dateStr): int
    {
        if (!$dateStr) {
            return (int) date('n');
        }
        try {
            return Carbon::parse($dateStr)->month;
        } catch (\Throwable) {
            return (int) date('n');
        }
    }

    private function canViewVault(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->isManager() || $user->hasAnyPermission(['vault.view', 'vault.manage']);
    }

    private function canManageVault(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->isManager() || $user->hasPermission('vault.manage');
    }

    private function targetsIncludeModule(array $targets, string $moduleKey): bool
    {
        foreach ($targets as $target) {
            if (($target['module_key'] ?? '') === $moduleKey) {
                return true;
            }
        }

        return false;
    }
}
