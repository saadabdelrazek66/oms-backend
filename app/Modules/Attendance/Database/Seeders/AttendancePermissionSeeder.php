<?php

namespace App\Modules\Attendance\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class AttendancePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            [
                'code' => 'attendance.clock',
                'module' => 'attendance',
                'action' => 'create',
                'name_ar' => 'تسجيل الحضور والانصراف والاستراحات',
                'description_ar' => 'تسجيل بداية ونهاية الدوام والاستراحات وإرسال إشارات النشاط والرد على تحقق الحضور.',
                'sort_order' => 160,
            ],
            [
                'code' => 'attendance.view_own',
                'module' => 'attendance',
                'action' => 'view',
                'name_ar' => 'عرض سجل الحضور الشخصي والأجهزة المعتمدة',
                'description_ar' => 'متابعة سجل الحضور الشخصي ودرجات الموثوقية والأجهزة الموثقة.',
                'sort_order' => 161,
            ],
            [
                'code' => 'attendance.view_team',
                'module' => 'attendance',
                'action' => 'view',
                'name_ar' => 'عرض حضور الفريق والتقارير المباشرة',
                'description_ar' => 'متابعة حالة حضور الفريق المباشرة والملخصات اليومية والشهرية.',
                'sort_order' => 162,
            ],
            [
                'code' => 'attendance.manage_reviews',
                'module' => 'attendance',
                'action' => 'manage',
                'name_ar' => 'مراجعة تنبيهات التلاعب والأجهزة والحضور',
                'description_ar' => 'اعتماد أو إلغاء أجهزة الموظفين ومعالجة تنبيهات التحايل والحالات غير المكتملة.',
                'sort_order' => 163,
            ],
            [
                'code' => 'attendance.manage_settings',
                'module' => 'attendance',
                'action' => 'manage',
                'name_ar' => 'إدارة سياسة الحضور وشبكة وموقع الشركة',
                'description_ar' => 'تحديد نطاق GPS وعناوين IP المعتمدة وإعدادات تحقق العمل عن بعد.',
                'sort_order' => 164,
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
