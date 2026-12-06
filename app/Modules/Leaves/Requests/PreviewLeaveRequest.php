<?php

namespace App\Modules\Leaves\Requests;

use App\Modules\Leaves\Enums\HalfDayPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PreviewLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasAnyPermission([
            'leaves.apply',
            'leaves.view_own',
            'leaves.approve',
            'leaves.manage_balances',
        ]));
    }

    public function rules(): array
    {
        return [
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'is_half_day' => ['boolean'],
            'half_day_period' => ['nullable', Rule::enum(HalfDayPeriod::class)],
            'notice_override' => ['boolean'],
        ];
    }
}
