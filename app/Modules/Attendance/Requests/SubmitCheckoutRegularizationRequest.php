<?php

namespace App\Modules\Attendance\Requests;

use App\Modules\Attendance\Enums\RegularizationStatus;
use App\Modules\Attendance\Models\AttendanceRecord;
use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SubmitCheckoutRegularizationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isManager() || $user->hasPermission('attendance.clock'));
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('regularization_reason') && is_string($this->input('regularization_reason'))) {
            $this->merge([
                'regularization_reason' => trim($this->input('regularization_reason')),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'requested_check_out_at' => ['required', 'date'],
            'regularization_reason' => ['required', 'string', 'min:5', 'max:500'],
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

            if ((int) $record->user_id !== (int) $this->user()->id) {
                $v->errors()->add('record', 'غير مصرح لك بتقديم طلب تسوية لسجل موظف آخر.');
                return;
            }

            if (!$record->check_in_at) {
                $v->errors()->add('record', 'لا يمكن طلب تسوية انصراف لسجل لا يحتوي على وقت حضور.');
                return;
            }

            if ($record->check_out_at) {
                $v->errors()->add('record', 'تم تسجيل وقت الانصراف لهذا السجل مسبقاً.');
                return;
            }

            if (in_array($record->regularization_status, [RegularizationStatus::APPROVED, RegularizationStatus::AUTO_EXCUSED], true)) {
                $v->errors()->add('record', 'تمت تسوية هذا السجل واعتماده مسبقاً.');
                return;
            }

            $requestedOut = Carbon::parse((string) $this->input('requested_check_out_at'));
            if ($requestedOut->gt(now()->addMinutes(5))) {
                $v->errors()->add('requested_check_out_at', 'وقت الانصراف المقترح لا يمكن أن يكون في المستقبل.');
                return;
            }

            if ($requestedOut->lte($record->check_in_at)) {
                $v->errors()->add('requested_check_out_at', 'وقت الانصراف المقترح يجب أن يكون بعد وقت الحضور الفعلي.');
                return;
            }

            if ($record->check_in_at->diffInHours($requestedOut) > 24) {
                $v->errors()->add('requested_check_out_at', 'الفارق بين الحضور والانصراف لا يمكن أن يتجاوز 24 ساعة.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'requested_check_out_at.required' => 'يرجى تحديد وقت الانصراف الفعلي.',
            'requested_check_out_at.date' => 'صيغة وقت الانصراف غير صالحة.',
            'regularization_reason.required' => 'يرجى توضيح سبب نسيان تسجيل الانصراف.',
            'regularization_reason.min' => 'يرجى كتابة سبب واضح لا يقل عن 5 أحرف.',
            'regularization_reason.max' => 'سبب التسوية يجب ألا يتجاوز 500 حرف.',
        ];
    }
}
