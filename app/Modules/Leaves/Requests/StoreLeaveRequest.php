<?php

namespace App\Modules\Leaves\Requests;

use App\Modules\Leaves\Enums\HalfDayPeriod;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        return $user && ($user->isManager() || $user->hasPermission('leaves.apply'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        if ($this->has('reason') && is_string($this->reason)) {
            $updates['reason'] = trim($this->reason);
        }
        if ($this->has('is_half_day')) {
            $updates['is_half_day'] = filter_var($this->is_half_day, FILTER_VALIDATE_BOOLEAN);
        }
        if ($this->has('notice_override')) {
            $updates['notice_override'] = filter_var($this->notice_override, FILTER_VALIDATE_BOOLEAN);
        }
        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        $maxKb = (int) config('leaves.validation.max_attachment_kb', 5120);
        $mimes = implode(',', (array) config('leaves.validation.allowed_attachment_mimes', ['pdf', 'jpg', 'jpeg', 'png', 'webp']));

        return [
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'leave_type_id' => ['required', 'integer', 'exists:leave_types,id'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'is_half_day' => ['boolean'],
            'half_day_period' => ['nullable', 'required_if:is_half_day,true,1', Rule::enum(HalfDayPeriod::class)],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'attachment' => ['nullable', 'file', "mimes:{$mimes}", "max:{$maxKb}"],
            'notice_override' => ['boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $actingUser = $this->user();
            $canActOnOthers = $actingUser && ($actingUser->isManager() || $actingUser->hasAnyPermission([
                'leaves.approve',
                'leaves.manage_balances',
            ]));

            if ($this->filled('user_id') && (int) $this->input('user_id') !== (int) $actingUser?->id && !$canActOnOthers) {
                $v->errors()->add('user_id', 'غير مصرح لك بتقديم طلب إجازة بالنيابة عن موظف آخر.');
            }

            if ($this->boolean('notice_override') && !($actingUser && ($actingUser->isManager() || $actingUser->hasPermission('leaves.approve')))) {
                $v->errors()->add('notice_override', 'تجاوز شرط الإشعار المسبق متاح فقط بصلاحية المدير أو مسؤول الاعتماد.');
            }

            $start = Carbon::parse((string) $this->input('start_date'));
            $end = Carbon::parse((string) $this->input('end_date'));

            if ($start->year !== $end->year) {
                $v->errors()->add('end_date', 'في حال امتداد الإجازة عبر سنتين مختلفتين، يرجى تقديم طلب منفصل لكل سنة لضمان دقة أرصدة العام.');
            }

            if ($start->diffInDays($end) + 1 > (int) config('leaves.validation.max_days_per_request', 180)) {
                $v->errors()->add('end_date', 'المدة المطلوبة تتجاوز الحد الأقصى المسموح به في الطلب الواحد.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'end_date.after_or_equal' => 'تاريخ نهاية الإجازة يجب أن يكون مساوياً أو لاحقاً لتاريخ البداية.',
            'half_day_period.required_if' => 'يرجى اختيار فترة نصف اليوم (صباحاً أم مساءً).',
            'reason.required' => 'يرجى توضيح سبب الإجازة.',
            'reason.min' => 'سبب الإجازة يجب أن يحتوي على 5 أحرف على الأقل.',
            'attachment.mimes' => 'صيغة المرفق غير مدعومة (المسموح: PDF، JPG، PNG، WEBP).',
            'attachment.max' => 'حجم المرفق يجب ألا يتجاوز 5 ميجابايت.',
        ];
    }
}
