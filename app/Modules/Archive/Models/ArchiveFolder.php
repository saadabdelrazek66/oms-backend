<?php

namespace App\Modules\Archive\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class ArchiveFolder extends Model
{
    protected $table = 'archive_folders';

    protected $fillable = [
        'parent_id',
        'name',
        'slug',
        'module_key',
        'is_system',
        'color',
        'icon',
        'description',
        'created_by',
    ];

    protected $casts = [
        'is_system' => 'boolean',
    ];

    public const SYSTEM_FOLDERS = [
        'projects' => [
            'name' => 'المشاريع',
            'slug' => 'projects',
            'color' => '#38bdf8',
            'icon' => '📁',
            'description' => 'الأرشيف التلقائي واليدوي للمشاريع المنتهية والمكتملة.',
        ],
        'content_plans' => [
            'name' => 'خطط المحتوى',
            'slug' => 'content_plans',
            'color' => '#34d399',
            'icon' => '🗓️',
            'description' => 'أرشيف خطط المحتوى المكتملة والمنتهية.',
        ],
        'plan_posts' => [
            'name' => 'جداول المنشورات',
            'slug' => 'plan_posts',
            'color' => '#a78bfa',
            'icon' => '📊',
            'description' => 'أرشيف المنشورات المنتهية والمؤرشفة من جداول الخطط.',
        ],
        'quick_tasks' => [
            'name' => 'المهام السريعة',
            'slug' => 'quick_tasks',
            'color' => '#fbbf24',
            'icon' => '⚡',
            'description' => 'أرشيف المهام السريعة المكتملة والمنتهية.',
        ],
        'clients' => [
            'name' => 'العملاء والشركات',
            'slug' => 'clients',
            'color' => '#06b6d4',
            'icon' => '🏢',
            'description' => 'أرشيف العملاء والشركات المتوقفة مع الحفاظ على تاريخ خططهم ومعاملاتهم المالية.',
        ],
        'client_credentials' => [
            'name' => 'خزنة العملاء',
            'slug' => 'client-credentials',
            'color' => '#10b981',
            'icon' => '🔐',
            'description' => 'أرشيف حسابات ومنصات خزنة العملاء بدون كشف كلمات المرور أو الأسرار.',
        ],
        'quotations' => [
            'name' => 'عروض الأسعار والفواتير',
            'slug' => 'quotations',
            'color' => '#f59e0b',
            'icon' => '📄',
            'description' => 'أرشيف عروض الأسعار المنتهية أو المرفوضة والفواتير المؤرشفة.',
        ],
        'pricing_services' => [
            'name' => 'خدمات التسعير',
            'slug' => 'pricing-services',
            'color' => '#ec4899',
            'icon' => '🏷️',
            'description' => 'أرشيف بنود وخدمات كتالوج التسعير المتوقفة أو المستبدلة.',
        ],
        'subscriptions' => [
            'name' => 'اشتراكات الشركة',
            'slug' => 'subscriptions',
            'color' => '#8b5cf6',
            'icon' => '💳',
            'description' => 'أرشيف اشتراكات الدومينات والاستضافة والأدوات الملغاة أو المنتهية.',
        ],
        'departments' => [
            'name' => 'إدارة الأقسام',
            'slug' => 'departments',
            'color' => '#6366f1',
            'icon' => '🏛️',
            'description' => 'أرشيف الأقسام التنظيمية المدمجة أو المتوقفة مع حفظ سجل مشاريعها.',
        ],
        'users' => [
            'name' => 'إدارة المستخدمين',
            'slug' => 'users',
            'color' => '#ef4444',
            'icon' => '👥',
            'description' => 'أرشيف الموظفين السابقين مع الحفاظ الكامل على سجل حضورهم ونقاطهم ورواتبهم.',
        ],
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderByDesc('is_system')->orderBy('name');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function externalItems(): HasMany
    {
        return $this->hasMany(ArchiveExternalItem::class, 'folder_id')->latest();
    }

    /**
     * ضمان وجود المجلدات الأساسية الأربعة للأقسام التشغيلية.
     */
    public static function ensureSystemFolders(): Collection
    {
        foreach (self::SYSTEM_FOLDERS as $moduleKey => $meta) {
            self::firstOrCreate(
                ['module_key' => $moduleKey, 'is_system' => true],
                [
                    'parent_id' => null,
                    'name' => $meta['name'],
                    'slug' => $meta['slug'],
                    'color' => $meta['color'],
                    'icon' => $meta['icon'],
                    'description' => $meta['description'],
                ]
            );
        }

        return self::where('is_system', true)->whereNull('parent_id')->get()->keyBy('module_key');
    }

    /**
     * بناء مسار التنقل (Breadcrumbs) من الجذر حتى المجلد الحالي.
     */
    public function getBreadcrumbs(): array
    {
        $trail = [];
        $current = $this;
        $visited = [];

        while ($current && !in_array($current->id, $visited, true)) {
            $visited[] = $current->id;
            array_unshift($trail, [
                'id' => $current->id,
                'name' => $current->name,
                'icon' => $current->icon,
                'module_key' => $current->module_key,
                'is_system' => (bool) $current->is_system,
            ]);
            $current = $current->parent;
        }

        return $trail;
    }
}
