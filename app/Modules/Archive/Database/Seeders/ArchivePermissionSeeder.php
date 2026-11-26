<?php

namespace App\Modules\Archive\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;

class ArchivePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            [
                'code' => 'archive.view',
                'module' => 'archive',
                'action' => 'view',
                'name_ar' => 'تصفح الأرشيف المركزي',
                'description_ar' => 'الاطلاع على مجلدات الأرشيف والملفات والعناصر المؤرشفة عبر واجهة Archive Drive.',
                'sort_order' => 130,
            ],
            [
                'code' => 'archive.manage',
                'module' => 'archive',
                'action' => 'manage',
                'name_ar' => 'إدارة الأرشفة والاستعادة',
                'description_ar' => 'أرشفة المشاريع وخطط المحتوى والمنشورات والمهام السريعة يدوياً، واستعادتها أو نقلها بين مجلدات الأرشيف.',
                'sort_order' => 131,
            ],
            [
                'code' => 'archive.vault',
                'module' => 'archive',
                'action' => 'manage',
                'name_ar' => 'إدارة خزنة المدير والمجلدات الخاصة',
                'description_ar' => 'إنشاء وإعادة تسمية وحذف المجلدات المخصصة، ورفع الملفات أو الروابط أو الملاحظات الخارجية داخل الأرشيف.',
                'sort_order' => 132,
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
