<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Department;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\Archive\Models\ArchiveExternalItem;
use App\Modules\Archive\Models\ArchiveFolder;
use App\Modules\Archive\Services\AutoArchiveService;
use App\Modules\QuickTasks\Models\QuickTask;
use App\Services\SettingService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ArchiveDriveTest extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private User $viewerEmployee;
    private User $plainEmployee;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        } else {
            $this->seed(\App\Modules\Archive\Database\Seeders\ArchivePermissionSeeder::class);
        }

        ArchiveFolder::ensureSystemFolders();

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'archive-manager@octomedia.test',
        ]);

        $this->viewerEmployee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'email' => 'archive-viewer@octomedia.test',
            'has_custom_permissions' => true,
        ]);
        $viewPermId = Permission::where('code', 'archive.view')->value('id');
        if ($viewPermId) {
            $this->viewerEmployee->permissions()->sync([$viewPermId]);
        }

        $this->plainEmployee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'email' => 'archive-plain@octomedia.test',
            'has_custom_permissions' => true,
        ]);
        $this->plainEmployee->permissions()->sync([]);

        $this->client = Client::create([
            'name' => 'Archive Test Client',
        ]);
    }

    protected function tearDown(): void
    {
        SettingService::clearCache();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_manual_archive_hides_items_across_all_4_operational_endpoints_and_dashboards(): void
    {
        $today = Carbon::today()->toDateString();

        $project = Project::create([
            'name' => 'Archived Ops Project',
            'status' => 'مكتمل',
            'start_date' => $today,
            'end_date' => $today,
        ]);

        $archivedPlan = ContentPlan::create([
            'client_id' => $this->client->id,
            'plan_type' => 'شهرية',
            'status' => 'completed',
            'start_date' => $today,
            'end_date' => $today,
            'planned_delivery_date' => $today,
        ]);

        $activePlan = ContentPlan::create([
            'client_id' => $this->client->id,
            'plan_type' => 'شهرية',
            'status' => 'reviewed',
            'requires_review' => false,
            'start_date' => $today,
            'end_date' => $today,
            'planned_delivery_date' => $today,
        ]);

        $archivedPost = PlanPost::create([
            'content_plan_id' => $activePlan->id,
            'designer_id' => $this->manager->id,
            'target_date' => $today,
            'objective' => 'Archived Individual Post',
            'actual_publish_status' => 'تم النشر',
        ]);

        $visiblePost = PlanPost::create([
            'content_plan_id' => $activePlan->id,
            'designer_id' => $this->manager->id,
            'target_date' => $today,
            'objective' => 'Visible Active Post',
            'actual_publish_status' => 'لم يتم',
        ]);

        $quickTask = QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->manager->id,
            'title' => 'Archived Quick Task',
            'status' => 'completed',
            'deadline' => $today,
            'estimated_hours' => 1,
        ]);

        Sanctum::actingAs($this->manager);

        $this->postJson('/api/archive/items/archive', [
            'reason' => 'أرشفة نهاية الشهر',
            'items' => [
                ['module_key' => 'projects', 'id' => $project->id],
                ['module_key' => 'content_plans', 'id' => $archivedPlan->id],
                ['module_key' => 'plan_posts', 'id' => $archivedPost->id],
                ['module_key' => 'quick_tasks', 'id' => $quickTask->id],
            ],
        ])->assertOk()->assertJsonPath('archived_count', 4);

        // 1. Projects list excludes archived project
        $projIds = collect($this->getJson('/api/projects')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($project->id, $projIds);

        // 2. Content plans & boards exclude archived plan while keeping active plan
        $planIds = collect($this->getJson('/api/content-plans?per_page=50')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($archivedPlan->id, $planIds);
        $this->assertContains($activePlan->id, $planIds);

        $boardPlanIds = collect($this->getJson('/api/plans/boards')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($archivedPlan->id, $boardPlanIds);

        // 3. Plan posts board excludes archived post while keeping active post
        $postIds = collect($this->getJson("/api/content-plans/{$activePlan->id}/posts")->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($archivedPost->id, $postIds);
        $this->assertContains($visiblePost->id, $postIds);

        // 4. Quick tasks excludes archived quick task
        $qtIds = collect($this->getJson('/api/quick-tasks')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertNotContains($quickTask->id, $qtIds);
    }

    public function test_archiving_cleans_only_future_workload_allocations_and_preserves_today_history(): void
    {
        $today = Carbon::today()->toDateString();
        $tomorrow = Carbon::tomorrow()->toDateString();

        $project = Project::create([
            'name' => 'Workload Cleanup Project',
            'status' => 'مكتمل',
            'start_date' => $today,
            'end_date' => $today,
        ]);

        $task = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->viewerEmployee->id,
            'title' => 'Task With Future Shift',
            'status' => 'todo',
            'due_date' => $today,
            'estimated_hours' => 4,
            'is_displaced' => true,
            'displaced_reason' => 'overflow',
        ]);

        TaskWorkloadAllocation::create([
            'user_id' => $this->viewerEmployee->id,
            'allocatable_type' => 'task',
            'allocatable_id' => $task->id,
            'work_date' => $today,
            'allocated_hours' => 2,
            'is_shifted' => false,
        ]);

        TaskWorkloadAllocation::create([
            'user_id' => $this->viewerEmployee->id,
            'allocatable_type' => 'task',
            'allocatable_id' => $task->id,
            'work_date' => $tomorrow,
            'allocated_hours' => 2,
            'is_shifted' => true,
        ]);

        Sanctum::actingAs($this->manager);

        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'projects',
            'id' => $project->id,
            'reason' => 'تنظيف الساعات المستقبلية',
        ])->assertOk()->assertJsonPath('cleaned_allocations', 1);

        $this->assertDatabaseHas('task_workload_allocations', [
            'allocatable_type' => 'task',
            'allocatable_id' => $task->id,
            'work_date' => $today,
        ]);

        $this->assertDatabaseMissing('task_workload_allocations', [
            'allocatable_type' => 'task',
            'allocatable_id' => $task->id,
            'work_date' => $tomorrow,
        ]);

        $this->assertFalse((bool) Task::find($task->id)->is_displaced);
    }

    public function test_restore_items_returns_items_to_active_operational_views(): void
    {
        $today = Carbon::today()->toDateString();

        $project = Project::create([
            'name' => 'Restore Me Project',
            'status' => 'مكتمل',
            'start_date' => $today,
            'end_date' => $today,
        ]);

        Sanctum::actingAs($this->manager);

        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'projects',
            'id' => $project->id,
        ])->assertOk();

        $this->assertNotNull(Project::find($project->id)->archived_at);

        $this->postJson('/api/archive/items/restore', [
            'module_key' => 'projects',
            'id' => $project->id,
        ])->assertOk()->assertJsonPath('restored_count', 1);

        $this->assertNull(Project::find($project->id)->archived_at);
        $projIds = collect($this->getJson('/api/projects')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($project->id, $projIds);
    }

    public function test_auto_archive_respects_option_one_completed_rule_and_day_thresholds(): void
    {
        $oldDate = Carbon::today()->subDays(25)->toDateString();
        $recentDate = Carbon::today()->subDays(2)->toDateString();

        $pOldCompleted = Project::create([
            'name' => 'Auto Eligible Project',
            'status' => 'مكتمل',
            'start_date' => $oldDate,
            'end_date' => $oldDate,
        ]);
        $pOldInProgress = Project::create([
            'name' => 'Auto InProgress Project',
            'status' => 'جاري التنفيذ',
            'start_date' => $oldDate,
            'end_date' => $oldDate,
        ]);
        $pRecentCompleted = Project::create([
            'name' => 'Auto Recent Project',
            'status' => 'مكتمل',
            'start_date' => $recentDate,
            'end_date' => $recentDate,
        ]);

        $planOldCompleted = ContentPlan::create([
            'client_id' => $this->client->id,
            'plan_type' => 'شهرية',
            'status' => 'completed',
            'start_date' => $oldDate,
            'end_date' => $oldDate,
            'planned_delivery_date' => $oldDate,
        ]);

        $qtOldCompleted = QuickTask::create([
            'created_by' => $this->manager->id,
            'assigned_to' => $this->manager->id,
            'title' => 'Auto Eligible QT',
            'status' => 'completed',
            'deadline' => $oldDate,
            'estimated_hours' => 1,
        ]);
        DB::table('quick_tasks')->where('id', $qtOldCompleted->id)->update([
            'updated_at' => Carbon::today()->subDays(15),
        ]);

        SettingService::setBatch([
            'auto_archive_enabled' => true,
            'auto_archive_require_completed' => true,
            'auto_archive_projects_days' => 14,
            'auto_archive_plans_days' => 14,
            'auto_archive_posts_days' => 14,
            'auto_archive_quick_tasks_days' => 7,
        ]);

        /** @var AutoArchiveService $autoService */
        $autoService = app(AutoArchiveService::class);

        // Dry run must leave everything active
        $dry = $autoService->run(dryRun: true);
        $this->assertGreaterThanOrEqual(3, $dry['total']);
        $this->assertNull(Project::find($pOldCompleted->id)->archived_at);

        // Real run under Option 1 archives completed expired items, skips in-progress & recent
        $autoService->run(dryRun: false);

        $this->assertNotNull(Project::find($pOldCompleted->id)->archived_at);
        $this->assertTrue((bool) Project::find($pOldCompleted->id)->is_auto_archived);
        $this->assertNull(Project::find($pOldInProgress->id)->archived_at);
        $this->assertNull(Project::find($pRecentCompleted->id)->archived_at);
        $this->assertNotNull(ContentPlan::find($planOldCompleted->id)->archived_at);
        $this->assertNotNull(QuickTask::find($qtOldCompleted->id)->archived_at);

        // Disabling require_completed archives the overdue in-progress project too
        SettingService::setBatch(['auto_archive_require_completed' => false]);
        $autoService->run(dryRun: false);
        $this->assertNotNull(Project::find($pOldInProgress->id)->archived_at);
    }

    public function test_drive_navigation_virtual_year_month_search_and_move(): void
    {
        $targetDate = Carbon::create(2026, 3, 15);
        $plan = ContentPlan::create([
            'client_id' => $this->client->id,
            'plan_type' => 'حملة رمضان',
            'status' => 'completed',
            'start_date' => '2026-03-01',
            'end_date' => $targetDate->toDateString(),
            'planned_delivery_date' => $targetDate->toDateString(),
        ]);

        Sanctum::actingAs($this->manager);

        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'content_plans',
            'id' => $plan->id,
            'reason' => 'أرشفة اختبار الملاحة',
        ])->assertOk();

        // Browse Root -> 4 system folders present
        $rootRes = $this->getJson('/api/archive/browse')->assertOk();
        $planFolder = collect($rootRes->json('folders'))->firstWhere('module_key', 'content_plans');
        $this->assertNotNull($planFolder);

        // Browse inside Content Plans -> virtual folder for 2026 appears
        $inPlans = $this->getJson("/api/archive/browse?folder_id={$planFolder['id']}")->assertOk();
        $this->assertTrue(collect($inPlans->json('virtual_folders'))->contains('year', 2026));

        // Drill into Year 2026 -> Month 3 appears
        $inYear = $this->getJson("/api/archive/browse?folder_id={$planFolder['id']}&year=2026")->assertOk();
        $this->assertTrue(collect($inYear->json('virtual_folders'))->contains('month', 3));
        $this->assertTrue(collect($inYear->json('items'))->contains('id', $plan->id));

        // Create custom folder & move the archived plan into it
        $customFolderId = $this->postJson('/api/archive/folders', [
            'name' => 'أرشيف العملاء المميزين',
            'icon' => '🏆',
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/archive/items/move', [
            'folder_id' => $customFolderId,
            'items' => [['module_key' => 'content_plans', 'id' => $plan->id]],
        ])->assertOk()->assertJsonPath('moved_count', 1);

        $inCustom = $this->getJson("/api/archive/browse?folder_id={$customFolderId}")->assertOk();
        $this->assertTrue(collect($inCustom->json('items'))->contains('id', $plan->id));

        // Global search locates the moved plan
        $search = $this->getJson('/api/archive/browse?search=' . urlencode('حملة رمضان'))->assertOk();
        $this->assertTrue(collect($search->json('items'))->contains('id', $plan->id));
    }

    public function test_custom_folder_guards_and_external_vault_security(): void
    {
        Storage::fake('local');
        Sanctum::actingAs($this->manager);

        $sysFolderId = ArchiveFolder::where('is_system', true)->value('id');
        $this->deleteJson("/api/archive/folders/{$sysFolderId}")->assertStatus(422);

        $folderId = $this->postJson('/api/archive/folders', [
            'name' => 'خزنة العقود السرية',
        ])->assertCreated()->json('data.id');

        // Self-parent cycle protection
        $this->putJson("/api/archive/folders/{$folderId}", [
            'name' => 'خزنة العقود السرية',
            'parent_id' => $folderId,
        ])->assertStatus(422);

        // Dangerous file extension (.php) rejected
        $badFile = UploadedFile::fake()->create('exploit.php', 10, 'application/x-php');
        $this->postJson('/api/archive/external-items', [
            'folder_id' => $folderId,
            'item_type' => 'file',
            'title' => 'Bad Script',
            'file' => $badFile,
        ])->assertStatus(422);

        // Javascript URL rejected
        $this->postJson('/api/archive/external-items', [
            'folder_id' => $folderId,
            'item_type' => 'link',
            'title' => 'XSS Link',
            'external_url' => 'javascript:alert(1)',
        ])->assertStatus(422);

        // Valid PDF stored & downloaded securely
        $goodPdf = UploadedFile::fake()->create('contract-2026.pdf', 120, 'application/pdf');
        $extRes = $this->postJson('/api/archive/external-items', [
            'folder_id' => $folderId,
            'item_type' => 'file',
            'title' => 'عقد الوكالة 2026',
            'file' => $goodPdf,
        ])->assertCreated();

        $extId = $extRes->json('data.id');
        $extModel = ArchiveExternalItem::findOrFail($extId);
        Storage::disk('local')->assertExists($extModel->file_path);

        // Cannot delete non-empty folder while external item exists
        $this->deleteJson("/api/archive/folders/{$folderId}")->assertStatus(422);

        // Secure download returns 200 + nosniff
        $dl = $this->get("/api/archive/external-items/{$extId}/download");
        $dl->assertOk();
        $dl->assertHeader('X-Content-Type-Options', 'nosniff');

        // Delete external item removes disk file and allows folder deletion
        $this->deleteJson("/api/archive/external-items/{$extId}")->assertOk();
        Storage::disk('local')->assertMissing($extModel->file_path);

        $this->deleteJson("/api/archive/folders/{$folderId}")->assertOk();
    }

    public function test_archive_rbac_permission_boundaries(): void
    {
        $project = Project::create([
            'name' => 'RBAC Boundary Project',
            'status' => 'مكتمل',
            'start_date' => Carbon::today()->toDateString(),
            'end_date' => Carbon::today()->toDateString(),
        ]);

        // 1. Plain employee without any archive permission gets 403 everywhere
        Sanctum::actingAs($this->plainEmployee);
        $this->getJson('/api/archive/stats')->assertStatus(403);
        $this->getJson('/api/archive/browse')->assertStatus(403);
        $this->postJson('/api/archive/folders', ['name' => 'Blocked'])->assertStatus(403);
        $this->postJson('/api/archive/items/archive', ['module_key' => 'projects', 'id' => $project->id])->assertStatus(403);

        // 2. Employee with archive.view can browse & view stats, but cannot manage or create vault folders
        Sanctum::actingAs($this->viewerEmployee);
        $this->getJson('/api/archive/stats')->assertOk();
        $this->getJson('/api/archive/browse')->assertOk();
        $this->postJson('/api/archive/folders', ['name' => 'Blocked Vault'])->assertStatus(403);
        $this->postJson('/api/archive/items/archive', ['module_key' => 'projects', 'id' => $project->id])->assertStatus(403);
    }
}
