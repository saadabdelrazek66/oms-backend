<?php

namespace App\Modules\Leaves\Requests;

use App\Enums\WorkType;
use App\Modules\Leaves\Enums\LeaveDeductionSource;
use App\Modules\Leaves\Models\LeaveType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreLeaveTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasPermission('leaves.manage_settings'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        if ($this->has('code') && is_string($this->code)) {
            $updates['code'] = strtolower(trim($this->code));
        }
        if ($this->has('name') && is_string($this->name)) {
            $updates['name'] = trim($this->name);
        }
        if ($this->has('description') && is_string($this->description)) {
            $trimmed = trim($this->description);
            $updates['description'] = $trimmed === '' ? null : $trimmed;
        }
        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        $workTypes = array_map(fn ($c) => $c->value, WorkType::cases());

        return [
            'code' => ['required', 'string', 'min:2', 'max:40', 'regex:/^[a-z0-9_]+$/', Rule::unique('leave_types', 'code')],
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'color' => ['nullable', 'string', 'regex:/^#([a-fA-F0-9]{6}|[a-fA-F0-9]{3})$/'],
            'deduction_source' => ['required', Rule::enum(LeaveDeductionSource::class)],
            'default_annual_days' => ['required', 'numeric', 'min:0', 'max:365'],
            'min_notice_days' => ['required', 'integer', 'min:0', 'max:90'],
            'allow_backdated_days' => ['required', 'integer', 'min:0', 'max:60'],
            'max_consecutive_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'requires_attachment' => ['boolean'],
            'attachment_after_days' => ['nullable', 'integer', 'min:0', 'max:30'],
            'counts_weekends' => ['boolean'],
            'counts_holidays' => ['boolean'],
            'allow_half_day' => ['boolean'],
            'is_paid' => ['boolean'],
            'eligible_work_types' => ['nullable', 'array'],
            'eligible_work_types.*' => ['required', 'string', Rule::in($workTypes)],
            'is_active' => ['boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $source = (string) $this->input('deduction_source');
            $minNotice = (int) $this->input('min_notice_days', 0);
            $backdated = (int) $this->input('allow_backdated_days', 0);
            $defaultDays = (float) $this->input('default_annual_days', 0);
            $isPaid = filter_var($this->input('is_paid', true), FILTER_VALIDATE_BOOLEAN);

            if ($minNotice > 0 && $backdated > 0) {
                $v->errors()->add('allow_backdated_days', 'لا يمكن الجمع بين اشتراط إشعار مسبق وبين السماح بالتقديم بأثر رجعي لنفس نوع الإجازة.');
            }

            if ($source === LeaveDeductionSource::UNPAID->value) {
                if ($isPaid) {
                    $v->errors()->add('is_paid', 'نوع الإجازة "بدون أجر" يجب أن يكون غير مدفوع.');
                }
                if ($defaultDays > 0) {
                    $v->errors()->add('default_annual_days', 'الإجازة بدون أجر لا تحمل رصيداً سنوياً مخصصاً (يجب أن يكون 0).');
                }
            }

            if ($source === LeaveDeductionSource::FROM_ANNUAL->value) {
                if ((string) $this->input('code') === 'annual') {
                    $v->errors()->add('deduction_source', 'لا يمكن للإجازة السنوية الأساسية أن تخصم من نفسها.');
                }
                if (!LeaveType::where('code', 'annual')->exists()) {
                    $v->errors()->add('deduction_source', 'يجب وجود نوع إجازة سنوية أساسي (annual) قبل ربط نوع آخر به.');
                }
            }
        });
    }
}
