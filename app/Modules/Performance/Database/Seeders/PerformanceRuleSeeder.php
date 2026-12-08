<?php

namespace App\Modules\Performance\Database\Seeders;

use App\Modules\Performance\Enums\PointRuleCategory;
use App\Modules\Performance\Models\PerformancePointRule;
use Illuminate\Database\Seeder;

class PerformanceRuleSeeder extends Seeder
{
    public function run(): void
    {
        $rules = [
            [
                'code' => 'delivery_early',
                'name_ar' => 'تسليم مبكر قبل الموعد',
                'description_ar' => 'مكافأة عند إنجاز أو تسليم المهمة قبل موعدها الفعلي بساعة على الأقل.',
                'category' => PointRuleCategory::TIMELINESS->value,
                'points' => 15,
                'grace_minutes' => 30,
                'min_delay_minutes' => null,
                'max_delay_minutes' => null,
                'is_active' => true,
                'sort_order' => 10,
            ],
            [
                'code' => 'delivery_on_time',
                'name_ar' => 'تسليم في الموعد المحدد',
                'description_ar' => 'مكافأة الالتزام بالتسليم ضمن الموعد الفعلي العادل (يشمل فترة السماح وأي ترحيل تشفيت معتمد).',
                'category' => PointRuleCategory::TIMELINESS->value,
                'points' => 10,
                'grace_minutes' => 30,
                'min_delay_minutes' => 0,
                'max_delay_minutes' => 30,
                'is_active' => true,
                'sort_order' => 20,
            ],
            [
                'code' => 'delivery_late_minor',
                'name_ar' => 'تأخير بسيط عن الموعد',
                'description_ar' => 'خصم عند التسليم بعد انتهاء فترة السماح وحتى 4 ساعات عمل فعلية عن الموعد العادل.',
                'category' => PointRuleCategory::TIMELINESS->value,
                'points' => -5,
                'grace_minutes' => 30,
                'min_delay_minutes' => 31,
                'max_delay_minutes' => 240,
                'is_active' => true,
                'sort_order' => 30,
            ],
            [
                'code' => 'delivery_late_moderate',
                'name_ar' => 'تأخير متوسط عن الموعد',
                'description_ar' => 'خصم عند التسليم بتأخير يتجاوز 4 ساعات عمل وحتى 24 ساعة عمل فعلية (3 أيام عمل).',
                'category' => PointRuleCategory::TIMELINESS->value,
                'points' => -12,
                'grace_minutes' => 30,
                'min_delay_minutes' => 241,
                'max_delay_minutes' => 1440,
                'is_active' => true,
                'sort_order' => 40,
            ],
            [
                'code' => 'delivery_late_severe',
                'name_ar' => 'تأخير شديد عن الموعد',
                'description_ar' => 'خصم عند تجاوز التأخير 24 ساعة عمل فعلية بعد الموعد العادل (مع استثناء الليل والعطلات).',
                'category' => PointRuleCategory::TIMELINESS->value,
                'points' => -20,
                'grace_minutes' => 30,
                'min_delay_minutes' => 1441,
                'max_delay_minutes' => null,
                'is_active' => true,
                'sort_order' => 50,
            ],
            [
                'code' => 'plan_stage_on_time',
                'name_ar' => 'إتمام مرحلة خطة محتوى في الموعد',
                'description_ar' => 'مكافأة المسؤول أو المراجع عند تسليم/اعتماد مرحلة الخطة ضمن التاريخ المخطط.',
                'category' => PointRuleCategory::TIMELINESS->value,
                'points' => 12,
                'grace_minutes' => 60,
                'min_delay_minutes' => 0,
                'max_delay_minutes' => 60,
                'is_active' => true,
                'sort_order' => 60,
            ],
            [
                'code' => 'plan_stage_late',
                'name_ar' => 'تأخير مرحلة خطة محتوى',
                'description_ar' => 'خصم عند تأخر مرحلة التسليم الابتدائي أو المراجعة أو التسليم النهائي عن موعدها.',
                'category' => PointRuleCategory::TIMELINESS->value,
                'points' => -10,
                'grace_minutes' => 60,
                'min_delay_minutes' => 61,
                'max_delay_minutes' => null,
                'is_active' => true,
                'sort_order' => 70,
            ],
            [
                'code' => 'post_clean_approval',
                'name_ar' => 'اعتماد منشور بدون ملاحظات رفض',
                'description_ar' => 'حافز جودة عند اعتماد المنشور دون وجود سجل رفض مسبق.',
                'category' => PointRuleCategory::QUALITY->value,
                'points' => 5,
                'grace_minutes' => 0,
                'min_delay_minutes' => null,
                'max_delay_minutes' => null,
                'is_active' => true,
                'sort_order' => 80,
            ],
            [
                'code' => 'post_rejection_penalty',
                'name_ar' => 'رفض جودة منشور وإعادته للتعديل',
                'description_ar' => 'خصم نقاط بسيط عند رفض المنشور من مراجع القسم أو المدير.',
                'category' => PointRuleCategory::QUALITY->value,
                'points' => -4,
                'grace_minutes' => 0,
                'min_delay_minutes' => null,
                'max_delay_minutes' => null,
                'is_active' => true,
                'sort_order' => 90,
            ],
            [
                'code' => 'urgent_on_time_bonus',
                'name_ar' => 'إنجاز مهمة عاجلة في موعدها',
                'description_ar' => 'مكافأة إضافية لإنجاز العناصر الموسومة كعاجلة في موعدها العادل.',
                'category' => PointRuleCategory::PRIORITY->value,
                'points' => 5,
                'grace_minutes' => 30,
                'min_delay_minutes' => null,
                'max_delay_minutes' => null,
                'is_active' => true,
                'sort_order' => 100,
            ],
            [
                'code' => 'overdue_unclosed_penalty',
                'name_ar' => 'مهمة متأخرة مفتوحة لم تُسلّم',
                'description_ar' => 'خصم آلي مؤقت عند تجاوز الموعد العادل بـ 24 ساعة عمل دون تسليم، ويُستبدل بالتقييم النهائي فور الإتمام.',
                'category' => PointRuleCategory::TIMELINESS->value,
                'points' => -15,
                'grace_minutes' => 1440,
                'min_delay_minutes' => 1441,
                'max_delay_minutes' => null,
                'is_active' => true,
                'sort_order' => 110,
            ],
        ];

        foreach ($rules as $rule) {
            PerformancePointRule::updateOrCreate(
                ['code' => $rule['code']],
                $rule
            );
        }
    }
}
