<?php

namespace App\Modules\Leaves\Database\Seeders;

use App\Modules\Leaves\Enums\LeaveDeductionSource;
use App\Modules\Leaves\Models\LeaveType;
use Illuminate\Database\Seeder;

class LeaveTypeSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            [
                'code' => 'annual',
                'name' => 'إجازة اعتيادية (سنوية)',
                'description' => 'الرصيد السنوي الأساسي المخطط مسبقاً وفق لائحة الشركة وقانون العمل بالقطاع الخاص.',
                'color' => '#38bdf8',
                'deduction_source' => LeaveDeductionSource::INDEPENDENT->value,
                'default_annual_days' => 21,
                'min_notice_days' => 3,
                'allow_backdated_days' => 0,
                'max_consecutive_days' => null,
                'requires_attachment' => false,
                'attachment_after_days' => null,
                'counts_weekends' => false,
                'counts_holidays' => false,
                'allow_half_day' => true,
                'is_paid' => true,
                'eligible_work_types' => ['onsite', 'remote'],
                'is_system' => true,
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'code' => 'casual',
                'name' => 'إجازة عارضة (طارئة)',
                'description' => 'للظروف الفجائية الطارئة (تُخصم تلقائياً من الرصيد السنوي بحد أقصى يومان في المرة الواحدة).',
                'color' => '#f59e0b',
                'deduction_source' => LeaveDeductionSource::FROM_ANNUAL->value,
                'default_annual_days' => 7,
                'min_notice_days' => 0,
                'allow_backdated_days' => 1,
                'max_consecutive_days' => 2,
                'requires_attachment' => false,
                'attachment_after_days' => null,
                'counts_weekends' => false,
                'counts_holidays' => false,
                'allow_half_day' => false,
                'is_paid' => true,
                'eligible_work_types' => ['onsite', 'remote'],
                'is_system' => true,
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'code' => 'sick',
                'name' => 'إجازة مرضية',
                'description' => 'للظروف الصحية والمرضية؛ يلزم إرفاق تقرير طبي معتمد عند تجاوز يومين متصلين.',
                'color' => '#10b981',
                'deduction_source' => LeaveDeductionSource::INDEPENDENT->value,
                'default_annual_days' => 15,
                'min_notice_days' => 0,
                'allow_backdated_days' => 3,
                'max_consecutive_days' => null,
                'requires_attachment' => false,
                'attachment_after_days' => 2,
                'counts_weekends' => false,
                'counts_holidays' => false,
                'allow_half_day' => false,
                'is_paid' => true,
                'eligible_work_types' => ['onsite', 'remote'],
                'is_system' => true,
                'is_active' => true,
                'sort_order' => 3,
            ],
            [
                'code' => 'unpaid',
                'name' => 'إجازة بدون أجر',
                'description' => 'تُمنح بموافقة الإدارة عند استنفاد الرصيد أو للظروف الخاصة وتُخصم من مستحقات الشهر.',
                'color' => '#94a3b8',
                'deduction_source' => LeaveDeductionSource::UNPAID->value,
                'default_annual_days' => 0,
                'min_notice_days' => 2,
                'allow_backdated_days' => 0,
                'max_consecutive_days' => 30,
                'requires_attachment' => false,
                'attachment_after_days' => null,
                'counts_weekends' => false,
                'counts_holidays' => false,
                'allow_half_day' => true,
                'is_paid' => false,
                'eligible_work_types' => ['onsite', 'remote'],
                'is_system' => true,
                'is_active' => true,
                'sort_order' => 4,
            ],
        ];

        foreach ($types as $type) {
            LeaveType::updateOrCreate(
                ['code' => $type['code']],
                $type
            );
        }
    }
}
