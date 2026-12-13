<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\WorkType;
use App\Models\Department;
use App\Models\Project;
use App\Models\TaskWorkloadAllocation;
use App\Models\User;
use App\Modules\Archive\Models\ArchiveFolder;
use App\Modules\Attendance\Models\AttendanceRecord;
use App\Modules\Attendance\Services\AttendanceMaintenanceService;
use App\Modules\Leaves\Services\LeaveWorkScheduleService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ArchiveDepartmentsAndUsersStep4Test extends TestCase
{
    use DatabaseTransactions;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        $this->manager = User::factory()->create([
            'name' => 'المدير الرئيسي',
            'role' => Role::MANAGER,
            'email' => 'main-manager-' . uniqid() . '@octomedia.com',
            'password' => Hash::make('Password123!'),
        ]);
    }

    public function test_departments_and_users_archive_columns_and_system_folders(): void
    {
        foreach (['departments', 'users'] as $table) {
            foreach (['archived_at', 'archived_by', 'archive_reason', 'is_auto_archived', 'archive_folder_id'] as $col) {
                $this->assertTrue(Schema::hasColumn($table, $col), "Missing {$col} on {$table}");
            }
        }

        $folders = ArchiveFolder::ensureSystemFolders();
        $this->assertTrue($folders->has('departments'));
        $this->assertTrue($folders->has('users'));
    }

    public function test_department_archive_emits_active_links_warning_hides_from_lists_and_restores(): void
    {
        $this->actingAs($this->manager);

        $emp = User::factory()->create([
            'name' => 'موظف القسم',
            'role' => Role::EMPLOYEE,
        ]);

        $dept = Department::create([
            'name' => 'قسم التجربة والمحتوى',
            'description' => 'إدارة المحتوى الإبداعي',
        ]);
        $dept->users()->attach($emp->id, ['is_primary' => true]);

        $project = Project::create([
            'name' => 'مشروع تجريبي مرتبط بالقسم',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-30',
        ]);
        $dept->projects()->attach($project->id);

        // Archive department -> returns warning because it still has 1 active user & 1 active project
        $archiveResp = $this->postJson('/api/archive/items/archive', [
            'module_key' => 'departments',
            'id' => $dept->id,
            'reason' => 'دمج تنظيمي للأقسام',
        ]);
        $archiveResp->assertOk()->assertJsonPath('archived_count', 1);
        $warnings = $archiveResp->json('warnings') ?? [];
        $this->assertNotEmpty($warnings);
        $this->assertStringContainsString('1 مستخدم نشط', $warnings[0]);
        $this->assertStringContainsString('1 مشروع نشط', $warnings[0]);

        // Hidden from active endpoints & leave schedules
        $this->assertNotContains($dept->id, collect($this->getJson('/api/departments')->json('data'))->pluck('id')->all());
        $this->assertNotContains($dept->id, collect($this->getJson('/api/departments/list-all')->json())->pluck('id')->all());
        $scheduleIds = app(LeaveWorkScheduleService::class)->listDepartmentSchedules()->pluck('id')->all();
        $this->assertNotContains($dept->id, $scheduleIds);

        // Visible in Archive
        $deptFolder = ArchiveFolder::where('module_key', 'departments')->where('is_system', true)->firstOrFail();
        $browseResp = $this->getJson("/api/archive/browse?folder_id={$deptFolder->id}");
        $browseResp->assertOk();
        $this->assertNotNull(collect($browseResp->json('items'))->firstWhere('uid', "departments:{$dept->id}"));

        // Restore -> visible again
        $this->postJson('/api/archive/items/restore', [
            'module_key' => 'departments',
            'id' => $dept->id,
        ])->assertOk()->assertJsonPath('restored_count', 1);

        $this->assertContains($dept->id, collect($this->getJson('/api/departments/list-all')->json())->pluck('id')->all());
    }

    public function test_user_archive_enforces_guardrails_revokes_tokens_blocks_login_and_isolates_operations(): void
    {
        // Archive other pre-existing managers first inside rolled-back tx so $this->manager is sole active manager
        User::where('role', Role::MANAGER->value)
            ->where('id', '!=', $this->manager->id)
            ->whereNull('archived_at')
            ->update(['archived_at' => now()]);

        $secondManager = User::factory()->create([
            'name' => 'مدير ثاني',
            'role' => Role::MANAGER,
        ]);

        // 1. Self-archive blocked (422)
        $this->actingAs($this->manager);
        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'users',
            'id' => $this->manager->id,
        ])->assertStatus(422);

        // Archive second manager -> now $this->manager is the sole remaining manager
        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'users',
            'id' => $secondManager->id,
        ])->assertOk()->assertJsonPath('archived_count', 1);

        // Attempt by another actor (secondManager restored or employee) to archive the sole remaining manager -> blocked (422)
        $this->postJson('/api/archive/items/restore', [
            'module_key' => 'users',
            'id' => $secondManager->id,
        ])->assertOk();

        // Actually test sole-manager guard: archive $this->manager as $secondManager succeeds while 2 managers exist,
        // then trying to archive $secondManager (last active manager) fails? Wait: self-archive already blocks $secondManager;
        // let's confirm another employee with archive.manage cannot archive the sole active manager!
        $this->actingAs($secondManager);
        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'users',
            'id' => $this->manager->id,
        ])->assertOk();
        // Now $secondManager is the ONLY active manager. Even if we simulate via User without manager role:
        $archiveHelper = User::factory()->create(['role' => Role::EMPLOYEE]);
        $perm = \App\Models\Permission::firstOrCreate(['code' => 'archive.manage'], ['name' => 'إدارة الأرشيف', 'module' => 'archive']);
        $archiveHelper->permissions()->syncWithoutDetaching([$perm->id]);
        $archiveHelper->forceFill(['has_custom_permissions' => true])->save();
        $archiveHelper->unsetRelation('permissions');

        $this->actingAs($archiveHelper);
        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'users',
            'id' => $secondManager->id,
        ])->assertStatus(422);

        // Restore main manager for the rest of the test
        $this->actingAs($secondManager);
        $this->postJson('/api/archive/items/restore', [
            'module_key' => 'users',
            'id' => $this->manager->id,
        ])->assertOk();

        // 2. Archive target employee -> revokes tokens, cleans future allocations, keeps past allocations
        $empEmail = 'former-emp-' . uniqid() . '@octomedia.com';
        $employee = User::factory()->create([
            'name' => 'سلمى المستقيلة',
            'email' => $empEmail,
            'password' => Hash::make('SecretPass123!'),
            'role' => Role::EMPLOYEE,
            'job_title' => 'مصممة جرافيك',
            'work_type' => WorkType::ONSITE,
            'salary' => 9500,
            'working_days' => ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'],
        ]);

        $employee->createToken('auth_token');
        $this->assertSame(1, $employee->tokens()->count());

        $yesterday = Carbon::yesterday()->toDateString();
        $tomorrow = Carbon::tomorrow()->toDateString();
        TaskWorkloadAllocation::create([
            'user_id' => $employee->id,
            'allocatable_type' => 'task',
            'allocatable_id' => 99801,
            'work_date' => $yesterday,
            'allocated_hours' => 3.0,
        ]);
        TaskWorkloadAllocation::create([
            'user_id' => $employee->id,
            'allocatable_type' => 'task',
            'allocatable_id' => 99802,
            'work_date' => $tomorrow,
            'allocated_hours' => 4.0,
        ]);

        // Prime options cache before archiving
        $this->actingAs($this->manager);
        $preOpts = $this->getJson('/api/users/options');
        $this->assertContains($employee->id, collect($preOpts->json('data'))->pluck('id')->all());

        // Archive employee
        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'users',
            'id' => $employee->id,
            'reason' => 'انتهاء فترة العمل / الاستقالة',
        ])->assertOk()->assertJsonPath('archived_count', 1);

        $employee->refresh();
        $this->assertTrue($employee->isArchived());
        $this->assertSame(0, $employee->tokens()->count(), 'Sanctum tokens must be revoked upon archiving');

        // Future allocation deleted, past allocation kept intact
        $this->assertDatabaseHas('task_workload_allocations', ['user_id' => $employee->id, 'work_date' => $yesterday]);
        $this->assertDatabaseMissing('task_workload_allocations', ['user_id' => $employee->id, 'work_date' => $tomorrow]);

        // Operational lists hide archived employee immediately
        $this->assertNotContains($employee->id, collect($this->getJson('/api/users/options')->json('data'))->pluck('id')->all());
        $this->assertNotContains($employee->id, collect($this->getJson('/api/users')->json('data'))->pluck('id')->all());
        $this->assertNotContains($employee->id, collect($this->getJson('/api/subscriptions/meta')->json('data.users'))->pluck('id')->all());

        // Attendance sweep does NOT mark archived employee absent
        $sweepDate = Carbon::parse('2026-12-14'); // Monday (working day)
        app(AttendanceMaintenanceService::class)->markAbsencesForDate($sweepDate);
        $this->assertDatabaseMissing('attendance_records', [
            'user_id' => $employee->id,
            'work_date' => $sweepDate->toDateString(),
        ]);

        // Archive browse shows clean user card WITHOUT password or salary
        $usersFolder = ArchiveFolder::where('module_key', 'users')->where('is_system', true)->firstOrFail();
        $browseUsers = $this->getJson("/api/archive/browse?folder_id={$usersFolder->id}");
        $browseUsers->assertOk();
        $rawUsersJson = $browseUsers->getContent();
        $this->assertStringNotContainsString('9500', $rawUsersJson);
        $this->assertNotNull(collect($browseUsers->json('items'))->firstWhere('uid', "users:{$employee->id}"));

        // Archived user cannot log in (403) and cannot hit /api/user (403)
        $this->postJson('/api/login', [
            'email' => $empEmail,
            'password' => 'SecretPass123!',
        ])->assertStatus(403);

        $this->actingAs($employee, 'sanctum');
        $this->getJson('/api/user')->assertStatus(403);

        // Restore employee -> login & lists work again!
        $this->actingAs($this->manager, 'sanctum');
        $this->postJson('/api/archive/items/restore', [
            'module_key' => 'users',
            'id' => $employee->id,
        ])->assertOk()->assertJsonPath('restored_count', 1);

        $this->assertContains($employee->id, collect($this->getJson('/api/users/options')->json('data'))->pluck('id')->all());

        $this->postJson('/api/login', [
            'email' => $empEmail,
            'password' => 'SecretPass123!',
        ])->assertOk();
    }
}
