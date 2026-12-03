<?php

namespace App\Modules\Pricing\Requests;

use App\Modules\Pricing\Enums\ServiceBillingType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FilterPricingServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'integer'],
            'billing_type' => ['nullable', 'string', Rule::enum(ServiceBillingType::class)],
            'currency' => ['nullable', 'string', 'size:3'],
            'is_active' => ['nullable', 'string', 'in:all,true,false,1,0'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ];
    }
}
