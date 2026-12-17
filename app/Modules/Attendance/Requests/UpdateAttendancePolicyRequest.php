<?php

namespace App\Modules\Attendance\Requests;

use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Modules\Attendance\Models\AttendancePolicy;
use App\Modules\Attendance\Services\AttendanceGeoIpService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateAttendancePolicyRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user && ($user->isManager() || $user->hasPermission('attendance.manage_settings'));
    }

    protected function prepareForValidation(): void
    {
        $updates = [];

        if ($this->has('office_name') && is_string($this->input('office_name'))) {
            $updates['office_name'] = trim($this->input('office_name'));
        }

        foreach ([
            'enforce_onsite_location_on_checkout',
            'late_deduction_enabled',
            'require_device_binding',
            'auto_approve_first_device',
            'require_webauthn_for_remote',
            'remote_presence_checks_enabled',
            'checkout_reminder_enabled',
        ] as $boolField) {
            if ($this->has($boolField)) {
                $updates[$boolField] = filter_var($this->input($boolField), FILTER_VALIDATE_BOOLEAN);
            }
        }

        if ($this->has('allowed_office_ips') && is_array($this->input('allowed_office_ips'))) {
            $updates['allowed_office_ips'] = array_values(array_filter(array_map(
                static fn ($v) => trim((string) $v),
                $this->input('allowed_office_ips')
            ), static fn ($v) => $v !== ''));
        }

        if (!empty($updates)) {
            $this->merge($updates);
        }
    }

    public function rules(): array
    {
        $limits = config('attendance.validation', []);

        return [
            'office_name' => ['sometimes', 'required', 'string', 'min:2', 'max:150'],
            'office_latitude' => ['nullable', 'required_with:office_longitude', 'numeric', 'between:-90,90'],
            'office_longitude' => ['nullable', 'required_with:office_latitude', 'numeric', 'between:-180,180'],
            'office_radius_meters' => [
                'sometimes',
                'integer',
                'min:' . ($limits['min_radius_meters'] ?? 20),
                'max:' . ($limits['max_radius_meters'] ?? 5000),
            ],
            'max_gps_accuracy_meters' => ['sometimes', 'integer', 'min:10', 'max:5000'],
            'allowed_office_ips' => ['sometimes', 'array', 'max:50'],
            'allowed_office_ips.*' => ['string', 'max:64'],
            'onsite_verification_mode' => ['sometimes', Rule::enum(OnsiteVerificationMode::class)],
            'enforce_onsite_location_on_checkout' => ['sometimes', 'boolean'],
            'grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:' . ($limits['max_grace_minutes'] ?? 120)],
            'early_leave_grace_minutes' => ['sometimes', 'integer', 'min:0', 'max:120'],
            'max_break_minutes_per_day' => ['sometimes', 'integer', 'min:0', 'max:240'],
            'overtime_threshold_minutes' => ['sometimes', 'integer', 'min:0', 'max:180'],
            'unexcused_absence_deduction_days' => ['sometimes', 'numeric', 'min:0', 'max:3'],
            'late_deduction_enabled' => ['sometimes', 'boolean'],
            'late_monthly_free_minutes' => ['sometimes', 'integer', 'min:0', 'max:600'],
            'late_minutes_per_deduction_unit' => ['sometimes', 'integer', 'min:5', 'max:480'],
            'late_deduction_unit_hours' => ['sometimes', 'numeric', 'min:0', 'max:8'],
            'require_device_binding' => ['sometimes', 'boolean'],
            'auto_approve_first_device' => ['sometimes', 'boolean'],
            'require_webauthn_for_remote' => ['sometimes', 'boolean'],
            'heartbeat_interval_seconds' => ['sometimes', 'integer', 'min:30', 'max:1800'],
            'idle_threshold_minutes' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'remote_presence_checks_enabled' => ['sometimes', 'boolean'],
            'remote_presence_checks_count' => [
                'sometimes',
                'integer',
                'min:0',
                'max:' . ($limits['max_presence_checks_per_day'] ?? 6),
            ],
            'presence_check_timeout_minutes' => [
                'sometimes',
                'integer',
                'min:' . ($limits['min_presence_timeout_minutes'] ?? 2),
                'max:' . ($limits['max_presence_timeout_minutes'] ?? 60),
            ],
            'auto_close_incomplete_after_hours' => ['sometimes', 'integer', 'min:6', 'max:48'],
            'monthly_forgot_checkout_allowance' => [
                'sometimes',
                'integer',
                'min:0',
                'max:' . ($limits['max_forgot_checkout_allowance'] ?? 10),
            ],
            'checkout_reminder_enabled' => ['sometimes', 'boolean'],
            'checkout_reminder_delay_minutes' => [
                'sometimes',
                'integer',
                'min:' . ($limits['min_checkout_reminder_delay_minutes'] ?? 5),
                'max:' . ($limits['max_checkout_reminder_delay_minutes'] ?? 180),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $current = AttendancePolicy::current();
            $geoIp = app(AttendanceGeoIpService::class);

            if ($this->has('allowed_office_ips')) {
                foreach ((array) $this->input('allowed_office_ips') as $rule) {
                    if (!$geoIp->isValidIpRule((string) $rule)) {
                        $v->errors()->add('allowed_office_ips', "صيغة عنوان الشبكة أو الـ IP غير صالحة: {$rule}");
                        break;
                    }
                }
            }

            $lat = $this->has('office_latitude') ? $this->input('office_latitude') : $current->office_latitude;
            $lng = $this->has('office_longitude') ? $this->input('office_longitude') : $current->office_longitude;
            if ($lat !== null && $lng !== null && abs((float) $lat) < 0.0001 && abs((float) $lng) < 0.0001) {
                $v->errors()->add('office_latitude', 'إحداثيات (0, 0) غير صالحة لمقر الشركة.');
            }

            $ips = $this->has('allowed_office_ips')
                ? (array) $this->input('allowed_office_ips')
                : (array) ($current->allowed_office_ips ?? []);

            $mode = $this->has('onsite_verification_mode')
                ? (string) $this->input('onsite_verification_mode')
                : ($current->onsite_verification_mode instanceof OnsiteVerificationMode
                    ? $current->onsite_verification_mode->value
                    : (string) $current->onsite_verification_mode);

            if (in_array($mode, [OnsiteVerificationMode::IP_ONLY->value, OnsiteVerificationMode::BOTH->value], true)
                && empty($ips)
            ) {
                $v->errors()->add('allowed_office_ips', 'يجب إضافة عنوان IP واحد على الأقل للشركة لتفعيل هذا الوضع.');
            }

            if (in_array($mode, [OnsiteVerificationMode::GPS_ONLY->value, OnsiteVerificationMode::BOTH->value], true)
                && ($lat === null || $lng === null)
            ) {
                $v->errors()->add('office_latitude', 'يجب تحديد خط العرض والطول لمقر الشركة لتفعيل التحقق بـ GPS.');
            }

            if ($mode === OnsiteVerificationMode::EITHER->value && empty($ips) && ($lat === null || $lng === null)) {
                $v->errors()->add('onsite_verification_mode', 'في الوضع المرن يجب ضبط عناوين IP الشركة أو إحداثيات GPS على الأقل.');
            }

            $checksEnabled = $this->has('remote_presence_checks_enabled')
                ? $this->boolean('remote_presence_checks_enabled')
                : (bool) $current->remote_presence_checks_enabled;

            $checksCount = $this->has('remote_presence_checks_count')
                ? (int) $this->input('remote_presence_checks_count')
                : (int) $current->remote_presence_checks_count;

            if ($checksEnabled && $checksCount < 1) {
                $v->errors()->add('remote_presence_checks_count', 'عند تفعيل تنبيهات التواجد العشوائية يجب أن يكون العدد 1 على الأقل.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'office_name.required' => 'اسم مقر الشركة مطلوب.',
            'office_name.min' => 'اسم مقر الشركة يجب أن يكون حرفين على الأقل.',
            'office_latitude.required_with' => 'خط العرض مطلوب عند تحديد خط الطول.',
            'office_longitude.required_with' => 'خط الطول مطلوب عند تحديد خط العرض.',
            'office_latitude.between' => 'خط العرض يجب أن يكون بين -90 و 90.',
            'office_longitude.between' => 'خط الطول يجب أن يكون بين -180 و 180.',
            'office_radius_meters.min' => 'نطاق المقر الجغرافي يجب ألا يقل عن :min متر.',
            'office_radius_meters.max' => 'نطاق المقر الجغرافي يجب ألا يتجاوز :max متر.',
            'max_gps_accuracy_meters.min' => 'أقصى دقة GPS يجب ألا تقل عن 10 أمتار.',
            'max_gps_accuracy_meters.max' => 'أقصى دقة GPS يجب ألا تتجاوز 5000 متر.',
            'grace_minutes.min' => 'فترة السماح لا يمكن أن تكون سالبة.',
            'grace_minutes.max' => 'فترة السماح يجب ألا تتجاوز :max دقيقة.',
            'heartbeat_interval_seconds.min' => 'فترة نبضة النشاط يجب ألا تقل عن 30 ثانية.',
            'heartbeat_interval_seconds.max' => 'فترة نبضة النشاط يجب ألا تتجاوز 1800 ثانية.',
            'idle_threshold_minutes.min' => 'عتبة الخمول يجب ألا تقل عن دقيقة واحدة.',
            'idle_threshold_minutes.max' => 'عتبة الخمول يجب ألا تتجاوز 120 دقيقة.',
            'remote_presence_checks_count.max' => 'الحد الأقصى لتحديات التواجد باليوم هو :max.',
            'presence_check_timeout_minutes.min' => 'مهلة الرد يجب ألا تقل عن :min دقائق.',
            'presence_check_timeout_minutes.max' => 'مهلة الرد يجب ألا تتجاوز :max دقيقة.',
            'auto_close_incomplete_after_hours.min' => 'مدة الإغلاق التلقائي يجب ألا تقل عن 6 ساعات.',
            'auto_close_incomplete_after_hours.max' => 'مدة الإغلاق التلقائي يجب ألا تتجاوز 48 ساعة.',
            'monthly_forgot_checkout_allowance.min' => 'رصيد السماح الشهري لنسيان الانصراف لا يمكن أن يكون سالباً.',
            'monthly_forgot_checkout_allowance.max' => 'رصيد السماح الشهري لنسيان الانصراف يجب ألا يتجاوز :max مرات.',
            'checkout_reminder_delay_minutes.min' => 'مهلة التذكير بالانصراف يجب ألا تقل عن :min دقائق.',
            'checkout_reminder_delay_minutes.max' => 'مهلة التذكير بالانصراف يجب ألا تتجاوز :max دقيقة.',
        ];
    }
}
