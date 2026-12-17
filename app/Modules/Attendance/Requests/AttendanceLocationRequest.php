<?php

namespace App\Modules\Attendance\Requests;

use App\Modules\Attendance\Services\AttendanceGeoIpService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AttendanceLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isManager() || $user->hasPermission('attendance.manage_settings'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        foreach (['name', 'code'] as $strField) {
            if ($this->has($strField) && is_string($this->input($strField))) {
                $val = trim($this->input($strField));
                $updates[$strField] = $strField === 'code' && $val === '' ? null : $val;
            }
        }

        if ($this->has('is_active')) {
            $updates['is_active'] = filter_var($this->input('is_active'), FILTER_VALIDATE_BOOLEAN);
        }

        if ($this->has('allowed_ips') && is_array($this->input('allowed_ips'))) {
            $updates['allowed_ips'] = array_values(array_filter(array_map(
                static fn ($v) => trim((string) $v),
                $this->input('allowed_ips')
            ), static fn ($v) => $v !== ''));
        }

        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        $limits = config('attendance.validation', []);
        $locationId = $this->route('id');

        return [
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'code' => [
                'nullable',
                'string',
                'max:40',
                'alpha_dash',
                Rule::unique('attendance_locations', 'code')->ignore($locationId),
            ],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'radius_meters' => [
                'required',
                'integer',
                'min:' . ($limits['min_radius_meters'] ?? 20),
                'max:' . ($limits['max_radius_meters'] ?? 5000),
            ],
            'allowed_ips' => ['nullable', 'array', 'max:50'],
            'allowed_ips.*' => ['string', 'max:64'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $geoIp = app(AttendanceGeoIpService::class);
            $ips = (array) $this->input('allowed_ips', []);

            foreach ($ips as $rule) {
                if (!$geoIp->isValidIpRule((string) $rule)) {
                    $v->errors()->add('allowed_ips', "صيغة عنوان الشبكة أو الـ IP غير صالحة: {$rule}");
                    break;
                }
            }

            $lat = $this->input('latitude');
            $lng = $this->input('longitude');
            if ($lat !== null && $lng !== null && abs((float) $lat) < 0.0001 && abs((float) $lng) < 0.0001) {
                $v->errors()->add('latitude', 'إحداثيات (0, 0) غير صالحة لمقر الفرع.');
            }

            if (empty($ips) && ($lat === null || $lng === null)) {
                $v->errors()->add('allowed_ips', 'يجب تحديد عنوان IP أو إحداثيات GPS على الأقل للفرع.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'name.required' => 'اسم الفرع أو المقر مطلوب.',
            'name.min' => 'اسم الفرع يجب أن يكون حرفين على الأقل.',
            'code.unique' => 'كود الفرع مستخدم مسبقاً لفرع آخر.',
            'code.alpha_dash' => 'كود الفرع يقبل حروفاً وأرقاماً إنجليزية وشرطة فقط.',
            'latitude.required_with' => 'خط العرض مطلوب عند تحديد خط الطول.',
            'longitude.required_with' => 'خط الطول مطلوب عند تحديد خط العرض.',
            'latitude.between' => 'خط العرض يجب أن يكون بين -90 و 90.',
            'longitude.between' => 'خط الطول يجب أن يكون بين -180 و 180.',
            'radius_meters.required' => 'نصف القطر المسموح مطلوب.',
            'radius_meters.min' => 'نصف القطر المسموح يجب ألا يقل عن :min متر.',
            'radius_meters.max' => 'نصف القطر المسموح يجب ألا يتجاوز :max متر.',
        ];
    }
}
