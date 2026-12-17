<?php

namespace App\Modules\Attendance\Services;

use App\Models\User;
use App\Modules\Attendance\Enums\OnsiteVerificationMode;
use App\Modules\Attendance\Models\AttendancePolicy;
use Illuminate\Validation\ValidationException;

class AttendancePolicyService
{
    public function __construct(
        protected AttendanceGeoIpService $geoIpService
    ) {}

    public function current(): AttendancePolicy
    {
        return AttendancePolicy::current();
    }

    /**
     * Validate, normalize, and update the singleton attendance policy.
     */
    public function update(array $input, User $actor): AttendancePolicy
    {
        $policy = AttendancePolicy::query()->orderBy('id')->first() ?? AttendancePolicy::current();
        $limits = config('attendance.validation', []);

        if (array_key_exists('allowed_office_ips', $input)) {
            $normalizedIps = $this->normalizeAndValidateIps((array) $input['allowed_office_ips']);
            $input['allowed_office_ips'] = $normalizedIps;
        }

        if (array_key_exists('onsite_verification_mode', $input) && $input['onsite_verification_mode'] !== null) {
            $mode = OnsiteVerificationMode::tryFrom((string) $input['onsite_verification_mode']);
            if (!$mode) {
                throw ValidationException::withMessages([
                    'onsite_verification_mode' => ['وضع التحقق داخل المقر غير صالح.'],
                ]);
            }
            $input['onsite_verification_mode'] = $mode;
        }

        $this->assertNumericBounds($input, [
            'office_radius_meters' => [
                $limits['min_radius_meters'] ?? 20,
                $limits['max_radius_meters'] ?? 5000,
                'نطاق المقر الجغرافي',
            ],
            'grace_minutes' => [0, $limits['max_grace_minutes'] ?? 120, 'فترة السماح للتأخير'],
            'early_leave_grace_minutes' => [0, 120, 'فترة السماح للانصراف المبكر'],
            'max_break_minutes_per_day' => [0, 240, 'الحد اليومي للاستراحات'],
            'overtime_threshold_minutes' => [0, 180, 'حد احتساب الوقت الإضافي'],
            'late_monthly_free_minutes' => [0, 600, 'رصيد دقائق التأخير المجاني شهرياً'],
            'late_minutes_per_deduction_unit' => [5, 480, 'وحدة احتساب خصم التأخير'],
            'remote_presence_checks_count' => [
                0,
                $limits['max_presence_checks_per_day'] ?? 6,
                'عدد تنبيهات التحقق العشوائية',
            ],
            'presence_check_timeout_minutes' => [
                $limits['min_presence_timeout_minutes'] ?? 2,
                $limits['max_presence_timeout_minutes'] ?? 60,
                'مهلة الرد على تحقق التواجد',
            ],
            'monthly_forgot_checkout_allowance' => [
                0,
                $limits['max_forgot_checkout_allowance'] ?? 10,
                'الحد الشهري للسماح بنسيان الانصراف',
            ],
            'checkout_reminder_delay_minutes' => [
                $limits['min_checkout_reminder_delay_minutes'] ?? 5,
                $limits['max_checkout_reminder_delay_minutes'] ?? 180,
                'مهلة التذكير بعد نهاية الشيفت',
            ],
        ]);

        $input['updated_by'] = $actor->id;

        $policy->fill($input);
        $policy->save();

        return $policy->fresh('updatedBy:id,name');
    }

    /**
     * @return array<int, string>
     */
    private function normalizeAndValidateIps(array $rawIps): array
    {
        $cleaned = [];
        foreach ($rawIps as $entry) {
            $rule = trim((string) $entry);
            if ($rule === '') {
                continue;
            }

            if (!$this->geoIpService->isValidIpRule($rule)) {
                throw ValidationException::withMessages([
                    'allowed_office_ips' => ["صيغة عنوان الشبكة أو الـ IP غير صالحة: {$rule}"],
                ]);
            }

            $cleaned[$rule] = $rule;
        }

        return array_values($cleaned);
    }

    private function assertNumericBounds(array $input, array $rules): void
    {
        $errors = [];

        foreach ($rules as $field => [$min, $max, $label]) {
            if (!array_key_exists($field, $input) || $input[$field] === null) {
                continue;
            }

            $val = (int) $input[$field];
            if ($val < $min || $val > $max) {
                $errors[$field][] = "{$label} يجب أن يكون بين {$min} و {$max}.";
            }
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }
}
