<?php

namespace App\Services;

use App\Models\NotificationTemplate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class NotificationTemplateService
{
    const CACHE_TTL_SECONDS = 86400; // 24 hours

    protected TemplateSyntaxValidator $validator;

    public function __construct(TemplateSyntaxValidator $validator)
    {
        $this->validator = $validator;
    }

    /**
     * استرجاع قالب محدد بناءً على المفتاح مع التخزين المؤقت وحماية استرجاع الكائنات
     */
    public function getTemplate(string $key): ?NotificationTemplate
    {
        $cacheKey = "notification_template_{$key}";
        $cached = Cache::get($cacheKey);

        if ($cached instanceof NotificationTemplate) {
            return $cached;
        }

        Cache::forget($cacheKey);
        $fresh = NotificationTemplate::where('key', $key)->first();
        if ($fresh) {
            Cache::put($cacheKey, $fresh, self::CACHE_TTL_SECONDS);
        }

        return $fresh;
    }

    /**
     * فحص ما إذا كان القالب مفعلاً أم معطلاً
     */
    public function isEnabled(string $key): bool
    {
        $template = $this->getTemplate($key);
        return $template ? (bool)$template->is_enabled : true;
    }

    /**
     * استرجاع جميع القوالب مع الكاش والحماية من التعتيم
     */
    public function getAll(): \Illuminate\Database\Eloquent\Collection
    {
        $cached = Cache::get('notification_templates_all');
        if ($cached instanceof \Illuminate\Database\Eloquent\Collection) {
            return $cached;
        }

        Cache::forget('notification_templates_all');
        $fresh = NotificationTemplate::orderBy('group')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        Cache::put('notification_templates_all', $fresh, self::CACHE_TTL_SECONDS);
        return $fresh;
    }

    /**
     * تعريف مجموعات القوالب وتفاصيلها التوضيحية
     */
    public static function getGroupMeta(): array
    {
        return [
            'content_plans' => [
                'key' => 'content_plans',
                'label' => 'خطط المحتوى والعملاء',
                'icon' => '📝',
                'description' => 'تنبيهات تكليف الخطط، المراجعات الداخلية، طلبات موافقة العميل والتسليم النهائي',
            ],
            'posts' => [
                'key' => 'posts',
                'label' => 'شيت وبوستات الخطة',
                'icon' => '🎨',
                'description' => 'تنبيهات بدء تنفيذ التصاميم، التسليم، المراجعة الفنية، والاعتماد أو الرفض',
            ],
            'quick_tasks' => [
                'key' => 'quick_tasks',
                'label' => 'المهام السريعة',
                'icon' => '⚡',
                'description' => 'إشعارات إنشاء المهام الطارئة، تسليم الموظف، اعتماد المدير أو إرجاع الملاحظات',
            ],
            'projects' => [
                'key' => 'projects',
                'label' => 'المشاريع والمهام العامة',
                'icon' => '📁',
                'description' => 'تنبيهات إسناد مهام المشاريع العامة وتحديث المواعيد النهائية',
            ],
            'finance' => [
                'key' => 'finance',
                'label' => 'المالية والرواتب',
                'icon' => '💰',
                'description' => 'إشعارات إرسال كشوفات المرتبات وتفاصيل المستحقات الشهرية للموظفين',
            ],
            'manager_alerts' => [
                'key' => 'manager_alerts',
                'label' => 'تنبيهات الإدارة والرقابة',
                'icon' => '🛡️',
                'description' => 'ملخصات التأخير اليومية والتحذيرات الرقابية الخاصة بالمدير',
            ],
            'subscriptions' => [
                'key' => 'subscriptions',
                'label' => 'الاشتراكات والتجديدات',
                'icon' => '💳',
                'description' => 'تنبيهات اقتراب انتهاء الدومينات والاستضافة والاشتراكات قبل توقف الخدمة',
            ],
        ];
    }

    /**
     * تجميع القوالب حسب التصنيف مع الإحصائيات لصفحة الإعدادات
     */
    public function getAllGrouped(): array
    {
        $all = $this->getAll();
        $groupMeta = self::getGroupMeta();
        $result = [];

        foreach ($all->groupBy('group') as $groupKey => $templates) {
            $meta = $groupMeta[$groupKey] ?? [
                'key' => $groupKey,
                'label' => ucfirst($groupKey),
                'icon' => '🔔',
                'description' => '',
            ];

            $result[] = [
                'group' => $groupKey,
                'label' => $meta['label'],
                'icon' => $meta['icon'],
                'description' => $meta['description'],
                'templates_count' => $templates->count(),
                'enabled_count' => $templates->where('is_enabled', true)->count(),
                'templates' => $templates->values(),
            ];
        }

        return $result;
    }

    /**
     * معالجة وبناء نص الرسالة ديناميكياً مع استبدال المتغيرات والتذييل
     *
     * @param string $key مفتاح القالب الفريد
     * @param array $data مصفوفة القيم المستبدلة للمتغيرات ['client_name' => 'شركة الأفق', ...]
     * @param bool $withFooter تضمين تذييل الواتساب في حال تفعيله من الإعدادات العامة
     * @return string|null النص النهائي المعالج، أو null إذا كان القالب معطلاً
     */
    public function render(string $key, array $data = [], bool $withFooter = true): ?string
    {
        $template = $this->getTemplate($key);

        if (!$template) {
            Log::warning("Notification template [{$key}] not found.");
            return null;
        }

        if (!$template->is_enabled) {
            return null;
        }

        try {
            $rawBody = $template->effective_body;
            $mergedData = $this->withTimeDefaults($data);

            // استبدال المتغيرات بصيغة {placeholder_key}
            $rendered = preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function ($matches) use ($mergedData) {
                $placeholderKey = $matches[1];
                return array_key_exists($placeholderKey, $mergedData) ? (string)$mergedData[$placeholderKey] : '';
            }, $rawBody);

            // تنظيف الأسطر الفارغة الزائدة عند اختفاء متغيرات اختيارية مثل {shift_note}
            $rendered = preg_replace("/\n{3,}/", "\n\n", (string)$rendered);

            // إضافة تذييل واتساب الموحد إذا تم طلبه وكان مفعل في إعدادات النظام
            if ($withFooter) {
                $footerEnabled = SettingService::get('whatsapp_custom_footer_enabled', false);
                $footerText = SettingService::get('whatsapp_custom_footer', '');

                if ($footerEnabled && !empty(trim($footerText))) {
                    $rendered = rtrim($rendered) . "\n\n" . trim($footerText);
                }
            }

            return trim($rendered);

        } catch (\Throwable $e) {
            Log::error("Failed to render notification template [{$key}]: " . $e->getMessage(), [
                'exception' => $e,
                'data' => $data
            ]);

            // خط أمان بديل: استخدام القالب الافتراضي لتجنب توقف المنظومة
            return $this->renderFallback($template, $data, $withFooter);
        }
    }

    /**
     * معالجة عنوان الإشعار الداخلي (إن وجد)
     */
    public function renderTitle(string $key, array $data = []): ?string
    {
        $template = $this->getTemplate($key);
        if (!$template || !$template->is_enabled) {
            return null;
        }

        $rawTitle = $template->effective_title;
        if (empty($rawTitle)) {
            return null;
        }

        $mergedData = $this->withTimeDefaults($data);

        return trim(preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function ($matches) use ($mergedData) {
            $placeholderKey = $matches[1];
            return array_key_exists($placeholderKey, $mergedData) ? (string)$mergedData[$placeholderKey] : '';
        }, $rawTitle));
    }

    /**
     * بديل آمن وسريع في حالات الطوارئ
     */
    protected function renderFallback(NotificationTemplate $template, array $data, bool $withFooter): string
    {
        $raw = $template->default_body ?? '';
        $mergedData = $this->withTimeDefaults($data);
        $rendered = preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function ($matches) use ($mergedData) {
            $k = $matches[1];
            return array_key_exists($k, $mergedData) ? (string)$mergedData[$k] : '';
        }, $raw);
        $rendered = preg_replace("/\n{3,}/", "\n\n", (string)$rendered);

        if ($withFooter) {
            $footerEnabled = SettingService::get('whatsapp_custom_footer_enabled', false);
            $footerText = SettingService::get('whatsapp_custom_footer', '');
            if ($footerEnabled && !empty(trim($footerText))) {
                $rendered .= "\n\n" . trim($footerText);
            }
        }

        return trim($rendered);
    }

    private function withTimeDefaults(array $data): array
    {
        if (!array_key_exists('sent_at', $data)) {
            $data['sent_at'] = NotificationDeadlineFormatter::formatClockLabel(now());
        }
        return $data;
    }

    /**
     * تجهيز معاينة فورية حية للقالب في صفحة الإعدادات
     */
    public function preview(string $key, ?string $customBody = null, ?string $customTitle = null, array $customData = []): array
    {
        $template = NotificationTemplate::where('key', $key)->firstOrFail();

        $bodyToTest = $customBody !== null ? $customBody : $template->effective_body;
        $titleToTest = $customTitle !== null ? $customTitle : $template->effective_title;

        // التحقق من صحة البناء عبر محرك الفاليديشن
        $validation = $this->validator->validate($template, $bodyToTest, $titleToTest);

        // تجهيز بيانات افتراضية للمعاينة من الأمثلة التوضيحية
        $mockData = [];
        $placeholders = $template->available_placeholders ?? [];
        foreach ($placeholders as $item) {
            $rawTag = is_array($item) ? ($item['key'] ?? $item['tag'] ?? '') : $item;
            $cleanKey = trim((string)$rawTag, "{} \t\n\r\0\x0B");
            if ($cleanKey !== '') {
                $mockData[$cleanKey] = (is_array($item) && isset($item['example']))
                    ? $item['example']
                    : '[' . (is_array($item) ? ($item['label'] ?? $cleanKey) : $cleanKey) . ']';
            }
        }

        $mergedData = array_merge($mockData, $customData);

        // استبدال المتغيرات في نص المعاينة
        $previewBody = preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function ($matches) use ($mergedData) {
            $k = $matches[1];
            return array_key_exists($k, $mergedData) ? (string)$mergedData[$k] : '{' . $k . '}';
        }, $bodyToTest);

        $previewTitle = null;
        if ($titleToTest !== null) {
            $previewTitle = preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', function ($matches) use ($mergedData) {
                $k = $matches[1];
                return array_key_exists($k, $mergedData) ? (string)$mergedData[$k] : '{' . $k . '}';
            }, $titleToTest);
        }

        // إضافة التذييل في المعاينة لتطابق الواقع
        $footerEnabled = SettingService::get('whatsapp_custom_footer_enabled', false);
        $footerText = SettingService::get('whatsapp_custom_footer', '');
        if ($footerEnabled && !empty(trim($footerText))) {
            $previewBody = rtrim($previewBody) . "\n\n" . trim($footerText);
        }

        return [
            'is_valid' => $validation['is_valid'],
            'errors' => $validation['errors'],
            'warnings' => $validation['warnings'],
            'detected_placeholders' => $validation['detected_placeholders'],
            'missing_required' => $validation['missing_required'],
            'preview_title' => $previewTitle,
            'preview_body' => $previewBody,
            'sample_data' => $mergedData,
        ];
    }

    /**
     * تحديث قالب مع الفحص الأمني وفحص القواعد
     */
    public function update(string $key, array $attributes): NotificationTemplate
    {
        $template = NotificationTemplate::where('key', $key)->firstOrFail();

        $body = array_key_exists('template_body', $attributes) ? $attributes['template_body'] : $template->effective_body;
        $title = array_key_exists('title_template', $attributes) ? $attributes['title_template'] : $template->effective_title;

        // فحص الصياغة والتأكد من عدم وجود أخطاء تكسر الرسالة
        if (!empty($body)) {
            $validation = $this->validator->validate($template, $body, $title);
            if (!$validation['is_valid']) {
                throw ValidationException::withMessages([
                    'template_body' => $validation['errors']
                ]);
            }
        }

        if (array_key_exists('template_body', $attributes)) {
            $template->template_body = $attributes['template_body'];
        }

        if (array_key_exists('title_template', $attributes)) {
            $template->title_template = $attributes['title_template'];
        }

        if (array_key_exists('is_enabled', $attributes)) {
            $template->is_enabled = (bool)$attributes['is_enabled'];
        }

        $template->save();
        $this->clearCache($key);

        return $template->fresh();
    }

    /**
     * استعادة القالب الافتراضي المصنعي
     */
    public function reset(string $key): NotificationTemplate
    {
        $template = NotificationTemplate::where('key', $key)->firstOrFail();
        $template->resetToDefault();
        $this->clearCache($key);

        return $template->fresh();
    }

    /**
     * مسح الكاش للقالب
     */
    public function clearCache(?string $key = null): void
    {
        if ($key) {
            Cache::forget("notification_template_{$key}");
        }
        Cache::forget('notification_templates_all');
    }
}
