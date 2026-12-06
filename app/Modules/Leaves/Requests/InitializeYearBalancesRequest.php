<?php

namespace App\Modules\Leaves\Requests;

use Illuminate\Foundation\Http\FormRequest;

class InitializeYearBalancesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasPermission('leaves.manage_balances'));
    }

    public function rules(): array
    {
        return [
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'prorate_new_hires' => ['boolean'],
            'user_ids' => ['nullable', 'array', 'max:500'],
            'user_ids.*' => ['required', 'integer', 'distinct', 'exists:users,id'],
        ];
    }
}
