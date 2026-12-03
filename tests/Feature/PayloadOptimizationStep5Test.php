<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Modules\QuickTasks\Models\QuickTask;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PayloadOptimizationStep5Test extends TestCase
{
    use DatabaseTransactions;

    public function test_employee_dashboard_returns_compact_priority_rows_without_project_progress_n_plus_one(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $employee = User::factory()->create(['role' => Role::EMPLOYEE]);

        $project = Project::create([
            'name' => 'Dashboard Step5 Project',
            'status' => 'جاري التنفيذ',
            'start_date' => '2026-11-01',
            'end_date' => '2026-12-31',
        ]);
        $project->users()->attach($employee->id);

        $task = Task::create([
            'project_id' => $project->id,
            'created_by' => $manager->id,
            'assigned_to' => $employee->id,
            'title' => 'Dashboard Upcoming Task',
            'description' => 'Very long internal task description not shown on dashboard',
            'status' => 'in_progress',
            'due_date' => Carbon::tomorrow()->toDateString(),
            'task_cost' => 450,
        ]);

        $client = Client::create([
            'name' => 'Dashboard Client',
            'bank_name' => 'Secret Bank',
            'phones' => ['01000000000'],
        ]);

        $plan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'planned_delivery_date' => '2026-10-29',
            'notes' => 'Plan notes omitted from dashboard',
        ]);

        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => '2026-11-10',
            'designer_id' => $employee->id,
            'post_type' => 'تصميم',
            'publishing_platform' => 'Instagram',
            'detailed_idea' => 'Short idea summary',
            'caption' => 'Large caption not shown on dashboard',
            'hashtags' => '#tag1 #tag2',
            'notes' => 'Large internal note not shown on dashboard',
            'rejection_history' => [['reason' => 'Old']],
            'deadline' => Carbon::tomorrow()->toDateTimeString(),
        ]);

        $quickTask = QuickTask::create([
            'created_by' => $manager->id,
            'assigned_to' => $employee->id,
            'title' => 'Dashboard Quick Task',
            'description' => 'Long description omitted on dashboard card',
            'status' => 'pending',
            'deadline' => Carbon::tomorrow()->toDateTimeString(),
            'task_cost' => 120,
        ]);

        Sanctum::actingAs($employee);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $res = $this->getJson('/api/dashboard/employee');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk();

        $taskRow = collect($res->json('data.priorities.upcoming_tasks'))->firstWhere('id', $task->id);
        $this->assertNotNull($taskRow);
        $this->assertSame('Dashboard Step5 Project', $taskRow['project']['name']);
        $this->assertArrayNotHasKey('description', $taskRow);
        $this->assertArrayNotHasKey('task_cost', $taskRow);
        $this->assertArrayNotHasKey('progress', $taskRow['project']);

        $postRow = collect($res->json('data.priorities.upcoming_posts'))->firstWhere('id', $post->id);
        $this->assertNotNull($postRow);
        $this->assertSame('Dashboard Client', $postRow['plan']['client']['name']);
        $this->assertSame('Short idea summary', $postRow['detailed_idea']);
        $this->assertArrayNotHasKey('hashtags', $postRow);
        $this->assertArrayNotHasKey('notes', $postRow);
        $this->assertArrayNotHasKey('rejection_history', $postRow);
        $this->assertArrayNotHasKey('caption', $postRow);
        $this->assertArrayNotHasKey('logo_url', $postRow['plan']['client']);

        $quickRow = collect($res->json('data.priorities.upcoming_quick_tasks'))->firstWhere('id', $quickTask->id);
        $this->assertNotNull($quickRow);
        $this->assertSame($manager->name, $quickRow['creator']['name']);
        $this->assertArrayNotHasKey('description', $quickRow);
        $this->assertArrayNotHasKey('task_cost', $quickRow);

        $perProjectProgressQueries = collect($queries)->filter(
            fn ($q) => str_contains($q['query'], 'from `tasks`') && str_contains($q['query'], '`tasks`.`project_id` = ?')
        );
        $this->assertCount(0, $perProjectProgressQueries);
    }

    public function test_client_vault_index_returns_only_required_client_and_credential_columns(): void
    {
        $manager = User::factory()->create([
            'role' => Role::MANAGER,
            'vault_pin' => Hash::make('1234'),
        ]);

        $client = Client::create([
            'name' => 'Vault Secure Client',
            'logo' => 'vault-logo.png',
            'bank_name' => 'Confidential Bank',
            'bank_account' => 'EG00123456',
            'phones' => ['01111111111'],
            'emails' => ['secret@client.test'],
            'social_links' => ['https://instagram.com/client'],
        ]);

        $client->credentials()->create([
            'platform' => 'Instagram',
            'login_url' => 'https://instagram.com/accounts/login',
            'email' => 'ig@client.test',
            'username' => 'vault_user',
            'backup_email' => 'recovery@client.test',
            'phone' => '+201012345678',
            'password' => 'SecretPass!123',
            'two_factor_notes' => 'Backup 123456',
        ]);

        Sanctum::actingAs($manager);
        $res = $this->withHeaders(['X-Vault-Pin' => '1234'])->getJson('/api/vault/clients');
        $res->assertOk();

        $key = env('VAULT_SECRET_KEY', 'OctoSpaceSecureVaultKey2026!@#$*');
        $decrypted = openssl_decrypt(
            base64_decode($res->json('payload')),
            'aes-256-cbc',
            $key,
            OPENSSL_RAW_DATA,
            base64_decode($res->json('iv'))
        );

        $this->assertIsString($decrypted);
        $clients = json_decode($decrypted, true);
        $row = collect($clients)->firstWhere('id', $client->id);

        $this->assertNotNull($row);
        $this->assertSame('Vault Secure Client', $row['name']);
        $this->assertStringContainsString('vault-logo.png', $row['logo_url']);
        $this->assertSame(['01111111111'], $row['phones']);
        $this->assertSame(['secret@client.test'], $row['emails']);
        $this->assertArrayNotHasKey('bank_name', $row);
        $this->assertArrayNotHasKey('bank_account', $row);
        $this->assertArrayNotHasKey('social_links', $row);

        $cred = $row['credentials'][0];
        $this->assertSame('Instagram', $cred['platform']);
        $this->assertSame('ig@client.test', $cred['email']);
        $this->assertSame('vault_user', $cred['username']);
        $this->assertSame('recovery@client.test', $cred['backup_email']);
        $this->assertSame('+201012345678', $cred['phone']);
        $this->assertSame('SecretPass!123', $cred['password']);
        $this->assertSame('Backup 123456', $cred['two_factor_notes']);
    }
}
