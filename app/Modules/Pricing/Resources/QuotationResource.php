<?php

namespace App\Modules\Pricing\Resources;

use App\Modules\Finance\Helpers\TafqeetHelper;
use App\Modules\Pricing\Enums\DiscountType;
use App\Modules\Pricing\Enums\DocumentType;
use App\Modules\Pricing\Enums\QuotationStatus;
use App\Modules\Pricing\Services\QuotationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class QuotationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $docTypeEnum = $this->document_type instanceof DocumentType
            ? $this->document_type
            : DocumentType::tryFrom((string) $this->document_type);

        $statusEnum = $this->status instanceof QuotationStatus
            ? $this->status
            : QuotationStatus::tryFrom((string) $this->status);

        $discountEnum = $this->discount_type instanceof DiscountType
            ? $this->discount_type
            : DiscountType::tryFrom((string) $this->discount_type);

        $currency = $this->currency ?: 'EGP';
        $itemsLoaded = $this->relationLoaded('items');

        $payload = [
            'id' => $this->id,
            'quotation_number' => $this->quotation_number,
            'document_type' => $docTypeEnum?->value ?? (string) $this->document_type,
            'document_type_label' => $docTypeEnum?->labelAr() ?? (string) $this->document_type,
            'document_type_en' => $docTypeEnum?->labelEn() ?? 'QUOTATION',
            'status' => $statusEnum?->value ?? (string) $this->status,
            'status_label' => $statusEnum?->labelAr() ?? (string) $this->status,
            'title' => $this->title,

            'client_id' => $this->client_id,
            'is_registered_client' => $this->client_id !== null,
            'client_name' => $this->client_name,
            'client_company' => $this->client_company,
            'client_phone' => $this->client_phone,
            'client_email' => $this->client_email,
            'client_address' => $this->client_address,

            'issue_date' => $this->issue_date ? $this->issue_date->format('Y-m-d') : null,
            'valid_until' => $this->valid_until ? $this->valid_until->format('Y-m-d') : null,
            'currency' => $currency,

            'subtotal' => (float) $this->subtotal,
            'subtotal_decimal' => number_format((float) $this->subtotal, 2, '.', ''),
            'discount_type' => $discountEnum?->value ?? 'none',
            'discount_type_label' => $discountEnum?->labelAr() ?? 'بدون خصم',
            'discount_value' => (float) $this->discount_value,
            'discount_amount' => (float) $this->discount_amount,
            'discount_amount_decimal' => number_format((float) $this->discount_amount, 2, '.', ''),
            'tax_rate' => (float) $this->tax_rate,
            'tax_amount' => (float) $this->tax_amount,
            'tax_amount_decimal' => number_format((float) $this->tax_amount, 2, '.', ''),
            'total_amount' => (float) $this->total_amount,
            'total_amount_decimal' => number_format((float) $this->total_amount, 2, '.', ''),
            'total_amount_words' => TafqeetHelper::inWords((float) $this->total_amount, $currency),

            'notes' => $this->notes,
            'terms_and_conditions' => $this->terms_and_conditions,
            'converted_from_id' => $this->converted_from_id,
            'converted_from' => $this->relationLoaded('convertedFrom') && $this->convertedFrom ? [
                'id' => $this->convertedFrom->id,
                'quotation_number' => $this->convertedFrom->quotation_number,
            ] : null,
            'items_count' => $this->whenCounted('items'),
            'items' => QuotationItemResource::collection($this->whenLoaded('items')),
            'creator' => $this->relationLoaded('creator') && $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ] : null,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
        ];

        if ($itemsLoaded) {
            $payload['company'] = QuotationService::getCompanyIdentity();
        }

        return $payload;
    }
}
