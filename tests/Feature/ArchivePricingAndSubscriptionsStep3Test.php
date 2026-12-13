<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use App\Modules\Archive\Models\ArchiveFolder;
use App\Modules\Pricing\Enums\DocumentType;
use App\Modules\Pricing\Enums\QuotationStatus;
use App\Modules\Pricing\Enums\ServiceBillingType;
use App\Modules\Pricing\Models\PricingCategory;
use App\Modules\Pricing\Models\PricingService;
use App\Modules\Pricing\Models\Quotation;
use App\Modules\Subscriptions\Jobs\DispatchSubscriptionReminderJob;
use App\Modules\Subscriptions\Models\Subscription;
use App\Modules\Subscriptions\Services\NotificationDispatcherService;
use App\Modules\Subscriptions\Services\SubscriptionReminderEvaluatorService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class ArchivePricingAndSubscriptionsStep3Test extends TestCase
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
            'name' => 'مدير التسعير والاشتراكات',
            'role' => Role::MANAGER,
        ]);
    }

    public function test_pricing_and_subscriptions_archive_columns_and_system_folders(): void
    {
        foreach (['quotations', 'pricing_services', 'subscriptions'] as $table) {
            foreach (['archived_at', 'archived_by', 'archive_reason', 'is_auto_archived', 'archive_folder_id'] as $col) {
                $this->assertTrue(Schema::hasColumn($table, $col), "Missing {$col} on {$table}");
            }
        }

        $folders = ArchiveFolder::ensureSystemFolders();
        $this->assertTrue($folders->has('quotations'));
        $this->assertTrue($folders->has('pricing_services'));
        $this->assertTrue($folders->has('subscriptions'));
    }

    public function test_archive_and_restore_pricing_services_and_quotations(): void
    {
        $this->actingAs($this->manager);

        $category = PricingCategory::create([
            'name' => 'خدمات السوشيال',
            'slug' => 'social-services-' . uniqid(),
            'color' => '#38bdf8',
        ]);

        $service = PricingService::create([
            'category_id' => $category->id,
            'code' => 'SRV-ARCH-' . rand(100, 999),
            'name' => 'باقة إدارة قديمة',
            'deliverables' => ['إدارة الحساب', 'تقرير شهري'],
            'billing_type' => ServiceBillingType::MONTHLY,
            'unit_price' => 4500,
            'currency' => 'EGP',
            'is_active' => true,
            'created_by' => $this->manager->id,
        ]);

        // Prime pricing service options cache
        $optsBefore = $this->getJson('/api/pricing/services/options');
        $optsBefore->assertOk();
        $this->assertContains($service->id, collect($optsBefore->json('data'))->pluck('id')->all());

        // Archive service
        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'pricing_services',
            'id' => $service->id,
            'reason' => 'تم استبدالها بباقة جديدة',
        ])->assertOk()->assertJsonPath('archived_count', 1);

        $this->assertTrue($service->fresh()->isArchived());
        $this->assertNotContains($service->id, PricingService::active()->pluck('id')->all());

        // Hidden from options and catalog list immediately (cache cleared!)
        $optsAfter = $this->getJson('/api/pricing/services/options');
        $optsAfter->assertOk();
        $this->assertNotContains($service->id, collect($optsAfter->json('data'))->pluck('id')->all());

        $listAfter = $this->getJson('/api/pricing/services');
        $listAfter->assertOk();
        $this->assertNotContains($service->id, collect($listAfter->json('data.data'))->pluck('id')->all());

        // Create and archive quotation
        $quotation = Quotation::create([
            'quotation_number' => 'QT-ARCH-' . rand(1000, 9999),
            'document_type' => DocumentType::QUOTATION,
            'status' => QuotationStatus::REJECTED,
            'title' => 'عرض سعر قديم للعميل',
            'client_name' => 'عميل التجربة',
            'issue_date' => '2026-12-01',
            'valid_until' => '2026-12-10',
            'currency' => 'EGP',
            'subtotal' => 9000,
            'total_amount' => 9000,
            'created_by' => $this->manager->id,
        ]);

        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'quotations',
            'id' => $quotation->id,
            'reason' => 'عرض منتهي الصلاحية',
        ])->assertOk()->assertJsonPath('archived_count', 1);

        $qtList = $this->getJson('/api/pricing/quotations');
        $qtList->assertOk();
        $this->assertNotContains($quotation->id, collect($qtList->json('data.data'))->pluck('id')->all());

        // Browse archive folder for quotations
        $qtFolder = ArchiveFolder::where('module_key', 'quotations')->where('is_system', true)->firstOrFail();
        $browseQt = $this->getJson("/api/archive/browse?folder_id={$qtFolder->id}");
        $browseQt->assertOk();
        $qtItem = collect($browseQt->json('items'))->firstWhere('uid', "quotations:{$quotation->id}");
        $this->assertNotNull($qtItem);
        $this->assertStringContainsString('عرض سعر قديم للعميل', $qtItem['title']);

        // Restore both service and quotation
        $this->postJson('/api/archive/items/restore', [
            'items' => [
                ['module_key' => 'pricing_services', 'id' => $service->id],
                ['module_key' => 'quotations', 'id' => $quotation->id],
            ],
        ])->assertOk()->assertJsonPath('restored_count', 2);

        $optsRestored = $this->getJson('/api/pricing/services/options');
        $this->assertContains($service->id, collect($optsRestored->json('data'))->pluck('id')->all());

        $qtListRestored = $this->getJson('/api/pricing/quotations');
        $this->assertContains($quotation->id, collect($qtListRestored->json('data.data'))->pluck('id')->all());
    }

    public function test_archive_subscription_excludes_from_lists_stats_and_automated_reminders(): void
    {
        $this->actingAs($this->manager);

        $activeSub = Subscription::create([
            'name' => 'Active Workspace Hosting',
            'category' => 'hosting',
            'provider_name' => 'AWS',
            'domain_or_identifier' => 'active.oms.test',
            'amount' => 100,
            'currency' => 'USD',
            'billing_cycle' => 'monthly',
            'start_date' => Carbon::today()->subMonth()->toDateString(),
            'next_expiry_date' => Carbon::today()->addDays(3)->toDateString(),
            'status' => 'expiring_soon',
            'channels' => ['system'],
            'reminder_days_before' => [7, 3, 1, 0],
            'notify_user_ids' => [$this->manager->id],
            'created_by' => $this->manager->id,
        ]);

        $archivedSub = Subscription::create([
            'name' => 'Old Deprecated Domain',
            'category' => 'domain',
            'provider_name' => 'GoDaddy',
            'domain_or_identifier' => 'legacy-archived.test',
            'amount' => 50,
            'currency' => 'USD',
            'billing_cycle' => 'annual',
            'start_date' => Carbon::today()->subYear()->toDateString(),
            'next_expiry_date' => Carbon::today()->addDays(3)->toDateString(),
            'status' => 'expiring_soon',
            'channels' => ['system'],
            'reminder_days_before' => [7, 3, 1, 0],
            'notify_user_ids' => [$this->manager->id],
            'created_by' => $this->manager->id,
        ]);

        // Archive target subscription
        $this->postJson('/api/archive/items/archive', [
            'module_key' => 'subscriptions',
            'id' => $archivedSub->id,
            'reason' => 'تم إلغاء الدومين القديم',
        ])->assertOk()->assertJsonPath('archived_count', 1);

        $archivedSub->refresh();
        $this->assertTrue($archivedSub->isArchived());

        // Hidden from active list
        $listResp = $this->getJson('/api/subscriptions');
        $listResp->assertOk();
        $listedIds = collect($listResp->json('data.items'))->pluck('id')->all();
        $this->assertContains($activeSub->id, $listedIds);
        $this->assertNotContains($archivedSub->id, $listedIds);

        // Reminder evaluator skips archived subscription completely
        $this->assertNotContains($archivedSub->id, Subscription::needsReminderCheck()->pluck('id')->all());
        $this->assertContains($activeSub->id, Subscription::needsReminderCheck()->pluck('id')->all());

        /** @var SubscriptionReminderEvaluatorService $evaluator */
        $evaluator = app(SubscriptionReminderEvaluatorService::class);
        $dryReport = $evaluator->evaluateAll(true, false, Carbon::today());
        $checkedSubIds = collect($dryReport['items'] ?? [])->pluck('subscription_id')->all();
        $this->assertNotContains($archivedSub->id, $checkedSubIds);

        // DispatchSubscriptionReminderJob skips archived subscription safely
        $dispatcherMock = Mockery::mock(NotificationDispatcherService::class);
        $dispatcherMock->shouldNotReceive('dispatch');
        (new DispatchSubscriptionReminderJob($archivedSub->id, 3))->handle($dispatcherMock);

        // Visible in Archive browse under subscriptions folder
        $subFolder = ArchiveFolder::where('module_key', 'subscriptions')->where('is_system', true)->firstOrFail();
        $browseSub = $this->getJson("/api/archive/browse?folder_id={$subFolder->id}");
        $browseSub->assertOk();
        $found = collect($browseSub->json('items'))->firstWhere('uid', "subscriptions:{$archivedSub->id}");
        $this->assertNotNull($found);
        $this->assertSame('Old Deprecated Domain', $found['title']);

        // Restore brings it back cleanly
        $this->postJson('/api/archive/items/restore', [
            'module_key' => 'subscriptions',
            'id' => $archivedSub->id,
        ])->assertOk()->assertJsonPath('restored_count', 1);

        $this->assertContains($archivedSub->id, Subscription::needsReminderCheck()->pluck('id')->all());
    }
}
