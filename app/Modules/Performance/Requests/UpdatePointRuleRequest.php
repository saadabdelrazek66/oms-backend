<?php

namespace App\Modules\Performance\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePointRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'points' => ['required', 'integer', 'min:-500', 'max:500'],
            'grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:1440'],
            'min_delay_minutes' => ['nullable', 'integer', 'min:0', 'max:10080'],
            'max_delay_minutes' => ['nullable', 'integer', 'min:0', 'max:43200'],
            'is_active' => ['sometimes', 'boolean'],
            'name_ar' => ['sometimes', 'string', 'min:2', 'max:120'],
            'description_ar' => ['nullable', 'string', 'max:500'],
        ];
    }
}
