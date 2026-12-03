<?php

namespace App\Modules\Pricing\Requests;

use App\Modules\Pricing\Enums\QuotationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateQuotationStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status' => ['required', 'string', Rule::enum(QuotationStatus::class)],
        ];
    }

    public function messages(): array
    {
        return [
            'status.required' => 'الحالة المطلوبة غير محددة.',
        ];
    }
}
