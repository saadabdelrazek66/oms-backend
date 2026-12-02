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

        if ($this->has('username') && is_string($this->username)) {
            $updates['username'] = trim($this->username);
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

            // اسم المستخدم/الإيميل: إجباري، من 3 إلى 255 حرفاً
            'username' => ['required', 'string', 'min:3', 'max:255'],

            // الباسورد: مسموح بأي طول أو تركيب فعلي لحساب العميل (دون تعقيد)، فقط غير فارغ تماماً
            'password' => ['required', 'string', 'min:1', 'max:1000'],

            // ملاحظات 2FA: اختيارية، حتى 1000 حرف
            'two_factor_notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            // 1. فحص أن كلمة المرور ليست مسافات فارغة فقط (مع قبول أي طول حقيقي مثل حرفين بعد تأكيد المستخدم)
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

            // 3. فحص صيغة اسم المستخدم / البريد الإلكتروني ومنع الأسطر الجديدة
            $username = (string) $this->input('username', '');
            if ($username !== '' && !$validator->errors()->has('username')) {
                if (preg_match('/[\r\n]/', $username)) {
                    $validator->errors()->add('username', 'اسم المستخدم لا يمكن أن يحتوي على أسطر جديدة.');
                } elseif (mb_strlen(preg_replace('/\s+/u', '', $username) ?? '') < 3) {
                    $validator->errors()->add('username', 'اسم المستخدم أو الإيميل يجب أن يحتوي على 3 أحرف حقيقية على الأقل.');
                } elseif (str_contains($username, '@') && filter_var($username, FILTER_VALIDATE_EMAIL) === false) {
                    $validator->errors()->add('username', 'صيغة البريد الإلكتروني غير صحيحة (مثال: name@domain.com).');
                }
            }

            // 4. منع تكرار نفس الحساب (نفس المنصة ونفس اسم المستخدم) لنفس العميل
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
                $usernameNorm = mb_strtolower($username);

                $duplicateQuery = ClientCredential::where('client_id', $clientId)
                    ->whereRaw('LOWER(platform) = ?', [$platformNorm])
                    ->whereRaw('LOWER(username) = ?', [$usernameNorm]);

                if ($routeCredential instanceof ClientCredential) {
                    $duplicateQuery->where('id', '!=', $routeCredential->id);
                }

                if ($duplicateQuery->exists()) {
                    $validator->errors()->add('username', 'هذا الحساب (نفس المنصة ونفس اسم المستخدم) مسجل بالفعل لهذا العميل.');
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

            'username.required' => 'اسم المستخدم أو البريد الإلكتروني مطلوب.',
            'username.min' => 'اسم المستخدم أو الإيميل يجب ألا يقل عن 3 أحرف.',
            'username.max' => 'اسم المستخدم المدخل طويل جداً (الحد الأقصى 255 حرف).',

            'password.required' => 'يرجى إدخال كلمة المرور الخاصة بالحساب.',
            'password.min' => 'يرجى إدخال كلمة المرور الخاصة بالحساب.',
            'password.max' => 'كلمة المرور تتجاوز الحد الأقصى المسموح به (1000 حرف).',

            'two_factor_notes.max' => 'ملاحظات المصادقة تتجاوز الحد الأقصى المسموح به (1000 حرف).',
        ];
    }
}
