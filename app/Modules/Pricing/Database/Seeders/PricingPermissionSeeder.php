<?php

namespace App\Modules\Pricing\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class PricingPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            [
                'code' => 'pricing.view',
                'module' => 'pricing',
                'action' => 'view',
                'name_ar' => 'عرض كتالوج الخدمات والتسعير',
                'description_ar' => 'الاطلاع على خدمات الشركة وتفاصيلها النقطية وأسعارها المعتمدة.',
                'sort_order' => 140,
            ],
            [
                'code' => 'pricing.manage',
                'module' => 'pricing',
                'action' => 'manage',
                'name_ar' => 'إدارة خدمات وتصنيفات التسعير',
                'description_ar' => 'إضافة وتعديل وحذف تصنيفات وخدمات الشركة ونقاطها التفصيلية وأسعارها.',
                'sort_order' => 141,
            ],
            [
                'code' => 'pricing.bulk_adjust',
                'module' => 'pricing',
                'action' => 'manage',
                'name_ar' => 'تطبيق الزيادة والتعديل الجماعي للأسعار',
                'description_ar' => 'تنفيذ تعديلات سعرية جماعية بنسبة مئوية أو مبلغ ثابت على الخدمات مع سجل التدقيق.',
                'sort_order' => 142,
            ],
            [
                'code' => 'quotations.view',
                'module' => 'quotations',
                'action' => 'view',
                'name_ar' => 'عرض عروض الأسعار والفواتير',
                'description_ar' => 'استعراض مركز عروض الأسعار والفواتير الصادرة للعملاء.',
                'sort_order' => 143,
            ],
            [
                'code' => 'quotations.create',
                'module' => 'quotations',
                'action' => 'create',
                'name_ar' => 'إصدار عرض سعر أو فاتورة جديدة',
                'description_ar' => 'إنشاء عروض أسعار وفواتير للعملاء المسجلين أو الخارجيين واحتساب الخصم والضريبة.',
                'sort_order' => 144,
            ],
            [
                'code' => 'quotations.edit',
                'module' => 'quotations',
                'action' => 'edit',
                'name_ar' => 'تعديل عروض الأسعار والفواتير',
                'description_ar' => 'تعديل بنود وحالات عروض الأسعار والفواتير أو تحويل العرض إلى فاتورة.',
                'sort_order' => 145,
            ],
            [
                'code' => 'quotations.delete',
                'module' => 'quotations',
                'action' => 'delete',
                'name_ar' => 'حذف عرض سعر أو فاتورة',
                'description_ar' => 'حذف عروض الأسعار والفواتير غير المعتمدة (حذف ناعم).',
                'sort_order' => 146,
            ],
            [
                'code' => 'quotations.export',
                'module' => 'quotations',
                'action' => 'export',
                'name_ar' => 'طباعة وتصدير PDF لعروض الأسعار والفواتير',
                'description_ar' => 'معاينة وطباعة وتصدير عروض الأسعار والفواتير الرسمية بهوية الشركة بصيغة PDF.',
                'sort_order' => 147,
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
