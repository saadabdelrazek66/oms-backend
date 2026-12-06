<?php

namespace App\Modules\Leaves\Resources;

use App\Modules\Leaves\Enums\LeaveLedgerAction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveBalanceLedgerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $action = $this->action instanceof LeaveLedgerAction
            ? $this->action
            : LeaveLedgerAction::tryFrom((string) $this->action);

        return [
            'id' => $this->id,
            'leave_balance_id' => $this->leave_balance_id,
            'user_id' => $this->user_id,
            'leave_type_id' => $this->leave_type_id,
            'year' => (int) $this->year,
            'action' => $action?->value ?? (string) $this->action,
            'action_label' => $action?->labelAr() ?? (string) $this->action,
            'days_delta' => (string) $this->days_delta,
            'balance_after' => (string) $this->balance_after,
            'reason' => $this->reason,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
            ] : null),
            'leave_type' => $this->whenLoaded('leaveType', fn () => $this->leaveType ? [
                'id' => $this->leaveType->id,
                'code' => $this->leaveType->code,
                'name' => $this->leaveType->name,
                'color' => $this->leaveType->color,
            ] : null),
            'leave_request' => $this->whenLoaded('leaveRequest', fn () => $this->leaveRequest ? [
                'id' => $this->leaveRequest->id,
                'request_number' => $this->leaveRequest->request_number,
            ] : null),
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ] : null),
        ];
    }
}
