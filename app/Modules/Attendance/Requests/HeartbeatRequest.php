<?php

namespace App\Modules\Attendance\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class HeartbeatRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isManager() || $user->hasPermission('attendance.clock'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        if ($this->has('is_active')) {
            $updates['is_active'] = filter_var($this->input('is_active'), FILTER_VALIDATE_BOOLEAN);
        }
        if ($this->has('device_fingerprint') && is_string($this->input('device_fingerprint'))) {
            $updates['device_fingerprint'] = trim($this->input('device_fingerprint'));
        }
        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        return [
            'is_active' => ['sometimes', 'boolean'],
            'idle_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
            'event_type' => ['nullable', 'string', 'in:interval,pagehide'],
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
            'is_active.boolean' => 'حالة النشاط غير صالحة.',
            'idle_seconds.integer' => 'ثواني الخمول يجب أن تكون رقماً صحيحاً.',
            'idle_seconds.min' => 'ثواني الخمول لا يمكن أن تكون سالبة.',
            'idle_seconds.max' => 'قيمة ثواني الخمول تتجاوز الحد اليومي المسموح.',
        ];
    }
}
