<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ChangeVaultPinRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasPermission('vault.manage'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        foreach (['current_pin', 'new_pin', 'new_pin_confirmation'] as $field) {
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
            'current_pin' => ['required', 'digits:4'],
            'new_pin' => ['required', 'digits:4', 'different:current_pin', 'confirmed'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => 'يرجى إدخال كلمة مرور حسابك الحالية للتأكيد.',
            'current_pin.required' => 'يرجى إدخال رمز الـ PIN الحالي للخزنة.',
            'current_pin.digits' => 'رمز الـ PIN الحالي يجب أن يتكون من 4 أرقام.',
            'new_pin.required' => 'يرجى إدخال رمز الـ PIN الجديد.',
            'new_pin.digits' => 'رمز الـ PIN الجديد يجب أن يتكون من 4 أرقام.',
            'new_pin.different' => 'رمز الـ PIN الجديد يجب أن يختلف عن الرمز الحالي.',
            'new_pin.confirmed' => 'تأكيد رمز الـ PIN الجديد غير متطابق.',
        ];
    }
}
