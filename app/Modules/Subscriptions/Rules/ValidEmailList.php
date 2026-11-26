<?php

namespace App\Modules\Subscriptions\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidEmailList implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null) {
            return;
        }

        if (!is_array($value)) {
            $fail('قائمة رسائل البريد الإلكتروني يجب أن تكون مصفوفة صالحة.');
            return;
        }

        $maxEmails = (int) config('subscriptions.validation.max_external_emails', 20);
        if (count($value) > $maxEmails) {
            $fail("الحد الأقصى لعدد الإيميلات الإضافية هو {$maxEmails} بريداً إلكترونياً.");
            return;
        }

        $seen = [];
        foreach ($value as $email) {
            if (!is_string($email)) {
                $fail('كل بريد إلكتروني يجب أن يكون نصاً صالحاً.');
                return;
            }

            $normalized = strtolower(trim($email));
            if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
                $fail("صيغة البريد الإلكتروني ({$email}) غير صحيحة.");
                return;
            }

            $parts = explode('@', $normalized);
            $domain = $parts[1] ?? '';
            if ($domain === '' || !str_contains($domain, '.') || str_starts_with($domain, '.') || str_ends_with($domain, '.')) {
                $fail("نطاق البريد الإلكتروني ({$email}) غير صالح.");
                return;
            }

            if (in_array($normalized, $seen, true)) {
                $fail("البريد الإلكتروني ({$normalized}) مكرر في القائمة.");
                return;
            }

            $seen[] = $normalized;
        }
    }
}
