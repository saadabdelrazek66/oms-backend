<?php

namespace App\Modules\Subscriptions\Database\Seeders;

use App\Models\NotificationTemplate;
use Illuminate\Database\Seeder;

class SubscriptionTemplateSeeder extends Seeder
{
    /**
     * Safely seed default subscription reminder templates without overwriting existing customizations.
     */
    public function run(): void
    {
        $placeholders = [
            ['tag' => '{subscription_name}', 'label' => 'اسم الاشتراك', 'example' => 'Domain octomedia.com'],
            ['tag' => '{provider_name}', 'label' => 'المزود', 'example' => 'Cloudflare'],
            ['tag' => '{domain}', 'label' => 'النطاق أو المعرف', 'example' => 'octomedia.com'],
            ['tag' => '{amount}', 'label' => 'التكلفة', 'example' => '15.99'],
            ['tag' => '{currency}', 'label' => 'العملة', 'example' => 'USD'],
            ['tag' => '{expiry_date}', 'label' => 'تاريخ الانتهاء', 'example' => '2026-12-15'],
            ['tag' => '{remaining_text}', 'label' => 'المدة المتبقية', 'example' => 'متبقي 7 أيام'],
            ['tag' => '{urgency_label}', 'label' => 'مستوى الاستعجال', 'example' => 'حرج - تجديد عاجل'],
            ['tag' => '{link}', 'label' => 'رابط الاشتراك بالنظام', 'example' => 'https://.../subscriptions'],
        ];

        $templates = [
            [
                'key' => 'subscription_expiry_warning',
                'group' => 'subscriptions',
                'name_ar' => 'تذكير مبكر باقتراب تجديد الاشتراك',
                'description_ar' => 'يُرسل قبل موعد انتهاء الاشتراك في المراحل المبكرة (مثل قبل 30 أو 14 يوماً).',
                'channel' => 'system',
                'default_title' => '⏰ تذكير تجديد: {subscription_name} ({remaining_text})',
                'default_body' => "يرجى التخطيط لتجديد اشتراك {subscription_name} ({domain}) لدى {provider_name}.\nموعد الانتهاء القادم: {expiry_date} ({remaining_text}).\nالتكلفة المتوقعة: {amount} {currency}.",
                'available_placeholders' => $placeholders,
                'required_placeholders' => ['{subscription_name}', '{expiry_date}'],
                'sort_order' => 1,
            ],
            [
                'key' => 'subscription_expiry_critical',
                'group' => 'subscriptions',
                'name_ar' => 'تنبيه عاجل: اشتراك على وشك الانتهاء',
                'description_ar' => 'يُرسل عند بقاء 7 أيام أو أقل على انتهاء الاشتراك لتفادي توقف الخدمة.',
                'channel' => 'system',
                'default_title' => '⚠️ تنبيه عاجل: {subscription_name} ({remaining_text})',
                'default_body' => "تنبيه عاجل بخصوص اشتراك {subscription_name} ({domain}) لدى {provider_name}!\nلم يتبقَ سوى القليل: {remaining_text} (تاريخ الانتهاء: {expiry_date}).\nالتكلفة: {amount} {currency}. يرجى سرعة التجديد لتفادي انقطاع الخدمة.",
                'available_placeholders' => $placeholders,
                'required_placeholders' => ['{subscription_name}', '{expiry_date}'],
                'sort_order' => 2,
            ],
            [
                'key' => 'subscription_expired_overdue',
                'group' => 'subscriptions',
                'name_ar' => 'تحذير فوري: انتهاء صلاحية الاشتراك',
                'description_ar' => 'يُرسل عند انتهاء تاريخ الاشتراك ودخوله في فترة السماح لتجنب إلغاء الخدمة نهائياً.',
                'channel' => 'system',
                'default_title' => '🚨 اشتراك منتهي: {subscription_name} ({remaining_text})',
                'default_body' => "تحذير حرج! انتهى موعد تجديد اشتراك {subscription_name} ({domain}) لدى {provider_name} ({remaining_text}).\nتاريخ الانتهاء كان: {expiry_date}. يرجى اتخاذ إجراء فوري قبل توقف الخدمة أو فقدان النطاق.",
                'available_placeholders' => $placeholders,
                'required_placeholders' => ['{subscription_name}', '{expiry_date}'],
                'sort_order' => 3,
            ],
        ];

        foreach ($templates as $t) {
            NotificationTemplate::firstOrCreate(
                ['key' => $t['key']],
                [
                    'group' => $t['group'],
                    'name_ar' => $t['name_ar'],
                    'description_ar' => $t['description_ar'],
                    'channel' => $t['channel'],
                    'title_template' => $t['default_title'],
                    'default_title' => $t['default_title'],
                    'template_body' => $t['default_body'],
                    'default_body' => $t['default_body'],
                    'available_placeholders' => $t['available_placeholders'],
                    'required_placeholders' => $t['required_placeholders'],
                    'is_enabled' => true,
                    'sort_order' => $t['sort_order'],
                ]
            );
        }
    }
}
