<?php

namespace App\Modules\Leaves\Resources;

use App\Modules\Leaves\Enums\LeaveDeductionSource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LeaveTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $source = $this->deduction_source instanceof LeaveDeductionSource
            ? $this->deduction_source
            : LeaveDeductionSource::tryFrom((string) $this->deduction_source);

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'color' => $this->color,
            'deduction_source' => $source?->value ?? (string) $this->deduction_source,
            'deduction_source_label' => $source?->labelAr() ?? '',
            'default_annual_days' => (float) $this->default_annual_days,
            'min_notice_days' => (int) $this->min_notice_days,
            'allow_backdated_days' => (int) $this->allow_backdated_days,
            'max_consecutive_days' => $this->max_consecutive_days !== null ? (int) $this->max_consecutive_days : null,
            'requires_attachment' => (bool) $this->requires_attachment,
            'attachment_after_days' => $this->attachment_after_days !== null ? (int) $this->attachment_after_days : null,
            'counts_weekends' => (bool) $this->counts_weekends,
            'counts_holidays' => (bool) $this->counts_holidays,
            'allow_half_day' => (bool) $this->allow_half_day,
            'is_paid' => (bool) $this->is_paid,
            'eligible_work_types' => $this->eligible_work_types ?? [],
            'is_system' => (bool) $this->is_system,
            'is_active' => (bool) $this->is_active,
            'sort_order' => (int) $this->sort_order,
        ];
    }
}
