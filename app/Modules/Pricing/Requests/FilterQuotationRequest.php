<?php

namespace App\Modules\Pricing\Requests;

use App\Modules\Pricing\Enums\DocumentType;
use App\Modules\Pricing\Enums\QuotationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FilterQuotationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'document_type' => ['nullable', 'string', Rule::enum(DocumentType::class)],
            'status' => ['nullable', 'string', Rule::enum(QuotationStatus::class)],
            'client_id' => ['nullable', 'integer'],
            'currency' => ['nullable', 'string', 'size:3'],
            'start_date' => ['nullable', 'date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ];
    }
}
