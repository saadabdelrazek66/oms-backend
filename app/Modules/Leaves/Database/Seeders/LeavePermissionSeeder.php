<?php

namespace App\Modules\Leaves\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class LeavePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            [
                'code' => 'leaves.view_own',
                'module' => 'leaves',
                'action' => 'view',
                'name_ar' => 'عرض رصيد وطلبات الإجازات الشخصية',
                'description_ar' => 'استعراض رصيد الإجازات المقسم وجدول العطلة الفعلي ومتابعة الطلبات المقدمة.',
                'sort_order' => 150,
            ],
            [
                'code' => 'leaves.apply',
                'module' => 'leaves',
                'action' => 'create',
                'name_ar' => 'تقديم وإلغاء طلبات الإجازة',
                'description_ar' => 'إنشاء طلبات إجازة جديدة وسحب أو إلغاء الطلبات المعلقة.',
                'sort_order' => 151,
            ],
            [
                'code' => 'leaves.view_team',
                'module' => 'leaves',
                'action' => 'view',
                'name_ar' => 'عرض إجازات الفريق والتقويم',
                'description_ar' => 'الاطلاع على طلبات إجازات الفريق وتقويم الإجازات والعطلات الرسمية.',
                'sort_order' => 152,
            ],
            [
                'code' => 'leaves.approve',
                'module' => 'leaves',
                'action' => 'approve',
                'name_ar' => 'اعتماد ورفض طلبات الإجازات',
                'description_ar' => 'الموافقة أو الرفض على طلبات الإجازات وإلغاء الإجازات المعتمدة مع استرداد الرصيد.',
                'sort_order' => 153,
            ],
            [
                'code' => 'leaves.manage_balances',
                'module' => 'leaves',
                'action' => 'manage',
                'name_ar' => 'إدارة وتعديل أرصدة الإجازات',
                'description_ar' => 'تهيئة الأرصدة السنوية للموظفين وتنفيذ التسويات اليدوية ومراجعة سجل الحركات.',
                'sort_order' => 154,
            ],
            [
                'code' => 'leaves.manage_settings',
                'module' => 'leaves',
                'action' => 'manage',
                'name_ar' => 'إدارة إعدادات الإجازات والعطلات وجداول الدوام',
                'description_ar' => 'تخصيص أنواع الإجازات وقواعد الإشعار المسبق والعطلات الرسمية وعطلات الأقسام والموظفين.',
                'sort_order' => 155,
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
