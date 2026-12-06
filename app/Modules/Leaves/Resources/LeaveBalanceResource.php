<?php

namespace App\Modules\Leaves\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveBalanceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'leave_type_id' => $this->leave_type_id,
            'year' => (int) $this->year,
            'allocated_days' => (string) $this->allocated_days,
            'carried_over_days' => (string) $this->carried_over_days,
            'adjusted_days' => (string) $this->adjusted_days,
            'pending_days' => (string) $this->pending_days,
            'used_days' => (string) $this->used_days,
            'total_entitlement' => $this->total_entitlement,
            'available_days' => $this->available_days,
            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'job_title' => $this->user->job_title,
                'departments' => $this->user->relationLoaded('departments')
                    ? $this->user->departments->map(fn ($d) => ['id' => $d->id, 'name' => $d->name])->values()
                    : [],
            ] : null),
            'leave_type' => $this->whenLoaded('leaveType', fn () => $this->leaveType
                ? (new LeaveTypeResource($this->leaveType))->resolve()
                : null),
        ];
    }
}
