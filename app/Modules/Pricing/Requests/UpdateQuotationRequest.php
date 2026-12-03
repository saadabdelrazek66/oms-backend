<?php

namespace App\Modules\Pricing\Requests;

use App\Modules\Pricing\Enums\QuotationStatus;
use App\Modules\Pricing\Models\Quotation;
use Illuminate\Validation\Validator;

class UpdateQuotationRequest extends StoreQuotationRequest
{
    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function (Validator $validator) {
            $quotationId = $this->route('id');
            if ($quotationId) {
                $existing = Quotation::find($quotationId);
                if ($existing && $existing->status === QuotationStatus::INVOICED) {
                    $validator->errors()->add('status', 'تم تحويل عرض السعر هذا إلى فاتورة رسمية ولا يمكن تعديل بنوده مباشرة.');
                }
            }
        });
    }
}
