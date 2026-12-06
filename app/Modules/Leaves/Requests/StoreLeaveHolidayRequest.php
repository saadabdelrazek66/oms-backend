<?php

namespace App\Modules\Leaves\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreLeaveHolidayRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasPermission('leaves.manage_settings'));
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('name') && is_string($this->name)) {
            $this->merge(['name' => trim($this->name)]);
        }
    }

    public function rules(): array
    {
        $holidayId = $this->route('id');

        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'holiday_date' => [
                'required',
                'date_format:Y-m-d',
                Rule::unique('leave_holidays', 'holiday_date')->ignore($holidayId),
            ],
            'is_recurring' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'holiday_date.unique' => 'يوجد عطلة رسمية مسجلة بالفعل في هذا التاريخ.',
            'holiday_date.date_format' => 'صيغة تاريخ العطلة يجب أن تكون YYYY-MM-DD.',
        ];
    }
}
