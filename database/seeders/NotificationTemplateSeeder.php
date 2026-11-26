<?php

namespace Database\Seeders;

use App\Models\NotificationTemplate;
use Illuminate\Database\Seeder;

class NotificationTemplateSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $templates = [
            // ==========================================
            // 🗂️ المجموعة 1: خطط المحتوى (Content Plans)
            // ==========================================
            [
                'key' => 'plan_assigned',
                'group' => 'content_plans',
                'name_ar' => 'إسناد وتكليف بخطة جديدة',
                'description_ar' => 'يتم إرساله للموظف المسئول فور تعيينه أو تكليفه بخطة محتوى جديدة للعميل.',
                'channel' => 'both',
                'default_title' => 'إسناد خطة عمل جديدة 🆕',
                'default_body' => "-- *تنبيه من فريق العمل - نظام Octo Space*\n\nمرحباً {employee_name}،\nتم إسناد خطة جديدة لك لعميل (*{client_name}*).\n📌 *الخطة:* {plan_name}\nيرجى الدخول للنظام والبدء في الإنجاز.",
                'available_placeholders' => [
                    ['tag' => '{employee_name}', 'label' => 'اسم الموظف المسئول', 'example' => 'أحمد علي'],
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                    ['tag' => '{link}', 'label' => 'رابط الخطة في النظام', 'example' => 'https://.../plan-board/12'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 1,
            ],
            [
                'key' => 'plan_review_needed',
                'group' => 'content_plans',
                'name_ar' => 'طلب مراجعة داخلية للخطة',
                'description_ar' => 'يتم إرساله للمراجع الداخلي فور قيام الموظف بتسليم الخطة للمراجعة.',
                'channel' => 'both',
                'default_title' => 'خطة بانتظار المراجعة ⏳',
                'default_body' => "-- *تنبيه من فريق العمل - نظام Octo Space*\n\nمرحباً {reviewer_name}،\nقام {employee_name} بتسليم خطة العميل (*{client_name}*) للمراجعة الداخلية الآن.\n📌 *الخطة:* {plan_name}\nيرجى الدخول للنظام لإنهاء المراجعة.",
                'available_placeholders' => [
                    ['tag' => '{reviewer_name}', 'label' => 'اسم المراجع الداخلي', 'example' => 'سارة محمد'],
                    ['tag' => '{employee_name}', 'label' => 'اسم الموظف المسلم', 'example' => 'أحمد علي'],
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                    ['tag' => '{file_link}', 'label' => 'رابط ملف الخطة', 'example' => 'https://drive.google.com/...'],
                    ['tag' => '{notes}', 'label' => 'ملاحظات التسليم', 'example' => 'تم استكمال المنشورات بالكامل'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 2,
            ],
            [
                'key' => 'plan_rejected',
                'group' => 'content_plans',
                'name_ar' => 'رفض الخطة وطلب تعديل',
                'description_ar' => 'يتم إرساله للموظف المسئول عند رفض الخطة من المراجع أو المدير مع ملاحظات التعديل.',
                'channel' => 'both',
                'default_title' => 'تعديلات مطلوبة على الخطة ⚠️',
                'default_body' => "-- *تنبيه من فريق العمل - نظام Octo Space*\n\nمرحباً {employee_name}،\nتم رفض خطة العميل (*{client_name}*) وإعادتها للتعديل.\n📌 *الخطة:* {plan_name}\n📝 *سبب الرفض والملاحظات:* {rejection_notes}\nيرجى الدخول للنظام لقراءة الملاحظات وسرعة تعديلها.",
                'available_placeholders' => [
                    ['tag' => '{employee_name}', 'label' => 'اسم الموظف المسئول', 'example' => 'أحمد علي'],
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                    ['tag' => '{rejection_notes}', 'label' => 'ملاحظات وأسباب الرفض', 'example' => 'يرجى مراجعة نصوص المنشور 3 و 5'],
                    ['tag' => '{link}', 'label' => 'رابط الخطة', 'example' => 'https://.../plan-board/12'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 3,
            ],
            [
                'key' => 'plan_approved_internal',
                'group' => 'content_plans',
                'name_ar' => 'اعتماد الخطة داخلياً',
                'description_ar' => 'يتم إرساله للموظف المسئول فور اكتمال واعتماد المراجعة الداخلية وتجهيزها للتسليم للعميل.',
                'channel' => 'both',
                'default_title' => 'تم اعتماد الخطة داخلياً ✅',
                'default_body' => "-- *تنبيه من فريق العمل - نظام Octo Space*\n\nمرحباً {employee_name}،\nتمت الموافقة على خطة العميل (*{client_name}*) داخلياً بنجاح.\n📌 *الخطة:* {plan_name}\nالخطة جاهزة الآن للتسليم النهائي، يرجى المتابعة وتسليمها للعميل.",
                'available_placeholders' => [
                    ['tag' => '{employee_name}', 'label' => 'اسم الموظف المسئول', 'example' => 'أحمد علي'],
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                    ['tag' => '{file_link}', 'label' => 'رابط ملف الخطة المعتمد', 'example' => 'https://drive.google.com/...'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 4,
            ],
            [
                'key' => 'plan_delayed_alert',
                'group' => 'content_plans',
                'name_ar' => 'تنبيه بتأخير إنجاز/مراجعة الخطة',
                'description_ar' => 'يتم إرساله عبر الزر الذكي عند تأخر المسؤول أو المراجع عن الديدلاين المحدد.',
                'channel' => 'whatsapp',
                'default_title' => null,
                'default_body' => "-- *تنبيه آلي من نظام Octo Space*\n\nمرحباً {user_name}،\n⚠️ تنبيه بتأخير إنجاز/مراجعة خطة العميل (*{client_name}*) عن الموعد المحدد.\n📌 *الخطة:* {plan_name}\nيرجى سرعة الإنجاز لتجنب تعطيل العمل.",
                'available_placeholders' => [
                    ['tag' => '{user_name}', 'label' => 'اسم الموظف أو المراجع المتأخر', 'example' => 'أحمد علي'],
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 5,
            ],
            [
                'key' => 'client_review_done',
                'group' => 'content_plans',
                'name_ar' => 'إخطار العميل بانتهاء المراجعة الداخلية',
                'description_ar' => 'الرسالة الرسمية الموجهة لممثلي العميل أو جروبات العمل لإعلامهم بجاهزية الخطة لمراجعتهم.',
                'channel' => 'whatsapp',
                'default_title' => null,
                'default_body' => "-- *تنبيه من فريق العمل - نظام Octo Space*\n\nمرحباً {contact_name}،\nيسعدنا إبلاغكم بأنه قد تمت المراجعة الداخلية لخطة العمل (*{plan_name}*) بنجاح ✅.\n\nالخطة الآن جاهزة وبانتظار مراجعتكم الكريمة وملاحظاتكم للبدء في النشر أو التعديل حسب توجيهاتكم.\n🔗 *رابط الاطلاع على الخطة:* {file_link}\n📝 *ملاحظات مرفقة:* {notes}\n\nنسعد بملاحظاتكم وتواصلكم دائماً. 🙏",
                'available_placeholders' => [
                    ['tag' => '{contact_name}', 'label' => 'اسم مخاطبة العميل أو ممثله', 'example' => 'أستاذ محمد / فريق عمل شركة النور'],
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                    ['tag' => '{file_link}', 'label' => 'رابط الاطلاع على الخطة', 'example' => 'https://drive.google.com/...'],
                    ['tag' => '{notes}', 'label' => 'ملاحظات مرفقة بالخطة', 'example' => 'تم التركيز على العروض الأسبوعية'],
                ],
                'required_placeholders' => ['{plan_name}'],
                'sort_order' => 6,
            ],
            [
                'key' => 'client_plan_approved',
                'group' => 'content_plans',
                'name_ar' => 'إشعار اعتماد العميل للخطة',
                'description_ar' => 'إشعار داخلي يرسل للإدارة والموظف عند تسجيل موافقة واعتماد العميل للخطة.',
                'channel' => 'system',
                'default_title' => 'اعتماد العميل للخطة ✅',
                'default_body' => "تم اعتماد خطة العميل ({client_name}) بنجاح. أصبحت مرحلة التسليم النهائي متاحة الآن.",
                'available_placeholders' => [
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 7,
            ],
            [
                'key' => 'client_final_delivery',
                'group' => 'content_plans',
                'name_ar' => 'إبلاغ العميل بالتسليم النهائي المعتمد',
                'description_ar' => 'الرسالة النهائية الاحتفالية للعميل أو جروبات العمل برابط الخطة النهائي المعتمد بعد إتمام الملاحظات.',
                'channel' => 'whatsapp',
                'default_title' => null,
                'default_body' => "-- *تنبيه من فريق العمل - نظام Octo Space*\n\nمرحباً بكم فريق عمل (*{client_name}*)،\nيسعدنا إبلاغكم بأنه قد تم الاعتماد والتسليم النهائي لخطة العمل (*{plan_name}*) بنجاح 🎉✅.\n\n🔗 *رابط الاطلاع على الخطة المعتمدة:* {final_link}\n📝 *ملاحظات مرفقة:* {notes}\n\nجاهزون للبدء والتنفيذ ونسعد بتواصلكم دائماً. 🙏",
                'available_placeholders' => [
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                    ['tag' => '{final_link}', 'label' => 'رابط الخطة النهائي المعتمد', 'example' => 'https://drive.google.com/final/...'],
                    ['tag' => '{notes}', 'label' => 'ملاحظات مرفقة', 'example' => 'تم تطبيق كافة التعديلات المطلوبة'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 8,
            ],
            [
                'key' => 'manager_delivery',
                'group' => 'content_plans',
                'name_ar' => 'إبلاغ الإدارة بالتسليم النهائي للخطة',
                'description_ar' => 'يتم إرساله للمدير في نافذة نجاح التسليم لإحاطته علماً بانتهاء تسليم الخطة للعميل.',
                'channel' => 'both',
                'default_title' => 'تسليم نهائي مكتمل 🚀',
                'default_body' => "-- *تنبيه آلي من نظام Octo Space*\n\nمرحباً {manager_name}،\n✅ تم التسليم النهائي لخطة العميل (*{client_name}*) بنجاح.\n\n📌 *اسم الخطة:* {plan_name}\n🔗 *رابط التسليم النهائي:* {final_link}\n📝 *الملاحظات:* {notes}\n\nتم اعتماد الخطة وتسليمها للعميل بنجاح.",
                'available_placeholders' => [
                    ['tag' => '{manager_name}', 'label' => 'اسم المدير', 'example' => 'م/ عمرو'],
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                    ['tag' => '{final_link}', 'label' => 'رابط التسليم النهائي', 'example' => 'https://...'],
                    ['tag' => '{notes}', 'label' => 'الملاحظات', 'example' => 'تم التسليم والموافقة'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 9,
            ],
            [
                'key' => 'executors_start',
                'group' => 'content_plans',
                'name_ar' => 'إشارة البدء لفريق التنفيذ بعد التسليم',
                'description_ar' => 'يتم إرساله للمصممين والمنفذين للبدء في تجهيز ونشر المواد بعد تسليم الخطة.',
                'channel' => 'whatsapp',
                'default_title' => null,
                'default_body' => "-- *تنبيه من فريق العمل - نظام Octo Space*\n\nمرحباً {executor_name}،\nتم اعتماد وتسليم خطة العميل (*{client_name}*).\nيرجى البدء في مهام التنفيذ الخاصة بك.\n🔗 *رابط الخطة:* {final_link}",
                'available_placeholders' => [
                    ['tag' => '{executor_name}', 'label' => 'اسم المنفذ', 'example' => 'محمود مصمم'],
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة شهر ديسمبر 2026'],
                    ['tag' => '{final_link}', 'label' => 'رابط الخطة المعتمدة', 'example' => 'https://...'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 10,
            ],
            [
                'key' => 'plan_auto_renewal',
                'group' => 'content_plans',
                'name_ar' => 'تجديد واستنساخ خطة لشهر جديد',
                'description_ar' => 'إشعار نظام يتم إرساله للفريق المكلف عند استنساخ وتجديد خطة شهرية تلقائياً.',
                'channel' => 'system',
                'default_title' => 'بدء خطة شهر جديد 📅',
                'default_body' => "تم استنساخ وتجديد خطة العميل {client_name} لشهر جديد وتم تعيينك بها.",
                'available_placeholders' => [
                    ['tag' => '{client_name}', 'label' => 'اسم العميل', 'example' => 'شركة النور'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة الجديدة', 'example' => 'خطة شهر يناير 2027'],
                ],
                'required_placeholders' => ['{client_name}'],
                'sort_order' => 11,
            ],

            // ==========================================
            // 🎨 المجموعة 2: منشورات الخطط (Plan Posts)
            // ==========================================
            [
                'key' => 'post_execution_started',
                'group' => 'posts',
                'name_ar' => 'بدء وتكليف بتنفيذ المنشور',
                'description_ar' => 'يتم إرساله للمصمم عند بدء عداد وقت التنفيذ والتكليف بالمنشور.',
                'channel' => 'both',
                'default_title' => 'بدء تنفيذ المنشور 🎨',
                'default_body' => "🚀 *تكليف بمهمة جديدة*\nمرحباً {designer_name}،\nتم تكليفك بمنشور جديد وبدأ احتساب وقت التنفيذ.\n\n📌 *تفاصيل المنشور:*\n▪️ الخطة: {plan_name}\n▪️ النوع: {post_type}\n▪️ الموعد المخطط: {target_date}\n\nيرجى مراجعة لوحة العمل للبدء.",
                'available_placeholders' => [
                    ['tag' => '{designer_name}', 'label' => 'اسم المصمم/المنفذ', 'example' => 'خالد علي'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة النور'],
                    ['tag' => '{post_type}', 'label' => 'نوع المنشور', 'example' => 'تصميم بوست إنستغرام'],
                    ['tag' => '{target_date}', 'label' => 'الموعد المخطط للنشر', 'example' => '2026-12-05'],
                ],
                'required_placeholders' => ['{plan_name}'],
                'sort_order' => 12,
            ],
            [
                'key' => 'post_delivered',
                'group' => 'posts',
                'name_ar' => 'تسليم المنشور للمراجعة',
                'description_ar' => 'يتم إرساله للمراجعين عند قيام المصمم بتسليم روابط التصميم للمراجعة.',
                'channel' => 'both',
                'default_title' => 'تسليم منشور للمراجعة 📋',
                'default_body' => "✅ *طلب مراجعة منشور*\nمرحباً،\nقام المنفذ {designer_name} بتسليم المنشور وهو جاهز الآن لمراجعتك.\n\n📌 *تفاصيل المنشور:*\n▪️ الخطة: {plan_name}\n▪️ النوع: {post_type}\n▪️ الموعد المخطط: {target_date}\n\n*روابط التسليم:* {delivery_links}",
                'available_placeholders' => [
                    ['tag' => '{designer_name}', 'label' => 'اسم المصمم المسلم', 'example' => 'خالد علي'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة النور'],
                    ['tag' => '{post_type}', 'label' => 'نوع المنشور', 'example' => 'تصميم بوست إنستغرام'],
                    ['tag' => '{target_date}', 'label' => 'الموعد المخطط', 'example' => '2026-12-05'],
                    ['tag' => '{delivery_links}', 'label' => 'روابط التسليم المرفوعة', 'example' => 'https://drive.google.com/...'],
                ],
                'required_placeholders' => ['{plan_name}'],
                'sort_order' => 13,
            ],
            [
                'key' => 'post_rejected',
                'group' => 'posts',
                'name_ar' => 'رفض المنشور وإعادته للتعديل',
                'description_ar' => 'يتم إرساله للمصمم والمسؤول فور رفض المنشور ووجود ملاحظات فنية.',
                'channel' => 'both',
                'default_title' => 'رفض منشور وطلب تعديل ⚠️',
                'default_body' => "❌ *تنبيه رفض منشور*\nمرحباً،\nعذراً، تم رفض المنشور وإعادته لتصحيح الملاحظات.\n\n📌 *تفاصيل المنشور:*\n▪️ الخطة: {plan_name}\n▪️ النوع: {post_type}\n▪️ الموعد المخطط: {target_date}\n📝 *سبب الرفض:* {rejection_reason}\n\nيرجى الاطلاع على سجل الرفض في اللوحة للبدء في التعديل فوراً.",
                'available_placeholders' => [
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة النور'],
                    ['tag' => '{post_type}', 'label' => 'نوع المنشور', 'example' => 'ريلز إنستغرام'],
                    ['tag' => '{target_date}', 'label' => 'الموعد المخطط', 'example' => '2026-12-05'],
                    ['tag' => '{rejection_reason}', 'label' => 'سبب الرفض والملاحظات', 'example' => 'تعديل الألوان ومقاس الخط'],
                ],
                'required_placeholders' => ['{plan_name}'],
                'sort_order' => 14,
            ],
            [
                'key' => 'post_resubmitted',
                'group' => 'posts',
                'name_ar' => 'إعادة تسليم المنشور بعد التعديل',
                'description_ar' => 'يتم إرساله للمراجعين بعد قيام المصمم بتصحيح الملاحظات ورفع روابط جديدة.',
                'channel' => 'both',
                'default_title' => 'إعادة تسليم منشور 🔄',
                'default_body' => "🔄 *إعادة إرسال للمراجعة*\nمرحباً،\nقام المنفذ {designer_name} بتصحيح الملاحظات وإعادة إرسال المنشور لمراجعته من جديد.\n\n📌 *تفاصيل المنشور:*\n▪️ الخطة: {plan_name}\n▪️ النوع: {post_type}\n▪️ الموعد المخطط: {target_date}\n\n*روابط التسليم:* {delivery_links}",
                'available_placeholders' => [
                    ['tag' => '{designer_name}', 'label' => 'اسم المصمم', 'example' => 'خالد علي'],
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة النور'],
                    ['tag' => '{post_type}', 'label' => 'نوع المنشور', 'example' => 'ريلز إنستغرام'],
                    ['tag' => '{target_date}', 'label' => 'الموعد المخطط', 'example' => '2026-12-05'],
                    ['tag' => '{delivery_links}', 'label' => 'روابط التسليم المحدثة', 'example' => 'https://drive.google.com/...'],
                ],
                'required_placeholders' => ['{plan_name}'],
                'sort_order' => 15,
            ],
            [
                'key' => 'post_department_approved',
                'group' => 'posts',
                'name_ar' => 'الموافقة المبدئية للقسم على المنشور',
                'description_ar' => 'يتم إرساله للمصمم والمسؤول عند موافقة جميع المراجعين الداخليين وبانتظار اعتماد المدير.',
                'channel' => 'both',
                'default_title' => 'موافقة القسم على المنشور 👍',
                'default_body' => "🎉 *تمت الموافقة المبدئية*\nمرحباً،\nتمت الموافقة على المنشور من قبل جميع المراجعين (موافقة القسم). وهو الآن في انتظار الاعتماد النهائي من المدير.\n\n📌 *تفاصيل المنشور:*\n▪️ الخطة: {plan_name}\n▪️ النوع: {post_type}\n▪️ الموعد المخطط: {target_date}\n\nعمل رائع! 👏",
                'available_placeholders' => [
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة النور'],
                    ['tag' => '{post_type}', 'label' => 'نوع المنشور', 'example' => 'ريلز إنستغرام'],
                    ['tag' => '{target_date}', 'label' => 'الموعد المخطط', 'example' => '2026-12-05'],
                ],
                'required_placeholders' => ['{plan_name}'],
                'sort_order' => 16,
            ],
            [
                'key' => 'post_manager_approved',
                'group' => 'posts',
                'name_ar' => 'الاعتماد النهائي للمنشور',
                'description_ar' => 'يتم إرساله لفريق العمل عند اعتماد المنشور نهائياً من قِبل المدير وجاهزيته للنشر.',
                'channel' => 'both',
                'default_title' => 'اعتماد المنشور نهائياً 🌟',
                'default_body' => "🌟 *تم الاعتماد النهائي*\nمرحباً،\nتم اعتماد المنشور نهائياً من قبل المدير وهو جاهز للنشر أو الجدولة.\n\n📌 *تفاصيل المنشور:*\n▪️ الخطة: {plan_name}\n▪️ النوع: {post_type}\n▪️ الموعد المخطط: {target_date}\n\nتسلم إيديكم جميعاً! 🚀",
                'available_placeholders' => [
                    ['tag' => '{plan_name}', 'label' => 'اسم الخطة', 'example' => 'خطة النور'],
                    ['tag' => '{post_type}', 'label' => 'نوع المنشور', 'example' => 'ريلز إنستغرام'],
                    ['tag' => '{target_date}', 'label' => 'الموعد المخطط', 'example' => '2026-12-05'],
                ],
                'required_placeholders' => ['{plan_name}'],
                'sort_order' => 17,
            ],

            // ==========================================
            // ⚡ المجموعة 3: المهام السريعة (Quick Tasks)
            // ==========================================
            [
                'key' => 'quick_task_created',
                'group' => 'quick_tasks',
                'name_ar' => 'تكليف بمهمة سريعة جديدة',
                'description_ar' => 'يتم إرساله للموظف المكلف فور إنشاء وإسناد مهمة سريعة جديدة له.',
                'channel' => 'both',
                'default_title' => 'مهمة سريعة جديدة ⚡',
                'default_body' => "مرحباً {assignee_name} 👋،\nتم إسناد مهمة سريعة جديدة لك بعنوان: *{task_title}*.\n⏰ *الديدلاين:* {deadline}\nيرجى الدخول للنظام لمراجعتها.",
                'available_placeholders' => [
                    ['tag' => '{assignee_name}', 'label' => 'اسم الموظف المكلف', 'example' => 'يوسف إبراهيم'],
                    ['tag' => '{task_title}', 'label' => 'عنوان المهمة السريعة', 'example' => 'تعديل غلاف الفيديو لليوتيوب'],
                    ['tag' => '{deadline}', 'label' => 'موعد التسليم والديدلاين', 'example' => '24 نوفمبر الساعة 06:00 م'],
                    ['tag' => '{creator_name}', 'label' => 'اسم المشرف/المنشئ', 'example' => 'المدير العام'],
                ],
                'required_placeholders' => ['{task_title}'],
                'sort_order' => 18,
            ],
            [
                'key' => 'quick_task_submitted',
                'group' => 'quick_tasks',
                'name_ar' => 'تسليم مهمة سريعة للمراجعة',
                'description_ar' => 'يتم إرساله لمنشئ المهمة أو المشرف عند قيام الموظف بتسليم مخرجات المهمة.',
                'channel' => 'both',
                'default_title' => 'تسليم مهمة سريعة للمراجعة 🚀',
                'default_body' => "مرحباً {creator_name} 👋،\nقام {assignee_name} للتو بتسليم المهمة السريعة: *{task_title}* للمراجعة.\nيرجى الدخول للنظام لاعتمادها.",
                'available_placeholders' => [
                    ['tag' => '{creator_name}', 'label' => 'اسم المشرف أو المدير', 'example' => 'المدير العام'],
                    ['tag' => '{assignee_name}', 'label' => 'اسم الموظف المنفذ', 'example' => 'يوسف إبراهيم'],
                    ['tag' => '{task_title}', 'label' => 'عنوان المهمة السريعة', 'example' => 'تعديل غلاف الفيديو لليوتيوب'],
                ],
                'required_placeholders' => ['{task_title}'],
                'sort_order' => 19,
            ],
            [
                'key' => 'quick_task_approved',
                'group' => 'quick_tasks',
                'name_ar' => 'اعتماد المهمة السريعة',
                'description_ar' => 'يتم إرساله للموظف المنفذ عند اعتماد المهمة وتسلمها رسمياً من قِبل المشرف.',
                'channel' => 'both',
                'default_title' => 'اعتماد مهمة سريعة ✅',
                'default_body' => "عاش يا {assignee_name} 👏،\nتم اعتماد وتسلم المهمة السريعة: *{task_title}* بنجاح.\nشكراً لمجهودك!",
                'available_placeholders' => [
                    ['tag' => '{assignee_name}', 'label' => 'اسم الموظف المنفذ', 'example' => 'يوسف إبراهيم'],
                    ['tag' => '{task_title}', 'label' => 'عنوان المهمة السريعة', 'example' => 'تعديل غلاف الفيديو لليوتيوب'],
                ],
                'required_placeholders' => ['{task_title}'],
                'sort_order' => 20,
            ],
            [
                'key' => 'quick_task_rejected',
                'group' => 'quick_tasks',
                'name_ar' => 'رفض المهمة السريعة وطلب تعديل',
                'description_ar' => 'يتم إرساله للموظف المنفذ عند ترك ملاحظات ورفض تسليم المهمة السريعة.',
                'channel' => 'both',
                'default_title' => 'ملاحظات على المهمة السريعة ⚠️',
                'default_body' => "مرحباً {assignee_name} ⚠️،\nتم ترك ملاحظات ورفض المهمة السريعة: *{task_title}*.\nيرجى الدخول للنظام والاستماع للملاحظات للتعديل.",
                'available_placeholders' => [
                    ['tag' => '{assignee_name}', 'label' => 'اسم الموظف المنفذ', 'example' => 'يوسف إبراهيم'],
                    ['tag' => '{task_title}', 'label' => 'عنوان المهمة السريعة', 'example' => 'تعديل غلاف الفيديو لليوتيوب'],
                ],
                'required_placeholders' => ['{task_title}'],
                'sort_order' => 21,
            ],

            // ==========================================
            // 📌 المجموعة 4: مهام المشاريع (Project Tasks)
            // ==========================================
            [
                'key' => 'project_task_assigned',
                'group' => 'projects',
                'name_ar' => 'تكليف بمهمة مشروع جديدة',
                'description_ar' => 'يتم إرساله للموظف عبر واتساب فور تعيين مهمة جديدة له داخل مشروع معين.',
                'channel' => 'whatsapp',
                'default_title' => null,
                'default_body' => "مهمة جديدة مسندة إليك!\n\n📌 *العنوان:* {task_title}\n📁 *المشروع:* {project_name}\n⏰ *الاستحقاق:* {due_date}",
                'available_placeholders' => [
                    ['tag' => '{task_title}', 'label' => 'عنوان المهمة', 'example' => 'برمجة صفحة الهبوط'],
                    ['tag' => '{project_name}', 'label' => 'اسم المشروع', 'example' => 'تطوير منصة إلكترونية'],
                    ['tag' => '{due_date}', 'label' => 'تاريخ الاستحقاق', 'example' => '2026-12-01'],
                ],
                'required_placeholders' => ['{task_title}'],
                'sort_order' => 22,
            ],
            [
                'key' => 'project_task_updated',
                'group' => 'projects',
                'name_ar' => 'تحديث مهمة مشروع من الموظف',
                'description_ar' => 'يتم إرساله لمدير المشروع عند قيام الموظف بتحديث حالة أو تفاصيل المهمة المسندة له.',
                'channel' => 'whatsapp',
                'default_title' => null,
                'default_body' => "تم تحديث المهمة من الموظف\n\n📌 *المهمة:* {task_title}\n📁 *المشروع:* {project_name}\n📊 *الحالة:* {status}\n⏰ *الاستحقاق:* {due_date}",
                'available_placeholders' => [
                    ['tag' => '{task_title}', 'label' => 'عنوان المهمة', 'example' => 'برمجة صفحة الهبوط'],
                    ['tag' => '{project_name}', 'label' => 'اسم المشروع', 'example' => 'تطوير منصة إلكترونية'],
                    ['tag' => '{status}', 'label' => 'الحالة المحدثة', 'example' => 'قيد المراجعة'],
                    ['tag' => '{due_date}', 'label' => 'تاريخ الاستحقاق', 'example' => '2026-12-01'],
                ],
                'required_placeholders' => ['{task_title}'],
                'sort_order' => 23,
            ],

            // ==========================================
            // 💰 المجموعة 5: الرواتب والماليات (Finance & Payroll)
            // ==========================================
            [
                'key' => 'salary_payslip',
                'group' => 'finance',
                'name_ar' => 'سند صرف الراتب الشهري',
                'description_ar' => 'سند الصرف المالي المعتمد والمرسل للموظف عند صرف مستحقات راتبه الشهري عبر واتساب.',
                'channel' => 'whatsapp',
                'default_title' => null,
                'default_body' => "السلام عليكم ورحمة الله وبركاته، أستاذ {employee_name} 🌸\n\nنحيطكم علماً بأنه تم بنجاح صرف راتب شهر ({salary_month}) الخاص بكم في شركة أكتوميديا.\n\n📄 *تفاصيل سند الصرف المعتمد:*\n━━━━━━━━━━━━━━━━━━━━━\n• رقم السند: {transaction_number}\n• شهر الاستحقاق: {salary_month}\n• صافي المبلغ: {amount} {currency}\n• تفقيط المبلغ: {amount_in_words}\n• وسيلة الصرف: {payment_method} ({account_name})\n• تاريخ الصرف: {transaction_date}\n• حالة السند: معتمد ومقيد بالدفاتر المالية الرسمية ✅\n━━━━━━━━━━━━━━━━━━━━━\n\nمع تمنياتنا لكم بدوام التوفيق والنجاح 🌟\n— الإدارة المالية | OctoMedia Digital Agency",
                'available_placeholders' => [
                    ['tag' => '{employee_name}', 'label' => 'اسم الموظف', 'example' => 'محمود أحمد'],
                    ['tag' => '{salary_month}', 'label' => 'شهر الاستحقاق المالي', 'example' => 'نوفمبر 2026'],
                    ['tag' => '{amount}', 'label' => 'صافي المبلغ بالأرقام', 'example' => '12,500.00'],
                    ['tag' => '{currency}', 'label' => 'العملة', 'example' => 'EGP'],
                    ['tag' => '{amount_in_words}', 'label' => 'المبلغ بالحروف والتفقيط', 'example' => 'اثنا عشر ألفاً وخمسمائة جنيه فقط لا غير'],
                    ['tag' => '{transaction_number}', 'label' => 'رقم السند المالي', 'example' => 'TX-202611-0042'],
                    ['tag' => '{payment_method}', 'label' => 'طريقة الدفع/التحويل', 'example' => 'انستاباي / بنك'],
                    ['tag' => '{account_name}', 'label' => 'اسم الحساب المالي المخصوم منه', 'example' => 'البنك الأهلي التجاري'],
                    ['tag' => '{transaction_date}', 'label' => 'تاريخ تنفيذ الصرف', 'example' => '2026-11-24'],
                ],
                'required_placeholders' => ['{employee_name}', '{amount}'],
                'sort_order' => 24,
            ],

            // ==========================================
            // 🚨 المجموعة 6: التنبيهات الإدارية المجمعة (Manager Alerts)
            // ==========================================
            [
                'key' => 'overdue_summary_warning',
                'group' => 'manager_alerts',
                'name_ar' => 'تنبيه إجمالي المتأخرات للموظف',
                'description_ar' => 'رسالة تحذيرية يرسلها المدير من مركز القرارات لحصر متأخرات الموظف في المهام والمنشورات.',
                'channel' => 'whatsapp',
                'default_title' => null,
                'default_body' => "مرحباً {employee_name}،\n\nيرجى الانتباه، لديك أعمال متأخرة عن موعد التسليم في النظام:\n- مهام مشاريع: {tasks_count} متأخرة\n- منشورات خطط (كتنفيذ): {exec_posts_count} متأخرة\n- منشورات خطط (كمراجعة): {rev_posts_count} متأخرة\n\nيرجى سرعة الإنجاز والمتابعة. بالتوفيق!",
                'available_placeholders' => [
                    ['tag' => '{employee_name}', 'label' => 'اسم الموظف', 'example' => 'أحمد علي'],
                    ['tag' => '{tasks_count}', 'label' => 'عدد مهام المشاريع المتأخرة', 'example' => '3'],
                    ['tag' => '{exec_posts_count}', 'label' => 'عدد منشورات التنفيذ المتأخرة', 'example' => '2'],
                    ['tag' => '{rev_posts_count}', 'label' => 'عدد منشورات المراجعة المتأخرة', 'example' => '1'],
                ],
                'required_placeholders' => ['{employee_name}'],
                'sort_order' => 25,
            ],
        ];

        foreach ($templates as $t) {
            NotificationTemplate::updateOrCreate(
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

        $this->call(\App\Modules\Subscriptions\Database\Seeders\SubscriptionTemplateSeeder::class);
    }
}
