<?php

namespace App\Modules\Finance\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VoidTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'void_reason' => ['required_without:reason', 'nullable', 'string', 'min:5', 'max:500'],
            'reason' => ['required_without:void_reason', 'nullable', 'string', 'min:5', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'void_reason.required_without' => 'يجب كتابة سبب الإلغاء أو الإبطال لأغراض التدقيق المحاسبي.',
            'reason.required_without' => 'يجب كتابة سبب الإلغاء أو الإبطال لأغراض التدقيق المحاسبي.',
            'void_reason.min' => 'سبب الإلغاء يجب أن يحتوي على 5 أحرف على الأقل لشرح السبب.',
            'reason.min' => 'سبب الإلغاء يجب أن يحتوي على 5 أحرف على الأقل لشرح السبب.',
            'void_reason.max' => 'سبب الإلغاء لا يجب أن يتجاوز 500 حرف.',
            'reason.max' => 'سبب الإلغاء لا يجب أن يتجاوز 500 حرف.',
        ];
    }
}
