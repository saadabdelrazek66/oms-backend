<?php

namespace App\Modules\Attendance\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CheckInRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isManager() || $user->hasPermission('attendance.clock'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        foreach ([
            'device_fingerprint',
            'device_label',
            'platform',
            'webauthn_credential_id',
            'webauthn_challenge_id',
            'webauthn_client_data_json',
            'webauthn_authenticator_data',
            'webauthn_signature',
        ] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $updates[$field] = trim($this->input($field));
            }
        }

        if ($this->has('webauthn_verified')) {
            $updates['webauthn_verified'] = filter_var($this->input('webauthn_verified'), FILTER_VALIDATE_BOOLEAN);
        }

        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        return [
            'device_fingerprint' => ['required', 'string', 'min:8', 'max:128', 'regex:/^[a-zA-Z0-9._:-]+$/'],
            'device_label' => ['nullable', 'string', 'max:120'],
            'platform' => ['nullable', 'string', 'max:80'],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'gps_accuracy_meters' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'webauthn_verified' => ['nullable', 'boolean'],
            'webauthn_credential_id' => ['nullable', 'string', 'min:6', 'max:255'],
            'webauthn_challenge_id' => ['nullable', 'string', 'min:10', 'max:120'],
            'webauthn_client_data_json' => ['nullable', 'string', 'min:12', 'max:8192'],
            'webauthn_authenticator_data' => ['nullable', 'string', 'min:16', 'max:4096'],
            'webauthn_signature' => ['nullable', 'string', 'min:16', 'max:4096'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($this->filled('lat') && $this->filled('lng')) {
                $lat = (float) $this->input('lat');
                $lng = (float) $this->input('lng');
                if (abs($lat) < 0.0001 && abs($lng) < 0.0001) {
                    $v->errors()->add('lat', 'إحداثيات الموقع الجغرافي المرسلة غير صالحة.');
                }
            }

            if ($this->boolean('webauthn_verified') || $this->filled('webauthn_signature')) {
                foreach ([
                    'webauthn_credential_id' => 'معرّف مفتاح الأمان (WebAuthn) مطلوب عند تفعيل التحقق البيومتري.',
                    'webauthn_challenge_id' => 'معرّف التحدي الأمني (challenge) الصادر من الخادم مطلوب للتحقق من البصمة.',
                    'webauthn_client_data_json' => 'بيانات المتصفح المشفرة (clientDataJSON) مطلوبة للتحقق من البصمة.',
                    'webauthn_authenticator_data' => 'بيانات المصادق (authenticatorData) مطلوبة للتحقق من البصمة.',
                    'webauthn_signature' => 'التوقيع المشفر (signature) مطلوب للتحقق من البصمة.',
                ] as $field => $message) {
                    if (!$this->filled($field)) {
                        $v->errors()->add($field, $message);
                    }
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'device_fingerprint.required' => 'بصمة الجهاز مطلوبة لتسجيل الحضور.',
            'device_fingerprint.min' => 'صيغة بصمة الجهاز قصيرة جداً وغير صالحة.',
            'device_fingerprint.regex' => 'بصمة الجهاز تحتوي على أحرف غير مسموح بها.',
            'lat.required_with' => 'خط العرض مطلوب عند إرسال خط الطول.',
            'lng.required_with' => 'خط الطول مطلوب عند إرسال خط العرض.',
            'lat.between' => 'قيمة خط العرض يجب أن تكون بين -90 و 90.',
            'lng.between' => 'قيمة خط الطول يجب أن تكون بين -180 و 180.',
            'gps_accuracy_meters.integer' => 'دقة الـ GPS يجب أن تكون رقماً صحيحاً.',
            'gps_accuracy_meters.min' => 'دقة الـ GPS لا يمكن أن تكون قيمة سالبة.',
        ];
    }

    public function attributes(): array
    {
        return [
            'device_fingerprint' => 'بصمة الجهاز',
            'lat' => 'خط العرض',
            'lng' => 'خط الطول',
            'gps_accuracy_meters' => 'دقة الموقع الجغرافي',
            'webauthn_credential_id' => 'معرّف مفتاح الأمان',
        ];
    }
}
