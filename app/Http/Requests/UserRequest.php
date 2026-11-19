<?php

namespace App\Http\Requests;

use App\Enums\WorkType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class UserRequest extends FormRequest
{
    /**
     * التحقق من الصلاحيات.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * تجهيز وتنظيف البيانات قبل الفاليديشن (Data Normalization & Sanitization).
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('salary') && $this->input('salary') !== null && $this->input('salary') !== '') {
            $salary = (string) $this->input('salary');

            // 1. تحويل الأرقام العربية/الهندية (٠-٩) والفاصلة العشرية العربية (٫) إلى أرقام لاتينية
            $arabicEastern = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '٫'];
            $latinWestern  = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '.'];
            $salary = str_replace($arabicEastern, $latinWestern, $salary);

            // 2. إزالة فواصل الآلاف (العربية والإنجليزية) والمسافات ورموز العملات الشائعة
            // نضمن عدم لمس العلامة العشرية '.' بأي شكل
            $salary = preg_replace('/[,\s٬،]/u', '', $salary);
            $salary = preg_replace('/(EGP|egp|L\.?E\.?|ج\.?م\.?|جنيه)/u', '', $salary);
            $salary = trim($salary);

            if ($salary === '') {
                $this->merge(['salary' => null]);
            } else {
                $this->merge(['salary' => $salary]);
            }
        } elseif ($this->has('salary') && ($this->input('salary') === '' || $this->input('salary') === null)) {
            $this->merge(['salary' => null]);
        }

        // تطهير المدخلات المالية الأخرى
        foreach (['default_task_rate', 'commission_rate'] as $field) {
            if ($this->has($field) && $this->input($field) !== null && $this->input($field) !== '') {
                $val = (string) $this->input($field);
                $arabicEastern = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '٫'];
                $latinWestern  = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '.'];
                $val = str_replace($arabicEastern, $latinWestern, $val);
                $val = preg_replace('/[,\s٬،]/u', '', $val);
                $val = preg_replace('/(EGP|egp|L\.?E\.?|ج\.?م\.?|جنيه|%)/u', '', $val);
                $val = trim($val);
                $this->merge([$field => $val === '' ? null : $val]);
            } elseif ($this->has($field) && ($this->input($field) === '' || $this->input($field) === null)) {
                $this->merge([$field => null]);
            }
        }
    }

    /**
     * قواعد التحقق الصارمة.
     */
    public function rules(): array
    {
        // جلب معرف المستخدم في حالة التعديل لتجاهله من شرط الإيميل والهاتف
        $userId = $this->route('user') ? $this->route('user')->id : null;

        // التحقق مما إذا كانت العملية تعديل (PUT/PATCH)
        $isUpdate = $this->isMethod('put') || $this->isMethod('patch');

        return [
            'name' => 'required|string|min:3|max:100',

            // التحقق من الدور أولاً
            'role' => 'required|in:manager,employee',

            // المسمى الوظيفي إجباري فقط للموظف، ويجب أن يكون من القائمة
            'job_title' => 'required_if:role,employee|nullable|string|in:Video Editor,Graphic Designer,Developer,Media Buyer,Account Manager,Sales,Manager',

            'email' => [
                'required',
                'string',
                'email:rfc,dns',
                'max:255',
                Rule::unique('users', 'email')->whereNull('deleted_at')->ignore($userId),
            ],

            'password' => $isUpdate ? 'nullable|string|min:8|max:100' : 'required|string|min:8|max:100',

            'phone' => [
                'required',
                'string',
                'regex:/^\+?[0-9]+$/',
                'min:10',
                'max:15',
                Rule::unique('users', 'phone')->whereNull('deleted_at')->ignore($userId),
            ],

            'work_type' => ['required', new Enum(WorkType::class)],

            'work_start_time' => 'nullable|string',
            'work_end_time' => 'nullable|string',
            'daily_work_hours' => 'nullable|numeric|min:0.5|max:24',

            'work_start_day' => 'nullable|string|in:saturday,sunday,monday,tuesday,wednesday,thursday,friday',
            'work_end_day' => 'nullable|string|in:saturday,sunday,monday,tuesday,wednesday,thursday,friday',
            'working_days' => 'nullable|array',
            'working_days.*' => 'string|in:saturday,sunday,monday,tuesday,wednesday,thursday,friday',

            'primary_department_id' => 'nullable|exists:departments,id',

            'additional_department_ids' => 'nullable|array',
            'additional_department_ids.*' => 'exists:departments,id',

            // فاليديشن عالمي واحترافي لقيمة الراتب
            'salary' => [
                'nullable',
                'numeric',
                'min:1000',
                'max:1000000',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],

            // مستحقات العمل بالتاسك
            'default_task_rate' => [
                'nullable',
                'numeric',
                'min:0',
                'max:1000000',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],

            // مستحقات العمل بالعمولة
            'commission_type' => 'nullable|string|in:percentage,fixed',
            'commission_rate' => [
                'nullable',
                'numeric',
                'min:0',
                'max:1000000',
                'regex:/^\d+(\.\d{1,2})?$/',
            ],
        ];
    }

    /**
     * رسائل الخطأ المخصصة.
     */
    public function messages(): array
    {
        return [
            'name.required' => 'يرجى إدخال اسم المستخدم.',
            'name.min' => 'اسم المستخدم يجب أن يتكون من 3 أحرف على الأقل.',

            // رسائل الخطأ الخاصة بالمسمى الوظيفي والدور
            'role.required' => 'يرجى تحديد صلاحية المستخدم (مدير أو موظف).',
            'role.in' => 'الصلاحية المحددة غير صالحة.',
            'job_title.required_if' => 'يرجى اختيار المسمى الوظيفي للموظف.',
            'job_title.in' => 'المسمى الوظيفي المختار غير صحيح. يرجى الاختيار من القائمة المتاحة.',

            'email.required' => 'البريد الإلكتروني مطلوب.',
            'email.email' => 'صيغة البريد الإلكتروني غير صحيحة.',
            'email.unique' => 'هذا البريد الإلكتروني مسجل مسبقاً لمستخدم آخر.',

            'password.required' => 'يرجى إدخال كلمة المرور للمستخدم الجديد.',
            'password.min' => 'كلمة المرور يجب ألا تقل عن 8 أحرف.',

            'phone.required' => 'رقم الهاتف مطلوب.',
            'phone.regex' => 'رقم الهاتف يجب أن يحتوي على أرقام فقط.',
            'phone.min' => 'رقم الهاتف قصير جداً (الحد الأدنى 10 أرقام).',
            'phone.max' => 'رقم الهاتف طويل جداً (الحد الأقصى 15 رقماً).',
            'phone.unique' => 'رقم الهاتف هذا مسجل مسبقاً لمستخدم آخر، يرجى استخدام رقم مختلف.',

            'primary_department_id.exists' => 'القسم الأساسي المحدد غير موجود.',
            'additional_department_ids.*.exists' => 'أحد الأقسام الإضافية المحددة غير موجود في النظام.',

            // رسائل فاليديشن الراتب
            'salary.numeric' => 'قيمة الراتب يجب أن تكون قيمة رقمية صالحة.',
            'salary.min' => 'الحد الأدنى لقيمة الراتب هو 1,000 ج.م.',
            'salary.max' => 'الحد الأقصى المسموح به لقيمة الراتب هو 1,000,000 ج.م.',
            'salary.regex' => 'صيغة الراتب غير صالحة. يرجى إدخال أرقام صحيحة مع خانتين عشريتين كحد أقصى (مثال: 6000 أو 6000.50).',
        ];
    }
}