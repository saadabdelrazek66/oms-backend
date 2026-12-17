<?php

namespace App\Modules\Attendance\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RespondPresenceCheckRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isManager() || $user->hasPermission('attendance.clock'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        if ($this->has('challenge_code') && is_string($this->input('challenge_code'))) {
            $updates['challenge_code'] = strtoupper(trim($this->input('challenge_code')));
        }
        foreach ([
            'device_fingerprint',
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
            'challenge_code' => ['required', 'string', 'min:4', 'max:12', 'alpha_num'],
            'webauthn_verified' => ['nullable', 'boolean'],
            'device_fingerprint' => ['nullable', 'string', 'min:8', 'max:128', 'regex:/^[a-zA-Z0-9._:-]+$/'],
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
            if ($this->boolean('webauthn_verified') || $this->filled('webauthn_signature')) {
                foreach ([
                    'webauthn_credential_id' => 'معرّف مفتاح الأمان (WebAuthn) مطلوب للتحقق البيومتري.',
                    'webauthn_challenge_id' => 'معرّف التحدي الأمني (challenge) الصادر من الخادم مطلوب للتحقق البيومتري.',
                    'webauthn_client_data_json' => 'بيانات المتصفح المشفرة (clientDataJSON) مطلوبة للتحقق البيومتري.',
                    'webauthn_authenticator_data' => 'بيانات المصادق (authenticatorData) مطلوبة للتحقق البيومتري.',
                    'webauthn_signature' => 'التوقيع المشفر (signature) مطلوب للتحقق البيومتري.',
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
            'challenge_code.required' => 'يرجى إدخال رمز تأكيد التواجد.',
            'challenge_code.min' => 'رمز التحقق يجب ألا يقل عن 4 أحرف.',
            'challenge_code.max' => 'رمز التحقق يجب ألا يتجاوز 12 حرفاً.',
            'challenge_code.alpha_num' => 'رمز التحقق يقبل حروفاً وأرقاماً إنجليزية فقط.',
        ];
    }
}
