<?php

namespace App\Modules\Leaves\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReviewLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        if ($this->has('rejection_reason') && is_string($this->rejection_reason)) {
            $updates['rejection_reason'] = trim($this->rejection_reason);
        }
        if ($this->has('cancellation_reason') && is_string($this->cancellation_reason)) {
            $updates['cancellation_reason'] = trim($this->cancellation_reason);
        }
        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        return [
            'rejection_reason' => ['nullable', 'string', 'min:5', 'max:1000'],
            'cancellation_reason' => ['nullable', 'string', 'min:5', 'max:1000'],
        ];
    }
}
