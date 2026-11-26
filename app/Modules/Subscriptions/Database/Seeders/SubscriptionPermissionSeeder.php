<?php

namespace App\Modules\Subscriptions\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class SubscriptionPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            [
                'code' => 'subscriptions.view',
                'module' => 'subscriptions',
                'action' => 'view',
                'name_ar' => 'عرض اشتراكات الشركة',
                'description_ar' => 'الاطلاع على لوحة اشتراكات الشركة ومواعيد الانتهاء وسجلات التنبيهات',
                'sort_order' => 120,
            ],
            [
                'code' => 'subscriptions.create',
                'module' => 'subscriptions',
                'action' => 'create',
                'name_ar' => 'إضافة اشتراك جديد',
                'description_ar' => 'إضافة اشتراك أو دومين أو استضافة جديدة وضبط تنبيهاتها',
                'sort_order' => 121,
            ],
            [
                'code' => 'subscriptions.edit',
                'module' => 'subscriptions',
                'action' => 'edit',
                'name_ar' => 'تعديل الاشتراكات',
                'description_ar' => 'تعديل تفاصيل الاشتراك، مواعيد التذكير، القنوات، والمستلمين',
                'sort_order' => 122,
            ],
            [
                'code' => 'subscriptions.renew',
                'module' => 'subscriptions',
                'action' => 'manage',
                'name_ar' => 'تجديد الاشتراكات',
                'description_ar' => 'تسجيل تجديد الاشتراك وتحديث تاريخ الانتهاء القادم وسجل المدفوعات',
                'sort_order' => 123,
            ],
            [
                'code' => 'subscriptions.test_alert',
                'module' => 'subscriptions',
                'action' => 'manage',
                'name_ar' => 'إرسال تنبيه تجريبي للاشتراكات',
                'description_ar' => 'إطلاق فحص وتنبيه تجريبي عبر البريد والمتصفح والنظام',
                'sort_order' => 124,
            ],
            [
                'code' => 'subscriptions.delete',
                'module' => 'subscriptions',
                'action' => 'delete',
                'name_ar' => 'حذف اشتراك',
                'description_ar' => 'حذف سجل اشتراك من النظام (حذف ناعم)',
                'sort_order' => 125,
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
