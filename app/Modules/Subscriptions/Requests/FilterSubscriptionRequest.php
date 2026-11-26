<?php

namespace App\Modules\Subscriptions\Requests;

use App\Modules\Subscriptions\Enums\BillingCycle;
use App\Modules\Subscriptions\Enums\SubscriptionCategory;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Enums\UrgencyLevel;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FilterSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:150'],
            'category' => ['nullable', 'string', Rule::enum(SubscriptionCategory::class)],
            'status' => ['nullable', 'string', Rule::enum(SubscriptionStatus::class)],
            'billing_cycle' => ['nullable', 'string', Rule::enum(BillingCycle::class)],
            'urgency' => ['nullable', 'string', Rule::enum(UrgencyLevel::class)],
            'sort_by' => ['nullable', 'string', Rule::in(['next_expiry_date', 'amount', 'name', 'created_at', 'updated_at'])],
            'sort_dir' => ['nullable', 'string', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ];
    }
}
