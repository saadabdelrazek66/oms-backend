<?php

namespace App\Modules\Attendance\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class CheckOutRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isManager() || $user->hasPermission('attendance.clock'));
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('device_fingerprint') && is_string($this->input('device_fingerprint'))) {
            $this->merge([
                'device_fingerprint' => trim($this->input('device_fingerprint')),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'device_fingerprint' => ['nullable', 'string', 'min:8', 'max:128', 'regex:/^[a-zA-Z0-9._:-]+$/'],
            'lat' => ['nullable', 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'required_with:lat', 'numeric', 'between:-180,180'],
            'gps_accuracy_meters' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($this->filled('lat') && $this->filled('lng')) {
                $lat = (float) $this->input('lat');
                $lng = (float) $this->input('lng');
                if (abs($lat) < 0.0001 && abs($lng) < 0.0001) {
                    $v->errors()->add('lat', 'إحداثيات الموقع الجغرافي المرسلة غير صالحة.');
                }
            }
        });
    }

    public function messages(): array
    {
        return [
            'lat.required_with' => 'خط العرض مطلوب عند إرسال خط الطول.',
            'lng.required_with' => 'خط الطول مطلوب عند إرسال خط العرض.',
            'lat.between' => 'قيمة خط العرض يجب أن تكون بين -90 و 90.',
            'lng.between' => 'قيمة خط الطول يجب أن تكون بين -180 و 180.',
            'gps_accuracy_meters.integer' => 'دقة الـ GPS يجب أن تكون رقماً صحيحاً.',
            'gps_accuracy_meters.min' => 'دقة الـ GPS لا يمكن أن تكون قيمة سالبة.',
        ];
    }
}
