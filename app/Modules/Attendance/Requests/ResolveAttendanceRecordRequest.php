<?php

namespace App\Modules\Attendance\Requests;

use App\Modules\Attendance\Enums\AttendanceStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ResolveAttendanceRecordRequest extends FormRequest
{
    public const RESOLUTION_TYPES = [
        'manual_checkout',
        'excused_half_day',
        'forgot_checkout_penalty',
        'system_correction',
    ];

    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isManager() || $user->hasPermission('attendance.manage_reviews'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        if ($this->has('resolution_type') && is_string($this->input('resolution_type'))) {
            $updates['resolution_type'] = trim($this->input('resolution_type'));
        }
        if ($this->has('resolution_notes') && is_string($this->input('resolution_notes'))) {
            $updates['resolution_notes'] = trim($this->input('resolution_notes'));
        }
        if ($this->has('penalty_exemption_reason') && is_string($this->input('penalty_exemption_reason'))) {
            $updates['penalty_exemption_reason'] = trim($this->input('penalty_exemption_reason'));
        }
        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        return [
            'check_out_at' => ['nullable', 'required_if:resolution_type,manual_checkout', 'date'],
            'status' => ['nullable', Rule::enum(AttendanceStatus::class)],
            'resolution_type' => ['required', 'string', Rule::in(self::RESOLUTION_TYPES)],
            'resolution_notes' => ['nullable', 'string', 'max:500'],
            'overtime_approved' => ['nullable', 'boolean'],
            'penalty_exempted' => ['nullable', 'boolean'],
            'penalty_exemption_reason' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $recordId = (int) $this->route('id');
            $record = AttendanceRecord::find($recordId);
            if (!$record) {
                return;
            }

            $resType = (string) $this->input('resolution_type');
            if ($resType === 'manual_checkout' && !$record->check_in_at) {
                $v->errors()->add('resolution_type', 'لا يمكن اعتماد انصراف يدوي لسجل لا يحتوي على وقت حضور.');
                return;
            }

            if ($this->filled('check_out_at')) {
                $checkOutAt = Carbon::parse((string) $this->input('check_out_at'));

                if ($checkOutAt->gt(now()->addMinutes(5))) {
                    $v->errors()->add('check_out_at', 'وقت الانصراف لا يمكن أن يكون في المستقبل.');
                }

                if ($record->check_in_at) {
                    if ($checkOutAt->lte($record->check_in_at)) {
                        $v->errors()->add('check_out_at', 'وقت الانصراف يجب أن يكون بعد وقت الحضور الفعلي.');
                    } elseif ($record->check_in_at->diffInHours($checkOutAt) > 24) {
                        $v->errors()->add('check_out_at', 'الفارق بين الحضور والانصراف لا يمكن أن يتجاوز 24 ساعة.');
                    }
                }
            }

            if (in_array($resType, ['excused_half_day', 'forgot_checkout_penalty'], true)
                && mb_strlen((string) $this->input('resolution_notes', '')) < 5
            ) {
                $v->errors()->add('resolution_notes', 'يرجى كتابة ملاحظة توضيحية (5 أحرف على الأقل) لهذا النوع من التسوية.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'check_out_at.required_if' => 'وقت الانصراف مطلوب عند اختيار اعتماد الانصراف الفعلي.',
            'check_out_at.date' => 'صيغة تاريخ ووقت الانصراف غير صالحة.',
            'status.Illuminate\Validation\Rules\Enum' => 'حالة الحضور المحددة غير صالحة.',
            'resolution_type.required' => 'نوع التسوية الإدارية مطلوب.',
            'resolution_type.in' => 'نوع التسوية المحدد غير معتمد.',
            'resolution_notes.max' => 'ملاحظة التسوية يجب ألا تتجاوز 500 حرف.',
        ];
    }
}
