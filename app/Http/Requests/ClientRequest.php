<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use App\Enums\DriveLinkType;
use Illuminate\Validation\Rule;

class ClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('sales_rep_id') && empty($this->sales_rep_id)) {
            $this->merge(['sales_rep_id' => null]);
        }
        if ($this->has('custom_commission_rate') && $this->custom_commission_rate === '') {
            $this->merge(['custom_commission_rate' => null]);
        }

        // تلقائياً إضافة https:// لروابط الجروبات في حال نسيانها
        if ($this->has('group_links') && is_array($this->group_links)) {
            $groupLinks = $this->group_links;
            foreach ($groupLinks as &$grp) {
                if (isset($grp['url']) && is_string($grp['url'])) {
                    $url = trim($grp['url']);
                    if ($url !== '' && !preg_match('#^https?://#i', $url)) {
                        $url = 'https://' . $url;
                    }
                    $grp['url'] = $url;
                }
            }
            $this->merge(['group_links' => $groupLinks]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|min:3|max:100',

            // إضافة قاعدة التحقق الخاصة باللوجو هنا
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,webp,svg|max:2048', // حد أقصى 2 ميجا بايت

            // الهواتف (مصفوفة كائنات: الرقم + الواتساب)
            'phones' => 'nullable|array|max:10',
            'phones.*.number' => ['required_with:phones', 'string', 'regex:/^\+?[0-9]+$/', 'min:10', 'max:15'],
            'phones.*.has_whatsapp' => 'nullable|boolean',

            // الإيميلات (مصفوفة نصوص)
            'emails' => 'nullable|array|max:10',
            'emails.*' => 'required_with:emails|email:rfc,dns|max:255',

            // الحسابات البنكية والمالية
            'bank_name' => 'nullable|string|max:150',
            'bank_branch' => 'nullable|string|max:150',
            'bank_account' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9]+$/', 'min:10', 'max:34'],

            // مسؤول المبيعات والعمولة
            'sales_rep_id' => 'nullable|exists:users,id',
            'custom_commission_rate' => 'nullable|numeric|min:0|max:1000000',

            // روابط الدرايف
            'drive_links' => 'nullable|array',
            'drive_links.*.id' => 'nullable|exists:client_drive_links,id',
            'drive_links.*.title' => [
                'required_with:drive_links',
                Rule::in(DriveLinkType::values())
            ],
            'drive_links.*.url' => 'required_with:drive_links|url|max:1000',

            'instapay' => ['nullable', 'string', 'regex:/^[a-zA-Z0-9_\.\-]+$/', 'max:50'],
            'wallet' => ['nullable', 'string', 'regex:/^\+?[0-9]+$/', 'min:10', 'max:15'],

            // السوشيال ميديا (مصفوفة كائنات: المنصة + الرابط)
            'social_links' => 'nullable|array|max:15',
            'social_links.*.platform' => 'required_with:social_links|string|max:100',
            'social_links.*.url' => 'required_with:social_links|url|max:500',

            // روابط جروبات العميل (واتساب، تليجرام، ديسكورد، إلخ) مع فاليديشن صارم لكل منصة
            'group_links' => 'nullable|array|max:20',
            'group_links.*.platform' => ['required_with:group_links', 'string', 'in:whatsapp,telegram,facebook,discord,slack,teams,other'],
            'group_links.*.title' => 'nullable|string|max:150',
            'group_links.*.url' => [
                'required_with:group_links',
                'string',
                'max:1000',
                function ($attribute, $value, $fail) {
                    if (!is_string($value) || trim($value) === '') {
                        return;
                    }

                    // استخراج مؤشر العنصر في المصفوفة (group_links.0.url)
                    preg_match('/group_links\.(\d+)\.url/', $attribute, $matches);
                    $index = $matches[1] ?? null;
                    $platform = $index !== null ? $this->input("group_links.{$index}.platform") : null;

                    $error = $this->validateGroupLinkUrl($platform, trim($value));
                    if ($error) {
                        $fail($error);
                    }
                },
            ],

            // جهات الاتصال (موجودة في ملفك الأصلي)
            'contacts' => 'nullable|array|max:10',
            'contacts.*.contact_name' => 'required_with:contacts|string|min:2|max:100',
            'contacts.*.contact_method' => 'required_with:contacts|string|in:phone,email,whatsapp,linkedin,other',
            'contacts.*.contact_details' => 'required_with:contacts|string|max:255',
        ];
    }

    /**
     * التحقق الصارم من أن الرابط يمثل رابط جروب/مجموعة حقيقية للمنصة المحددة
     */
    protected function validateGroupLinkUrl(?string $platform, string $url): ?string
    {
        // 1. التحقق الأساسي من صحة الرابط
        if (!filter_var($url, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $url)) {
            return 'رابط الجروب غير صالح (تأكد من كتابة رابط يبدأ بـ https://).';
        }

        switch ($platform) {
            case 'whatsapp':
                // التحقق من روابط محادثات الأرقام الشخصية الشائعة
                if (preg_match('#(wa\.me|api\.whatsapp\.com/send|web\.whatsapp\.com/send)#i', $url)) {
                    return 'هذا الرابط خاص بمحادثة رقم شخصي (wa.me) وليس رابط دعوة لجروب واتساب. يجب أن يبدأ الرابط بـ https://chat.whatsapp.com/';
                }
                // رابط جروب واتساب يجب أن يكون chat.whatsapp.com مع كود الدعوة (10 أحرف على الأقل)
                if (!preg_match('#^https?://chat\.whatsapp\.com/(invite/)?[A-Za-z0-9_-]{10,}/?(\?.*)?$#i', $url)) {
                    return 'رابط جروب واتساب غير صالح. يجب أن يكون رابط دعوة لمجموعة ويبدأ بـ https://chat.whatsapp.com/ (مثال: https://chat.whatsapp.com/AbCdEf123456)';
                }
                break;

            case 'telegram':
                // رابط دعوة خاص (+ أو joinchat) أو رابط قناة/جروب عام بمعرف صالح (4 أحرف فأكثر)
                if (!preg_match('#^https?://(www\.)?(t\.me|telegram\.me|telegram\.dog)/(\+[a-zA-Z0-9_-]{6,}|joinchat/[a-zA-Z0-9_-]{6,}|[a-zA-Z0-9_]{4,})/?(\?.*)?$#i', $url)) {
                    return 'رابط جروب تليجرام غير صالح. يجب أن يكون رابط مجموعة أو قناة ويبدأ بـ https://t.me/ أو https://t.me/+ أو https://t.me/joinchat/';
                }
                break;

            case 'facebook':
                // يجب أن يكون رابط مجموعة (Group) وليس بروفايل أو صفحة أو فيديو
                if (!preg_match('#^https?://(www\.|m\.)?(facebook\.com|fb\.com)/groups/[a-zA-Z0-9\._\-]{2,}/?(\?.*)?$#i', $url)) {
                    return 'رابط جروب فيسبوك غير صالح. يجب أن يكون رابط مجموعة ويبدأ بـ https://facebook.com/groups/ وليس صفحة شخصية أو رابط فيديو.';
                }
                break;

            case 'discord':
                // سيرفر أو دعوة ديسكورد: discord.gg أو discord.com/invite
                if (!preg_match('#^https?://((www\.)?discord\.gg/[a-zA-Z0-9_-]{2,}|(www\.)?(discord\.com|discordapp\.com)/invite/[a-zA-Z0-9_-]{2,}|(www\.)?(discord\.me|discord\.io)/[a-zA-Z0-9_-]{2,})/?(\?.*)?$#i', $url)) {
                    return 'رابط سيرفر ديسكورد غير صالح. يجب أن يكون رابط دعوة ويبدأ بـ https://discord.gg/ أو https://discord.com/invite/';
                }
                break;

            case 'slack':
                // مساحة عمل سلاك أو رابط دعوة مشتركة
                if (!preg_match('#^https?://(join\.slack\.com/t/[a-zA-Z0-9_-]+/[a-zA-Z0-9_\-\./]+|[a-zA-Z0-9_-]+\.slack\.com(/[a-zA-Z0-9_\-\./]*)?)/?(\?.*)?$#i', $url)) {
                    return 'رابط مساحة عمل سلاك غير صالح. يجب أن يكون على نطاق slack.com (مثل https://workspace.slack.com أو رابط join.slack.com).';
                }
                break;

            case 'teams':
                // مايكروسوفت تيمز
                if (!preg_match('#^https?://teams\.(microsoft\.com|live\.com)/[a-zA-Z0-9_\-\./%\?=&:@-]+/?$#i', $url)) {
                    return 'رابط مايكروسوفت تيمز غير صالح. يجب أن يبدأ بـ https://teams.microsoft.com/';
                }
                break;

            case 'other':
            default:
                // منع روابط الفيديو ومنصات الترفيه والبروفايلات الشائعة التي لا تمثل جروبات عمل
                $blockedMediaHosts = [
                    'youtube.com', 'youtu.be', 'tiktok.com', 'vimeo.com', 'dailymotion.com',
                    'twitch.tv', 'instagram.com', 'twitter.com', 'x.com', 'pinterest.com'
                ];
                $lowerUrl = strtolower($url);
                foreach ($blockedMediaHosts as $blocked) {
                    if (str_contains($lowerUrl, $blocked)) {
                        return 'الرابط المدخل يشير إلى منصة وسائط/فيديو أو شبكة اجتماعية عامة وليس رابط جروب أو منصة عمل مشتركة.';
                    }
                }
                break;
        }

        return null;
    }

    public function messages(): array
    {
        return [
            // رسائل الاسم
            'name.required' => 'اسم العميل مطلوب.',
            'name.min' => 'اسم العميل يجب أن يتكون من 3 أحرف على الأقل.',
            'name.max' => 'اسم العميل يتجاوز الحد الأقصى للمسميات.',

            // رسائل اللوجو المضافة
            'logo.image' => 'الملف المرفوع يجب أن يكون صورة.',
            'logo.mimes' => 'صيغة الصورة غير مدعومة. يسمح فقط بـ (jpeg, png, jpg, webp, svg).',
            'logo.max' => 'حجم الصورة كبير جداً. الحد الأقصى المسموح به هو 2 ميجابايت.',

            // رسائل الهواتف المتعددة
            'phones.max' => 'لا يمكنك إضافة أكثر من 10 أرقام هاتف.',
            'phones.*.number.required_with' => 'يرجى كتابة رقم الهاتف في الحقل المضاف.',
            'phones.*.number.regex' => 'رقم الهاتف يجب أن يحتوي على أرقام فقط (يسمح بعلامة + في البداية).',
            'phones.*.number.min' => 'رقم الهاتف قصير جداً (يجب أن يكون 10 أرقام على الأقل).',
            'phones.*.number.max' => 'رقم الهاتف طويل جداً (الحد الأقصى 15 رقماً).',

            // رسائل الإيميلات المتعددة
            'emails.max' => 'لا يمكنك إضافة أكثر من 10 إيميلات.',
            'emails.*.required_with' => 'يرجى كتابة البريد الإلكتروني في الحقل المضاف.',
            'emails.*.email' => 'صيغة البريد الإلكتروني المدخلة غير صحيحة.',

            // رسائل الحساب البنكي
            'bank_account.regex' => 'رقم الحساب البنكي يجب أن يحتوي على حروف إنجليزية وأرقام فقط (بدون مسافات أو رموز).',
            'bank_account.min' => 'رقم الحساب البنكي (IBAN) قصير جداً (الحد الأدنى 10 خانات).',
            'bank_account.max' => 'رقم الحساب البنكي طويل جداً.',

            // رسائل إنستاباي
            'instapay.regex' => 'معرف إنستاباي غير صحيح (يسمح فقط بالحروف الإنجليزية، الأرقام، النقطة، والشرطة).',

            // رسائل المحفظة
            'wallet.regex' => 'رقم المحفظة يجب أن يحتوي على أرقام فقط.',
            'wallet.min' => 'رقم المحفظة قصير جداً (يجب أن يكون 10 أرقام على الأقل).',
            'wallet.max' => 'رقم المحفظة طويل جداً (الحد الأقصى 15 رقماً).',

            // رسائل السوشيال ميديا المحدثة
            'social_links.max' => 'لا يمكنك إضافة أكثر من 15 رابطاً للسوشيال ميديا.',
            'social_links.*.platform.required_with' => 'يرجى تحديد اسم المنصة (مثال: فيسبوك، انستجرام).',
            'social_links.*.url.required_with' => 'يرجى إدخال الرابط الخاص بالمنصة.',
            'social_links.*.url.url' => 'أحد الروابط المدخلة غير صالح (تأكد أنه يبدأ بـ http:// أو https://).',

            // رسائل روابط الجروبات
            'group_links.max' => 'لا يمكنك إضافة أكثر من 20 رابط جروب للعميل.',
            'group_links.*.platform.required_with' => 'يرجى تحديد منصة الجروب (واتساب، تليجرام، إلخ).',
            'group_links.*.platform.in' => 'منصة الجروب المحددة غير مدعومة.',
            'group_links.*.url.required_with' => 'يرجى إدخال رابط الجروب.',
            'group_links.*.url.max' => 'رابط الجروب طويل جداً (الحد الأقصى 1000 حرف).',

            // رسائل جهات الاتصال
            'contacts.max' => 'لا يمكنك إضافة أكثر من 10 جهات اتصال للعميل.',
            'contacts.*.contact_name.required_with' => 'يرجى كتابة اسم جهة الاتصال.',
            'contacts.*.contact_method.in' => 'وسيلة الاتصال المحددة غير مدعومة.',
            'contacts.*.contact_details.required_with' => 'يرجى كتابة تفاصيل وسيلة الاتصال (مثل الرقم أو الرابط).',

            'drive_links.*.title.in' => 'نوع رابط الدرايف المحدد غير صالح. يرجى اختيار أحد الأنواع المعتمدة من القائمة.',
        ];
    }
}