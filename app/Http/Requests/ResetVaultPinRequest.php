<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ResetVaultPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasPermission('vault.manage'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        if ($this->has('recovery_code') && is_string($this->recovery_code)) {
            $updates['recovery_code'] = strtoupper(trim($this->recovery_code));
        }

        foreach (['new_pin', 'new_pin_confirmation'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $updates[$field] = trim($this->input($field));
            }
        }

        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'min:1'],
            'recovery_code' => ['required', 'string', 'min:6', 'max:32'],
            'new_pin' => ['required', 'digits:4', 'confirmed'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => 'يرجى إدخال كلمة مرور حسابك الحالية للتحقق.',
            'recovery_code.required' => 'يرجى إدخال أحد أكواد الاسترداد الخاصة بالخزنة.',
            'recovery_code.min' => 'صيغة كود الاسترداد غير مكتملة (مثال: OCTO-XXXX-XXXX).',
            'recovery_code.max' => 'كود الاسترداد طويل جداً.',
            'new_pin.required' => 'يرجى إدخال رمز الـ PIN الجديد.',
            'new_pin.digits' => 'رمز الـ PIN الجديد يجب أن يتكون من 4 أرقام.',
            'new_pin.confirmed' => 'تأكيد رمز الـ PIN الجديد غير متطابق.',
        ];
    }
}
