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

            // روابط جروبات العميل (واتساب، تليجرام، ديسكورد، إلخ)
            'group_links' => 'nullable|array|max:20',
            'group_links.*.platform' => 'required_with:group_links|string|max:100',
            'group_links.*.title' => 'nullable|string|max:150',
            'group_links.*.url' => 'required_with:group_links|url|max:1000',

            // جهات الاتصال (موجودة في ملفك الأصلي)
            'contacts' => 'nullable|array|max:10',
            'contacts.*.contact_name' => 'required_with:contacts|string|min:2|max:100',
            'contacts.*.contact_method' => 'required_with:contacts|string|in:phone,email,whatsapp,linkedin,other',
            'contacts.*.contact_details' => 'required_with:contacts|string|max:255',
        ];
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
            'group_links.*.url.required_with' => 'يرجى إدخال رابط الجروب.',
            'group_links.*.url.url' => 'أحد روابط الجروبات المدخلة غير صالح (تأكد من البدء بـ http:// أو https://).',

            // رسائل جهات الاتصال
            'contacts.max' => 'لا يمكنك إضافة أكثر من 10 جهات اتصال للعميل.',
            'contacts.*.contact_name.required_with' => 'يرجى كتابة اسم جهة الاتصال.',
            'contacts.*.contact_method.in' => 'وسيلة الاتصال المحددة غير مدعومة.',
            'contacts.*.contact_details.required_with' => 'يرجى كتابة تفاصيل وسيلة الاتصال (مثل الرقم أو الرابط).',

            'drive_links.*.title.in' => 'نوع رابط الدرايف المحدد غير صالح. يرجى اختيار أحد الأنواع المعتمدة من القائمة.',
        ];
    }
}