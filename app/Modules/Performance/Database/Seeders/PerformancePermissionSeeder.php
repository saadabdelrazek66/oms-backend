<?php

namespace App\Modules\Performance\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class PerformancePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            [
                'code' => 'performance.view_own',
                'module' => 'performance',
                'action' => 'view',
                'name_ar' => 'عرض نقاط وتقييم الأداء الشخصي',
                'description_ar' => 'متابعة رصيد النقاط الشهري وسجل المكافآت والخصومات وتفاصيل مواعيد التشفيت.',
                'sort_order' => 170,
            ],
            [
                'code' => 'performance.view_team',
                'module' => 'performance',
                'action' => 'view',
                'name_ar' => 'عرض تقييم ونقاط الفريق',
                'description_ar' => 'استعراض لوحة نقاط وتقييمات الموظفين وتفاصيل الالتزام بالمواعيد.',
                'sort_order' => 171,
            ],
            [
                'code' => 'performance.manage',
                'module' => 'performance',
                'action' => 'manage',
                'name_ar' => 'إدارة قواعد النقاط والإعفاءات والتقييم اليدوي',
                'description_ar' => 'ضبط أوزان وقواعد النقاط، إضافة مكافأة أو خصم يدوي، وإعفاء الخصومات بأسباب موثقة.',
                'sort_order' => 172,
            ],
        ];

        foreach ($permissions as $perm) {
            Permission::updateOrCreate(
                ['code' => $perm['code']],
                $perm
            );
        }
    }
}
