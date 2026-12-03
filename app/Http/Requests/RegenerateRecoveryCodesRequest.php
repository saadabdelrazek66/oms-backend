<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RegenerateRecoveryCodesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasPermission('vault.manage'));
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => 'يرجى إدخال كلمة مرور حسابك الحالية قبل توليد أكواد استرداد جديدة.',
        ];
    }
}
