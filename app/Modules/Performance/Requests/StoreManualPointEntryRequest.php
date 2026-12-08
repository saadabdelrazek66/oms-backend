<?php

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreManualPointEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'points' => ['required', 'integer', 'not_in:0', 'min:-500', 'max:500'],
            'reason_ar' => ['required', 'string', 'min:3', 'max:500'],
            'work_date' => ['nullable', 'date'],
        ];
    }

    public function messages(): array
    {
        return [
            'user_id.required' => 'يرجى اختيار الموظف.',
            'points.not_in' => 'لا يمكن تسجيل حركة بقيمة صفر.',
            'reason_ar.required' => 'يرجى كتابة سبب واضح للمكافأة أو الخصم.',
        ];
    }
}
