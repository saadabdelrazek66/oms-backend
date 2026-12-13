<?php

namespace App\Modules\Subscriptions\Models;

use App\Models\User;
use App\Modules\Subscriptions\Enums\BillingCycle;
use App\Modules\Subscriptions\Enums\NotificationChannel;
use App\Modules\Subscriptions\Enums\SubscriptionCategory;
use App\Modules\Subscriptions\Enums\SubscriptionStatus;
use App\Modules\Subscriptions\Enums\UrgencyLevel;
use App\Traits\Archivable;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Subscription extends Model
{
    use SoftDeletes, LogsActivity, Archivable {
        scopeActive as scopeArchivableActive;
    }

    protected $table = 'subscriptions';

    protected $fillable = [
        'name',
        'category',
        'provider_name',
        'domain_or_identifier',
        'management_url',
        'account_email',
        'amount',
        'currency',
        'billing_cycle',
        'custom_cycle_days',
        'start_date',
        'next_expiry_date',
        'last_renewed_at',
        'auto_renew',
        'status',
        'grace_period_days',
        'channels',
        'reminder_days_before',
        'notify_user_ids',
        'notify_emails',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'category' => SubscriptionCategory::class,
            'billing_cycle' => BillingCycle::class,
            'status' => SubscriptionStatus::class,
            'amount' => 'decimal:2',
            'custom_cycle_days' => 'integer',
            'grace_period_days' => 'integer',
            'start_date' => 'date',
            'next_expiry_date' => 'date',
            'last_renewed_at' => 'datetime',
            'auto_renew' => 'boolean',
            'channels' => 'array',
            'reminder_days_before' => 'array',
            'notify_user_ids' => 'array',
            'notify_emails' => 'array',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('Subscriptions')
            ->setDescriptionForEvent(fn(string $eventName) => "تم {$eventName} الاشتراك: {$this->name}");
    }

    // =========================================================
    // Relationships
    // =========================================================

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function reminderLogs(): HasMany
    {
        return $this->hasMany(SubscriptionReminderLog::class, 'subscription_id')->latest('created_at');
    }

    public function renewals(): HasMany
    {
        return $this->hasMany(SubscriptionRenewal::class, 'subscription_id')->latest('renewed_at');
    }

    // =========================================================
    // Computed Attributes
    // =========================================================

    /**
     * Signed days remaining until next_expiry_date (negative if overdue).
     */
    protected function daysRemaining(): Attribute
    {
        return Attribute::get(function (): int {
            if (!$this->next_expiry_date) {
                return 0;
            }

            $today = Carbon::today();
            $expiry = $this->next_expiry_date->copy()->startOfDay();

            return (int) $today->diffInDays($expiry, false);
        });
    }

    protected function isOverdue(): Attribute
    {
        return Attribute::get(fn(): bool => $this->days_remaining < 0);
    }

    protected function isInGracePeriod(): Attribute
    {
        return Attribute::get(function (): bool {
            $days = $this->days_remaining;
            $grace = (int) ($this->grace_period_days ?? config('subscriptions.defaults.grace_period_days', 7));

            return $days < 0 && abs($days) <= $grace;
        });
    }

    protected function computedUrgency(): Attribute
    {
        return Attribute::get(fn(): UrgencyLevel => UrgencyLevel::fromDaysRemaining($this->days_remaining));
    }

    /**
     * Normalized descending list of reminder day offsets before expiry.
     *
     * @return Attribute<array<int, int>, never>
     */
    protected function effectiveReminderDays(): Attribute
    {
        return Attribute::get(function (): array {
            $days = $this->reminder_days_before;
            if (!is_array($days) || empty($days)) {
                $days = config('subscriptions.defaults.reminder_days_before', [30, 14, 7, 3, 1, 0]);
            }

            $normalized = array_values(array_unique(array_map('intval', $days)));
            rsort($normalized);

            return $normalized;
        });
    }

    public function hasChannel(NotificationChannel|string $channel): bool
    {
        $value = $channel instanceof NotificationChannel ? $channel->value : $channel;
        $channels = is_array($this->channels) ? $this->channels : [];

        return in_array($value, $channels, true);
    }

    // =========================================================
    // Query Scopes
    // =========================================================

    public function scopeActive(Builder $query): Builder
    {
        return $this->scopeUnarchived($query)->whereIn('status', [
            SubscriptionStatus::ACTIVE->value,
            SubscriptionStatus::EXPIRING_SOON->value,
        ]);
    }

    public function scopeNeedsReminderCheck(Builder $query): Builder
    {
        return $this->scopeUnarchived($query)->whereNotIn('status', [
            SubscriptionStatus::PAUSED->value,
            SubscriptionStatus::CANCELLED->value,
        ]);
    }

    public function scopeExpiringWithinDays(Builder $query, int $days): Builder
    {
        $today = Carbon::today()->toDateString();
        $upperBound = Carbon::today()->addDays($days)->toDateString();

        return $query->needsReminderCheck()
            ->whereDate('next_expiry_date', '>=', $today)
            ->whereDate('next_expiry_date', '<=', $upperBound);
    }

    public function scopeExpired(Builder $query): Builder
    {
        return $query->needsReminderCheck()
            ->whereDate('next_expiry_date', '<', Carbon::today()->toDateString());
    }

    public function scopeFilter(Builder $query, array $filters): Builder
    {
        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('provider_name', 'like', "%{$search}%")
                    ->orWhere('domain_or_identifier', 'like', "%{$search}%")
                    ->orWhere('account_email', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (!empty($filters['billing_cycle'])) {
            $query->where('billing_cycle', $filters['billing_cycle']);
        }

        if (!empty($filters['urgency'])) {
            $today = Carbon::today();
            match ($filters['urgency']) {
                UrgencyLevel::OVERDUE->value => $query->whereDate('next_expiry_date', '<', $today->toDateString()),
                UrgencyLevel::CRITICAL->value => $query
                    ->whereDate('next_expiry_date', '>=', $today->toDateString())
                    ->whereDate('next_expiry_date', '<=', $today->copy()->addDays(7)->toDateString()),
                UrgencyLevel::WARNING->value => $query
                    ->whereDate('next_expiry_date', '>', $today->copy()->addDays(7)->toDateString())
                    ->whereDate('next_expiry_date', '<=', $today->copy()->addDays(30)->toDateString()),
                UrgencyLevel::NORMAL->value => $query
                    ->whereDate('next_expiry_date', '>', $today->copy()->addDays(30)->toDateString()),
                default => null,
            };
        }

        $allowedSortColumns = [
            'next_expiry_date',
            'amount',
            'name',
            'created_at',
            'updated_at',
        ];
        $sortBy = in_array($filters['sort_by'] ?? '', $allowedSortColumns, true)
            ? $filters['sort_by']
            : 'next_expiry_date';
        $sortDir = strtolower((string) ($filters['sort_dir'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';

        return $query->orderBy($sortBy, $sortDir);
    }
}
