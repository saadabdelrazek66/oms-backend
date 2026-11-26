<?php

namespace App\Modules\Subscriptions\Rules;

use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

class ValidSubscriptionRecipients implements ValidationRule, DataAwareRule
{
    /**
     * @var array<string, mixed>
     */
    protected array $data = [];

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $status = (string) ($this->data['status'] ?? SubscriptionStatus::ACTIVE->value);
        if (in_array($status, [SubscriptionStatus::PAUSED->value, SubscriptionStatus::CANCELLED->value], true)) {
            return;
        }

        $channels = is_array($this->data['channels'] ?? null) ? $this->data['channels'] : [];
        if (count($channels) === 0) {
            return;
        }

        $userIds = is_array($this->data['notify_user_ids'] ?? null)
            ? array_filter($this->data['notify_user_ids'], static fn($id) => $id !== null && $id !== '')
            : [];

        $emails = is_array($this->data['notify_emails'] ?? null)
            ? array_filter($this->data['notify_emails'], static fn($e) => is_string($e) && trim($e) !== '')
            : [];

        if (count($userIds) === 0 && count($emails) === 0) {
            $fail('يجب تحديد مستلم واحد على الأقل (من مستخدمي النظام أو عبر الإيميلات الإضافية) لتلقي التنبيهات.');
        }
    }
}
