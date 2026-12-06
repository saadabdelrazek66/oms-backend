<?php

namespace App\Modules\Leaves\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class AdjustLeaveBalanceRequest extends FormRequest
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
            'days_delta' => ['required', 'numeric', 'between:-365,365', 'regex:/^-?\d+(\.(0|00|5|50))?$/'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }
            if ((float) $this->input('days_delta') === 0.0) {
                $v->errors()->add('days_delta', 'قيمة التسوية لا يمكن أن تكون صفراً.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'days_delta.regex' => 'يُسمح بالتسوية بالأيام الكاملة أو أنصاف الأيام فقط (مثل 1 أو 1.5 أو -2).',
            'reason.required' => 'يرجى كتابة سبب واضح للتسوية لأغراض التدقيق.',
            'reason.min' => 'سبب التسوية يجب أن يكون 5 أحرف على الأقل.',
        ];
    }
}
