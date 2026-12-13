<?php

namespace Tests\Feature;

use App\Models\NotificationTemplate;
use App\Services\TemplateSyntaxValidator;
use Database\Seeders\NotificationTemplateSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NotificationTemplatesStep2Test extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() === 'sqlite') {
            $this->artisan('migrate');
        }
    }

    public function test_all_seeded_templates_pass_syntax_validation_with_time_placeholders(): void
    {
        $this->seed(NotificationTemplateSeeder::class);

        /** @var TemplateSyntaxValidator $validator */
        $validator = app(TemplateSyntaxValidator::class);

        $templates = NotificationTemplate::orderBy('sort_order')->get();
        $this->assertGreaterThanOrEqual(25, $templates->count());

        foreach ($templates as $tpl) {
            $res = $validator->validate($tpl, $tpl->default_body, $tpl->default_title);
            $this->assertTrue(
                $res['is_valid'],
                "Template [{$tpl->key}] failed syntax validation: " . json_encode($res['errors'], JSON_UNESCAPED_UNICODE)
            );
            $this->assertEmpty(
                $res['warnings'],
                "Template [{$tpl->key}] had validation warnings: " . json_encode($res['warnings'], JSON_UNESCAPED_UNICODE)
            );
        }

        // Verify operational templates include standardized time tags
        foreach (['plan_assigned', 'plan_delayed_alert', 'post_execution_started', 'post_rejected', 'quick_task_created', 'quick_task_rejected', 'project_task_assigned'] as $key) {
            $tpl = NotificationTemplate::where('key', $key)->firstOrFail();
            $this->assertStringContainsString('{deadline}', $tpl->default_body, "Missing {deadline} in {$key}");
            $this->assertStringContainsString('{time_remaining}', $tpl->default_body, "Missing {time_remaining} in {$key}");
        }
    }

    public function test_seeder_preserves_manager_custom_template_body_while_updating_default_body_and_placeholders(): void
    {
        $this->seed(NotificationTemplateSeeder::class);

        $customBody = 'نص مخصص من المدير للعميل {client_name} والخطة {plan_name}';
        $tpl = NotificationTemplate::where('key', 'plan_assigned')->firstOrFail();
        $tpl->update([
            'template_body' => $customBody,
            'is_enabled' => false,
        ]);

        // Re-running seeder MUST NOT overwrite manager's customized text or disabled flag
        $this->seed(NotificationTemplateSeeder::class);

        $tpl->refresh();
        $this->assertSame($customBody, $tpl->template_body);
        $this->assertFalse((bool) $tpl->is_enabled);
        $this->assertStringContainsString('{time_remaining}', $tpl->default_body);

        $tags = collect($tpl->available_placeholders)->pluck('tag')->all();
        $this->assertContains('{deadline}', $tags);
        $this->assertContains('{time_remaining}', $tags);
    }
}
