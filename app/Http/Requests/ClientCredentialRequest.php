<?php

namespace App\Http\Requests;

use App\Models\Client;
use App\Models\ClientCredential;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ClientCredentialRequest extends FormRequest
{
    /**
     * التحقق من الصلاحيات.
     * (الباك إند الخاص بالـ Controller يتأكد من الـ PIN، فهنا نكتفي بإرجاع true)
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if ($this->has('platform') && is_string($this->platform)) {
            $updates['platform'] = trim(preg_replace('/\s+/', ' ', $this->platform) ?? '');
        }

        if ($this->has('login_url')) {
            $trimmedUrl = is_string($this->login_url) ? trim($this->login_url) : $this->login_url;
            $updates['login_url'] = $trimmedUrl === '' ? null : $trimmedUrl;
        }

        if ($this->has('email')) {
            $trimmedEmail = is_string($this->email) ? trim($this->email) : $this->email;
            $updates['email'] = $trimmedEmail === '' ? null : $trimmedEmail;
        }

        if ($this->has('username')) {
            $trimmedUsername = is_string($this->username) ? trim($this->username) : $this->username;
            $updates['username'] = $trimmedUsername === '' ? null : $trimmedUsername;
        }

        if ($this->has('backup_email')) {
            $trimmedBackup = is_string($this->backup_email) ? trim($this->backup_email) : $this->backup_email;
            $updates['backup_email'] = $trimmedBackup === '' ? null : $trimmedBackup;
        }

        if ($this->has('phone')) {
            $trimmedPhone = is_string($this->phone)
                ? trim(preg_replace('/\s+/', ' ', $this->phone) ?? '')
                : $this->phone;
            $updates['phone'] = $trimmedPhone === '' ? null : $trimmedPhone;
        }

        if ($this->has('two_factor_notes')) {
            $trimmedNotes = is_string($this->two_factor_notes) ? trim($this->two_factor_notes) : $this->two_factor_notes;
            $updates['two_factor_notes'] = $trimmedNotes === '' ? null : $trimmedNotes;
        }

        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    /**
     * قواعد التحقق الصارمة.
     */
    public function rules(): array
    {
        return [
            // المنصة: إجبارية، ولا تتعدى 50 حرفاً، وتبدأ بحرف أو رقم
            'platform' => [
                'required',
                'string',
                'min:2',
                'max:50',
                'regex:/^[\p{L}\p{N}][\p{L}\p{N}\s\.\-_\/&()+]+$/u',
            ],

            // الرابط: اختياري، ويجب أن يكون بصيغة http/https صحيحة
            'login_url' => ['nullable', 'string', 'url:http,https', 'max:500'],

            // الإيميل الأساسي: مطلوب فقط إذا كان اسم المستخدم فارغاً، واختياري عند إدخال اسم المستخدم
            'email' => ['nullable', 'string', 'email:rfc', 'max:255', 'required_without:username'],

            // اسم المستخدم المنفصل: مطلوب فقط إذا كان الإيميل الأساسي فارغاً، واختياري عند إدخال الإيميل
            'username' => ['nullable', 'string', 'min:2', 'max:255', 'required_without:email'],

            // الإيميل البديل: اختياري، وبصيغة بريد صحيحة عند إدخاله
            'backup_email' => ['nullable', 'string', 'email:rfc', 'max:255'],

            // رقم الهاتف المربوط بالحساب: اختياري
            'phone' => ['nullable', 'string', 'max:30'],

            // الباسورد: مسموح بأي طول أو تركيب فعلي لحساب العميل (دون تعقيد)، فقط غير فارغ تماماً
            'password' => ['required', 'string', 'min:1', 'max:1000'],

            // ملاحظات 2FA: اختيارية، حتى 1000 حرف
            'two_factor_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // 1. فحص أن كلمة المرور ليست مسافات فارغة فقط
            $password = (string) $this->input('password', '');
            if ($password !== '' && trim($password) === '') {
                $validator->errors()->add('password', 'كلمة المرور لا يمكن أن تتكون من مسافات فارغة فقط.');
            }

            // 2. فحص صلاحية الدومين في رابط الدخول
            $loginUrl = $this->input('login_url');
            if (is_string($loginUrl) && $loginUrl !== '' && !$validator->errors()->has('login_url')) {
                $host = (string) parse_url($loginUrl, PHP_URL_HOST);
                $isValidHost = $host !== '' && (
                    str_contains($host, '.')
                    || filter_var($host, FILTER_VALIDATE_IP) !== false
                    || mb_strtolower($host) === 'localhost'
                );
                if (!$isValidHost) {
                    $validator->errors()->add('login_url', 'رابط تسجيل الدخول غير مكتمل؛ يرجى كتابة دومين صالح مثل https://example.com.');
                }
            }

            // 3. فحص البريد الإلكتروني الأساسي واسم المستخدم والإيميل البديل
            $email = $this->input('email');
            $emailStr = is_string($email) ? $email : '';
            if ($emailStr !== '' && !$validator->errors()->has('email')) {
                if (preg_match('/[\r\n\s]/', $emailStr) || filter_var($emailStr, FILTER_VALIDATE_EMAIL) === false) {
                    $validator->errors()->add('email', 'صيغة البريد الإلكتروني غير صحيحة (مثال: name@domain.com).');
                }
            }

            $username = $this->input('username');
            $usernameStr = is_string($username) ? $username : '';
            if ($usernameStr !== '' && !$validator->errors()->has('username')) {
                if (preg_match('/[\r\n]/', $usernameStr)) {
                    $validator->errors()->add('username', 'اسم المستخدم لا يمكن أن يحتوي على أسطر جديدة.');
                } elseif (mb_strlen(preg_replace('/\s+/u', '', $usernameStr) ?? '') < 2) {
                    $validator->errors()->add('username', 'اسم المستخدم يجب أن يحتوي على حرفين حقيقيين على الأقل.');
                } elseif (str_contains($usernameStr, '@') && filter_var($usernameStr, FILTER_VALIDATE_EMAIL) === false) {
                    $validator->errors()->add('username', 'صيغة البريد الإلكتروني غير صحيحة (مثال: name@domain.com).');
                }
            }

            $backupEmail = $this->input('backup_email');
            $backupStr = is_string($backupEmail) ? $backupEmail : '';
            if ($backupStr !== '' && !$validator->errors()->has('backup_email')) {
                if (preg_match('/[\r\n\s]/', $backupStr) || filter_var($backupStr, FILTER_VALIDATE_EMAIL) === false) {
                    $validator->errors()->add('backup_email', 'صيغة الإيميل البديل غير صحيحة (مثال: recovery@domain.com).');
                } elseif ($emailStr !== '' && mb_strtolower($backupStr) === mb_strtolower($emailStr)) {
                    $validator->errors()->add('backup_email', 'الإيميل البديل لا يمكن أن يكون مطابقاً للبريد الإلكتروني الأساسي.');
                }
            }

            // 4. فحص صيغة رقم الهاتف المربوط (اختياري)
            $phone = $this->input('phone');
            $phoneStr = is_string($phone) ? $phone : '';
            if ($phoneStr !== '' && !$validator->errors()->has('phone')) {
                $digitsOnly = preg_replace('/\D/', '', $phoneStr) ?? '';
                if (!preg_match('/^[+\d][\d\s\-().]*$/', $phoneStr) || strlen($digitsOnly) < 7 || strlen($digitsOnly) > 20) {
                    $validator->errors()->add('phone', 'رقم الهاتف غير صالح (يجب أن يحتوي على 7 إلى 20 رقماً دون أحرف).');
                }
            }

            // 5. منع تكرار نفس الحساب (نفس المنصة ونفس الإيميل أو نفس اسم المستخدم) لنفس العميل
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $routeClient = $this->route('client');
            $routeCredential = $this->route('credential');
            $clientId = $routeClient instanceof Client
                ? $routeClient->id
                : ($routeCredential instanceof ClientCredential ? $routeCredential->client_id : null);

            if ($clientId) {
                $platformNorm = mb_strtolower((string) $this->input('platform', ''));

                if ($emailStr !== '') {
                    $dupEmailQuery = ClientCredential::where('client_id', $clientId)
                        ->whereRaw('LOWER(platform) = ?', [$platformNorm])
                        ->whereRaw('LOWER(email) = ?', [mb_strtolower($emailStr)]);

                    if ($routeCredential instanceof ClientCredential) {
                        $dupEmailQuery->where('id', '!=', $routeCredential->id);
                    }

                    if ($dupEmailQuery->exists()) {
                        $validator->errors()->add('email', 'هذا البريد الإلكتروني مسجل بالفعل على نفس المنصة لهذا العميل.');
                    }
                }

                if ($usernameStr !== '') {
                    $dupUsernameQuery = ClientCredential::where('client_id', $clientId)
                        ->whereRaw('LOWER(platform) = ?', [$platformNorm])
                        ->whereRaw('LOWER(username) = ?', [mb_strtolower($usernameStr)]);

                    if ($routeCredential instanceof ClientCredential) {
                        $dupUsernameQuery->where('id', '!=', $routeCredential->id);
                    }

                    if ($dupUsernameQuery->exists()) {
                        $validator->errors()->add('username', 'اسم المستخدم هذا مسجل بالفعل على نفس المنصة لهذا العميل.');
                    }
                }
            }
        });
    }

    /**
     * رسائل الخطأ المخصصة لتجربة مستخدم (UX) ممتازة في الفرونت إند.
     */
    public function messages(): array
    {
        return [
            'platform.required' => 'يرجى اختيار أو إدخال اسم المنصة (مثل: Facebook, Hostinger).',
            'platform.min' => 'اسم المنصة يجب ألا يقل عن حرفين.',
            'platform.max' => 'اسم المنصة يتجاوز الحد الأقصى المسموح به (50 حرف).',
            'platform.regex' => 'اسم المنصة يجب أن يبدأ بحرف أو رقم ولا يحتوي على رموز غير صالحة.',

            'login_url.url' => 'رابط تسجيل الدخول غير صالح (يجب أن يبدأ بـ http:// أو https://).',
            'login_url.max' => 'الرابط طويل جداً (الحد الأقصى 500 حرف).',

            'email.required_without' => 'يرجى إدخال البريد الإلكتروني أو اسم المستخدم على الأقل.',
            'email.email' => 'صيغة البريد الإلكتروني غير صحيحة (مثال: name@domain.com).',
            'email.max' => 'البريد الإلكتروني طويل جداً (الحد الأقصى 255 حرفاً).',

            'username.required_without' => 'يرجى إدخال اسم المستخدم أو البريد الإلكتروني على الأقل.',
            'username.min' => 'اسم المستخدم يجب ألا يقل عن حرفين.',
            'username.max' => 'اسم المستخدم المدخل طويل جداً (الحد الأقصى 255 حرف).',

            'backup_email.email' => 'صيغة الإيميل البديل غير صحيحة (مثال: recovery@domain.com).',
            'backup_email.max' => 'الإيميل البديل طويل جداً (الحد الأقصى 255 حرفاً).',

            'phone.max' => 'رقم الهاتف يتجاوز الحد الأقصى المسموح به (30 حرفاً).',

            'password.required' => 'يرجى إدخال كلمة المرور الخاصة بالحساب.',
            'password.min' => 'يرجى إدخال كلمة المرور الخاصة بالحساب.',
            'password.max' => 'كلمة المرور تتجاوز الحد الأقصى المسموح به (1000 حرف).',

            'two_factor_notes.max' => 'ملاحظات المصادقة تتجاوز الحد الأقصى المسموح به (1000 حرف).',
        ];
    }
}
