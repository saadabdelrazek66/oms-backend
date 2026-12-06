<?php

namespace App\Modules\Leaves\Resources;

use App\Modules\Leaves\Enums\HalfDayPeriod;
use App\Modules\Leaves\Enums\LeaveRequestStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

class LeaveRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = $this->status instanceof LeaveRequestStatus
            ? $this->status
            : LeaveRequestStatus::tryFrom((string) $this->status);

        $halfDayPeriod = $this->half_day_period instanceof HalfDayPeriod
            ? $this->half_day_period
            : ($this->half_day_period ? HalfDayPeriod::tryFrom((string) $this->half_day_period) : null);

        return [
            'id' => $this->id,
            'request_number' => $this->request_number,
            'user_id' => $this->user_id,
            'leave_type_id' => $this->leave_type_id,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'is_half_day' => (bool) $this->is_half_day,
            'half_day_period' => $halfDayPeriod?->value ?? $this->half_day_period,
            'half_day_period_label' => $halfDayPeriod?->labelAr(),
            'working_days_count' => (string) $this->working_days_count,
            'calendar_days_count' => (int) $this->calendar_days_count,
            'effective_weekend_days' => $this->effective_weekend_days ?? [],
            'excluded_days_snapshot' => $this->excluded_days_snapshot ?? [],
            'status' => $status?->value ?? (string) $this->status,
            'status_label' => $status?->labelAr() ?? (string) $this->status,
            'reason' => $this->reason,
            'attachment_url' => $this->attachment_path ? Storage::disk('public')->url($this->attachment_path) : null,
            'attachment_name' => $this->attachment_path ? basename($this->attachment_path) : null,
            'notice_override' => (bool) $this->notice_override,
            'reviewed_at' => $this->reviewed_at?->format('Y-m-d H:i:s'),
            'rejection_reason' => $this->rejection_reason,
            'cancelled_at' => $this->cancelled_at?->format('Y-m-d H:i:s'),
            'cancellation_reason' => $this->cancellation_reason,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'job_title' => $this->user->job_title,
                'departments' => $this->user->relationLoaded('departments')
                    ? $this->user->departments->map(fn ($d) => [
                        'id' => $d->id,
                        'name' => $d->name,
                        'is_primary' => (bool) ($d->pivot?->is_primary ?? false),
                    ])->values()
                    : [],
            ] : null),
            'leave_type' => $this->whenLoaded('leaveType', fn () => $this->leaveType
                ? (new LeaveTypeResource($this->leaveType))->resolve()
                : null),
            'reviewer' => $this->whenLoaded('reviewer', fn () => $this->reviewer ? [
                'id' => $this->reviewer->id,
                'name' => $this->reviewer->name,
            ] : null),
            'canceller' => $this->whenLoaded('canceller', fn () => $this->canceller ? [
                'id' => $this->canceller->id,
                'name' => $this->canceller->name,
            ] : null),
        ];
    }
}
