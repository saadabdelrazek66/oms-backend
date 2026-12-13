<?php

namespace App\Modules\Attendance\Requests;

use Illuminate\Foundation\Http\FormRequest;

class HeartbeatRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isManager() || $user->hasPermission('attendance.clock'));
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_active')) {
            $this->merge([
                'is_active' => filter_var($this->input('is_active'), FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'is_active' => ['sometimes', 'boolean'],
            'idle_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'event_type' => ['nullable', 'string', 'in:interval,pagehide'],
        ];
    }

    public function messages(): array
    {
        return [
            'is_active.boolean' => 'حالة النشاط غير صالحة.',
            'idle_seconds.integer' => 'ثواني الخمول يجب أن تكون رقماً صحيحاً.',
            'idle_seconds.min' => 'ثواني الخمول لا يمكن أن تكون سالبة.',
            'idle_seconds.max' => 'قيمة ثواني الخمول تتجاوز الحد اليومي المسموح.',
        ];
    }
}
