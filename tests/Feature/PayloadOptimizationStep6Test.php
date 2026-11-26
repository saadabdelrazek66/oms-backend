<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\User;
use App\Modules\Archive\Models\ArchiveExternalItem;
use App\Modules\Archive\Models\ArchiveFolder;
use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use App\Modules\Finance\Models\FinancialTransaction;
use App\Modules\QuickTasks\Models\QuickTask;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PayloadOptimizationStep6Test extends TestCase
{
    use DatabaseTransactions;

    public function test_financial_transactions_index_scopes_columns_and_polymorphic_entity_selects(): void
    {
        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $employee = User::factory()->create([
            'role' => Role::EMPLOYEE,
            'salary' => 8500,
            'phone' => '201012345678',
        ]);
        $client = Client::create([
            'name' => 'Step6 Finance Client',
            'bank_name' => 'Secret Bank',
            'phones' => ['01099998888'],
        ]);

        $account = FinancialAccount::create([
            'name' => 'Step6 Treasury',
            'type' => 'cash',
            'currency' => 'EGP',
            'initial_balance' => 10000,
            'current_balance' => 10000,
            'is_active' => true,
        ]);

        $catExpense = FinancialCategory::create([
            'name' => 'رواتب اختبارية',
            'slug' => 'salaries-step6-test',
            'type' => TransactionType::EXPENSE,
            'icon' => '💼',
            'color' => '#38bdf8',
        ]);

        $trx = FinancialTransaction::create([
            'transaction_number' => 'TRX-STEP6-001',
            'type' => TransactionType::EXPENSE,
            'category_id' => $catExpense->id,
            'account_id' => $account->id,
            'amount' => 2500,
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'amount_in_base_currency' => 2500,
            'payment_method' => PaymentMethod::CASH,
            'status' => TransactionStatus::COMPLETED,
            'entity_type' => User::class,
            'entity_id' => $employee->id,
            'beneficiary_name' => '',
            'transaction_date' => '2026-11-15',
            'created_by' => $manager->id,
            'metadata' => ['large_blob' => str_repeat('X', 500)],
        ]);

        $trxClient = FinancialTransaction::create([
            'transaction_number' => 'TRX-STEP6-002',
            'type' => TransactionType::INCOME,
            'category_id' => $catExpense->id,
            'account_id' => $account->id,
            'amount' => 4000,
            'currency' => 'EGP',
            'exchange_rate' => 1,
            'amount_in_base_currency' => 4000,
            'payment_method' => PaymentMethod::BANK_TRANSFER,
            'status' => TransactionStatus::COMPLETED,
            'entity_type' => Client::class,
            'entity_id' => $client->id,
            'beneficiary_name' => '',
            'transaction_date' => '2026-11-16',
            'created_by' => $manager->id,
        ]);

        Sanctum::actingAs($manager);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $res = $this->getJson('/api/finance/transactions?search=TRX-STEP6');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk();

        $rows = collect($res->json('data.data'));
        $empTrxRow = $rows->firstWhere('id', $trx->id);
        $clientTrxRow = $rows->firstWhere('id', $trxClient->id);

        $this->assertNotNull($empTrxRow);
        $this->assertSame($employee->name, $empTrxRow['entity_display_name']);
        $this->assertSame('Step6 Treasury', $empTrxRow['account']['name']);
        $this->assertSame('salaries-step6-test', $empTrxRow['category']['slug']);

        $this->assertNotNull($clientTrxRow);
        $this->assertSame('Step6 Finance Client', $clientTrxRow['entity_display_name']);

        // Assert SQL queries did NOT run unfiltered SELECT * on related/transaction tables
        $trxPaginateQuery = collect($queries)->first(
            fn ($q) => str_contains($q['query'], 'from `financial_transactions`')
                && str_contains($q['query'], 'limit')
        );
        $this->assertNotNull($trxPaginateQuery);
        $this->assertStringNotContainsString('`metadata`', $trxPaginateQuery['query']);
        $this->assertStringNotContainsString('from `financial_transactions`.*`', $trxPaginateQuery['query']);

        $usersMorphQuery = collect($queries)->first(
            fn ($q) => str_contains($q['query'], 'from `users`') && str_contains($q['query'], 'in (')
        );
        if ($usersMorphQuery) {
            $this->assertStringNotContainsString('`salary`', $usersMorphQuery['query']);
            $this->assertStringNotContainsString('`password`', $usersMorphQuery['query']);
        }
    }

    public function test_archive_browse_scopes_system_and_external_queries_without_breaking_serialized_cards(): void
    {
        ArchiveFolder::ensureSystemFolders();

        $manager = User::factory()->create(['role' => Role::MANAGER]);
        $client = Client::create([
            'name' => 'Archive Step6 Client',
            'bank_name' => 'Secret Bank',
        ]);

        $planFolder = ArchiveFolder::where('module_key', 'plan_posts')->firstOrFail();

        $plan = ContentPlan::create([
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-30',
            'planned_delivery_date' => '2026-10-29',
        ]);

        $post = PlanPost::create([
            'content_plan_id' => $plan->id,
            'target_date' => '2026-11-10',
            'designer_id' => $manager->id,
            'post_type' => 'Reels',
            'objective' => 'Archived Step6 Reel',
            'caption' => str_repeat('Long caption ', 40),
            'hashtags' => '#step6',
            'archive_folder_id' => $planFolder->id,
            'archived_at' => now(),
            'archived_by' => $manager->id,
            'archive_reason' => 'Step6 test archive',
        ]);

        $projectFolder = ArchiveFolder::where('module_key', 'projects')->firstOrFail();
        $project = Project::create([
            'name' => 'Archived Step6 Project',
            'status' => 'مكتمل',
            'start_date' => '2026-11-01',
            'end_date' => '2026-11-20',
            'description' => str_repeat('Long project description ', 20),
            'archive_folder_id' => $projectFolder->id,
            'archived_at' => now(),
            'archived_by' => $manager->id,
        ]);

        QuickTask::create([
            'created_by' => $manager->id,
            'assigned_to' => $manager->id,
            'title' => 'Archived Step6 QuickTask',
            'status' => 'completed',
            'deadline' => now()->addDay(),
            'archive_folder_id' => ArchiveFolder::where('module_key', 'quick_tasks')->firstOrFail()->id,
            'archived_at' => now(),
            'archived_by' => $manager->id,
        ]);

        ArchiveExternalItem::create([
            'folder_id' => null,
            'created_by' => $manager->id,
            'item_type' => 'note',
            'title' => 'Archive Step6 Root Note',
            'description' => 'Step6 external item description',
        ]);

        Sanctum::actingAs($manager);
        DB::enableQueryLog();
        DB::flushQueryLog();

        $res = $this->getJson('/api/archive/browse?search=Step6');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertOk();

        $items = collect($res->json('items'));
        $postCard = $items->firstWhere('uid', "plan_posts:{$post->id}");
        $this->assertNotNull($postCard);
        $this->assertSame('Archived Step6 Reel', $postCard['title']);
        $this->assertSame('Archive Step6 Client', $postCard['meta']['client_name']);

        $projectCard = $items->firstWhere('uid', "projects:{$project->id}");
        $this->assertNotNull($projectCard);
        $this->assertSame('Archived Step6 Project', $projectCard['title']);

        $planPostQuery = collect($queries)->first(
            fn ($q) => str_contains($q['query'], 'from `plan_posts`')
                && !str_contains($q['query'], 'count(')
                && !str_contains($q['query'], 'COUNT(')
        );
        $this->assertNotNull($planPostQuery);
        $this->assertStringNotContainsString('`caption`', $planPostQuery['query']);
        $this->assertStringNotContainsString('`hashtags`', $planPostQuery['query']);
        $this->assertStringNotContainsString('`rejection_history`', $planPostQuery['query']);
    }
}
