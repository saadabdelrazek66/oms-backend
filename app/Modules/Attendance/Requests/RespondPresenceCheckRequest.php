<?php

namespace App\Modules\Attendance\Requests;

use Illuminate\Foundation\Http\FormRequest;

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
        ];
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
