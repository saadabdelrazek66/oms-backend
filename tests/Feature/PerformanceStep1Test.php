<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\ContentPlan;
use App\Models\Permission;
use App\Models\PlanPost;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Modules\Finance\Enums\ExpenseCycle;
use App\Modules\Finance\Enums\PaymentMethod;
use App\Modules\Finance\Enums\TransactionStatus;
use App\Modules\Finance\Enums\TransactionType;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Models\FinancialCategory;
use App\Services\WorkloadCascadingService;
use Carbon\Carbon;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PerformanceStep1Test extends TestCase
{
    use DatabaseTransactions;

    private User $manager;
    private array $employees = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }

        if (Permission::count() === 0) {
            $this->seed(PermissionSeeder::class);
        }

        Carbon::setTestNow(Carbon::today()->next(Carbon::SATURDAY)->setTime(11, 0));

        $workingDays = ['saturday', 'sunday', 'monday', 'tuesday', 'wednesday', 'thursday'];

        $this->manager = User::factory()->create([
            'role' => Role::MANAGER,
            'email' => 'perf-mgr-s1@octomedia.com',
            'working_days' => $workingDays,
        ]);

        $perms = Permission::whereIn('code', ['workload.view', 'tasks.view', 'posts.view'])->pluck('id')->all();
        for ($i = 1; $i <= 4; $i++) {
            $emp = User::factory()->create([
                'role' => Role::EMPLOYEE,
                'name' => "Perf Emp {$i}",
                'email' => "perf-emp-{$i}-s1@octomedia.com",
                'working_days' => $workingDays,
                'daily_work_hours' => 8.0,
            ]);
            $emp->permissions()->sync($perms);
            $emp->forceFill(['has_custom_permissions' => true])->save();
            $this->employees[] = $emp;
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_leaderboard_eliminates_n_plus_1_and_matches_exact_metrics(): void
    {
        $today = Carbon::today();
        $project = Project::create([
            'name' => 'مشروع قياس الأداء',
            'status' => 'جاري التنفيذ',
            'start_date' => $today->copy()->subDays(5)->toDateString(),
            'end_date' => $today->copy()->addDays(10)->toDateString(),
        ]);

        Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employees[0]->id,
            'title' => 'مهمة متأخرة',
            'status' => 'todo',
            'due_date' => $today->copy()->subDays(2)->toDateString(),
        ]);

        $client = Client::create(['name' => 'عميل الأداء']);
        $plan = ContentPlan::create([
            'name' => 'خطة الأداء',
            'client_id' => $client->id,
            'plan_type' => 'شهري',
            'planned_delivery_date' => $today->copy()->addDays(15)->toDateTimeString(),
            'planned_review_date' => $today->copy()->addDays(12)->toDateTimeString(),
            'requires_review' => true,
            'status' => 'reviewed',
            'start_date' => $today->copy()->subDays(3)->toDateString(),
            'end_date' => $today->copy()->addDays(15)->toDateString(),
        ]);

        PlanPost::create([
            'content_plan_id' => $plan->id,
            'designer_id' => $this->employees[0]->id,
            'reviewer_ids' => [$this->employees[1]->id, $this->employees[2]->id],
            'post_type' => 'تصميم',
            'target_date' => $today->copy()->addDay()->toDateString(),
            'deadline' => $today->copy()->subDay()->toDateTimeString(),
            'delivered_at' => null,
            'actual_publish_status' => 'لم يتم',
            'finance_status' => 'غير ممول',
        ]);

        DB::enableQueryLog();
        DB::flushQueryLog();

        $res1 = $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/dashboard/manager/leaderboard?range=all')
            ->assertStatus(200);

        $queriesBefore = count(DB::getQueryLog());
        DB::disableQueryLog();

        // إضافة 5 موظفين إضافيين بمهام ومنشورات -> يجب أن يظل عدد الاستعلامات ثابتاً O(1) بلا N+1
        for ($j = 5; $j <= 9; $j++) {
            $extra = User::factory()->create([
                'role' => Role::EMPLOYEE,
                'name' => "Perf Extra {$j}",
                'email' => "perf-extra-{$j}@octomedia.com",
            ]);
            Task::create([
                'project_id' => $project->id,
                'created_by' => $this->manager->id,
                'assigned_to' => $extra->id,
                'title' => "مهمة إضافية {$j}",
                'status' => 'todo',
                'due_date' => $today->toDateString(),
            ]);
        }

        DB::enableQueryLog();
        DB::flushQueryLog();

        $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/dashboard/manager/leaderboard?range=all')
            ->assertStatus(200);

        $queriesAfter = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(5, $queriesAfter, 'Leaderboard should run at most 5 SQL queries regardless of employee count.');
        $this->assertLessThanOrEqual($queriesBefore, $queriesAfter);

        $rows = collect($res1->json('data.data'));
        $emp0 = $rows->firstWhere('id', $this->employees[0]->id);
        $emp1 = $rows->firstWhere('id', $this->employees[1]->id);

        $this->assertNotNull($emp0);
        $this->assertEquals(2, $emp0['metrics']['total']['overall']);
        $this->assertEquals(1, $emp0['metrics']['total']['tasks']);
        $this->assertEquals(1, $emp0['metrics']['total']['exec_posts']);
        $this->assertEquals(2, $emp0['metrics']['overdue']['overall']);
        $this->assertEquals(100, $emp0['overdue_rate']);

        $this->assertNotNull($emp1);
        $this->assertEquals(1, $emp1['metrics']['total']['rev_posts']);
        $this->assertEquals(1, $emp1['metrics']['overdue']['rev_posts']);

        $drillRes = $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/dashboard/manager/drilldown?type=overdue_tasks&limit=10')
            ->assertStatus(200);
        $this->assertGreaterThanOrEqual(1, $drillRes->json('total_count'));
    }

    public function test_week_capacity_batches_schedule_queries_cleanly(): void
    {
        $sat = Carbon::today()->toDateString();
        $sun = Carbon::today()->addDay()->toDateString();

        $project = Project::create([
            'name' => 'مشروع الأسبوع المجمع',
            'status' => 'جاري التنفيذ',
            'start_date' => $sat,
            'end_date' => Carbon::today()->addDays(10)->toDateString(),
        ]);

        $task = Task::create([
            'project_id' => $project->id,
            'created_by' => $this->manager->id,
            'assigned_to' => $this->employees[0]->id,
            'title' => 'مهمة 4 ساعات',
            'status' => 'todo',
            'due_date' => $sat,
            'estimated_hours' => 4.0,
        ]);

        app(WorkloadCascadingService::class)->shiftTaskHours(
            $this->employees[0]->id,
            'task',
            $task->id,
            1.5,
            $sat,
            $sun,
            'تقسيم أسبوعي',
            'manual'
        );

        DB::enableQueryLog();
        DB::flushQueryLog();

        $res = $this->actingAs($this->employees[0], 'sanctum')
            ->getJson("/api/workload/week-capacity?start_date={$sat}")
            ->assertStatus(200);

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // قبل التحسين كانت 6 أيام * ~6 استعلامات = 36+ استعلام؛ الآن حزمة واحدة بحد أقصى 16 استعلاماً شاملاً المصادقة والإعدادات
        $this->assertLessThanOrEqual(16, count($queries), 'week-capacity executed too many queries (expected batch loading).');

        $days = collect($res->json('data'));
        $this->assertCount(6, $days);
        $satDay = $days->firstWhere('date', $sat);
        $sunDay = $days->firstWhere('date', $sun);

        $this->assertEquals(2.5, (float) $satDay['total_hours']);
        $this->assertEquals(1.5, (float) $sunDay['total_hours']);
    }

    public function test_distributed_finance_transactions_use_sql_union_pagination(): void
    {
        $account = FinancialAccount::create([
            'name' => 'Perf Cashbox',
            'type' => 'cash',
            'currency' => 'EGP',
            'initial_balance' => 50000,
            'current_balance' => 50000,
            'is_active' => true,
        ]);

        $annualCat = FinancialCategory::create([
            'name' => 'اشتراك سنوي اختبار أداء',
            'slug' => 'perf-annual-cat',
            'type' => TransactionType::EXPENSE,
            'default_expense_cycle' => ExpenseCycle::ANNUAL,
            'default_allocation_months' => 12,
        ]);

        $incomeCat = FinancialCategory::create([
            'name' => 'إيراد أداء',
            'slug' => 'perf-income-cat',
            'type' => TransactionType::INCOME,
        ]);

        // استخدام شهر معزول في الماضي 2025-04 لتجنب قيود السنة المستقبلية أو بيانات الاختبارات الأخرى
        $this->actingAs($this->manager, 'sanctum')
            ->postJson('/api/finance/transactions', [
                'account_id' => $account->id,
                'category_id' => $annualCat->id,
                'type' => TransactionType::EXPENSE->value,
                'amount' => 12000,
                'payment_method' => PaymentMethod::CASH->value,
                'status' => TransactionStatus::COMPLETED->value,
                'beneficiary_name' => 'Perf Server Vendor',
                'expense_cycle' => ExpenseCycle::ANNUAL->value,
                'allocation_start_month' => '2025-04',
                'transaction_date' => '2025-04-05',
            ])->assertCreated();

        for ($d = 12; $d <= 16; $d++) {
            $this->actingAs($this->manager, 'sanctum')
                ->postJson('/api/finance/transactions', [
                    'account_id' => $account->id,
                    'category_id' => $incomeCat->id,
                    'type' => TransactionType::INCOME->value,
                    'amount' => 1000,
                    'payment_method' => PaymentMethod::BANK_TRANSFER->value,
                    'status' => TransactionStatus::COMPLETED->value,
                    'beneficiary_name' => "Perf Income Client {$d}",
                    'transaction_date' => "2025-04-{$d}",
                ])->assertCreated();
        }

        $page1 = $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/finance/transactions?start_date=2025-04-01&end_date=2025-04-30&per_page=5&page=1')
            ->assertStatus(200);

        $this->assertEquals(6, $page1->json('data.meta.total'));
        $this->assertEquals(6, $page1->json('data.summary.total_count'));
        $this->assertCount(5, $page1->json('data.data'));
        $this->assertSame('5000.00', $page1->json('data.summary.total_income'));
        $this->assertSame('1000.00', $page1->json('data.summary.total_expense'));
        $this->assertSame('4000.00', $page1->json('data.summary.net_profit'));

        $page2 = $this->actingAs($this->manager, 'sanctum')
            ->getJson('/api/finance/transactions?start_date=2025-04-01&end_date=2025-04-30&per_page=5&page=2')
            ->assertStatus(200);

        $this->assertCount(1, $page2->json('data.data'));
        $this->assertTrue($page2->json('data.data.0.is_amortized_installment'));
        $this->assertSame('1000.00', $page2->json('data.data.0.amount'));
    }
}
