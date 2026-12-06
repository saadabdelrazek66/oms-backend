<?php

namespace App\Modules\Leaves\Requests;

use App\Modules\Leaves\Services\LeaveWorkScheduleService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateWeekendScheduleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasPermission('leaves.manage_settings'));
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('weekend_days') && is_array($this->weekend_days)) {
            $this->merge([
                'weekend_days' => array_values(array_unique(array_map(
                    static fn ($d) => strtolower(trim((string) $d)),
                    array_filter($this->weekend_days, static fn ($d) => $d !== null && $d !== '')
                ))),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'weekend_days' => ['nullable', 'array', 'max:6'],
            'weekend_days.*' => ['required', 'string', 'distinct', Rule::in(LeaveWorkScheduleService::ALL_DAYS)],
        ];
    }

    public function messages(): array
    {
        return [
            'weekend_days.max' => 'يجب أن يتبقى يوم عمل واحد على الأقل أسبوعياً (الحد الأقصى للعطلة 6 أيام).',
            'weekend_days.*.in' => 'اسم اليوم غير صالح ضمن أيام الأسبوع.',
        ];
    }
}
