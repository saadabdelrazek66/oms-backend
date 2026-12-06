<?php

namespace App\Modules\Leaves\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateLeaveBalanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasPermission('leaves.manage_balances'));
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('reason') && is_string($this->reason)) {
            $this->merge(['reason' => trim($this->reason)]);
        }
    }

    public function rules(): array
    {
        return [
            'allocated_days' => ['sometimes', 'required', 'numeric', 'min:0', 'max:365', 'regex:/^\d+(\.(0|00|5|50))?$/'],
            'carried_over_days' => ['sometimes', 'required', 'numeric', 'min:0', 'max:365', 'regex:/^\d+(\.(0|00|5|50))?$/'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'allocated_days.regex' => 'الرصيد المخصص يجب أن يكون رقماً صحيحاً أو بنصف يوم (مثل 21 أو 10.5).',
            'carried_over_days.regex' => 'الرصيد المرحل يجب أن يكون رقماً صحيحاً أو بنصف يوم.',
        ];
    }
}
