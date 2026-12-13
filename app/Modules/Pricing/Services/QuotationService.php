<?php

namespace App\Modules\Pricing\Services;

use App\Models\Client;
use App\Models\User;
use App\Modules\Pricing\Enums\DiscountType;
use App\Modules\Pricing\Enums\DocumentType;
use App\Modules\Pricing\Enums\QuotationStatus;
use App\Modules\Pricing\Enums\ServiceBillingType;
use App\Modules\Pricing\Models\PricingService;
use App\Modules\Pricing\Models\Quotation;
use App\Modules\Pricing\Models\QuotationItem;
use App\Services\SettingService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuotationService
{
    /**
     * Retrieve company branding & legal metadata from system settings for printed PDF documents.
     */
    public static function getCompanyIdentity(): array
    {
        $all = SettingService::getAll();

        return [
            'name' => !empty($all['agency_name']) ? (string) $all['agency_name'] : 'Octo Media',
            'tagline' => (string) ($all['agency_tagline'] ?? ''),
            'email' => (string) ($all['official_email'] ?? ''),
            'phone' => (string) ($all['official_phone'] ?? ''),
            'commercial_reg' => (string) ($all['commercial_reg'] ?? ''),
            'tax_number' => (string) ($all['tax_number'] ?? ''),
            'address' => (string) ($all['company_address'] ?? ''),
            'logo_url' => '/logo.png',
        ];
    }

    /**
     * @return array{paginator: LengthAwarePaginator, summary: array<string, mixed>}
     */
    public function listQuotations(array $filters = []): array
    {
        $selectColumns = [
            'id',
            'quotation_number',
            'document_type',
            'status',
            'title',
            'client_id',
            'client_name',
            'client_company',
            'client_phone',
            'issue_date',
            'valid_until',
            'currency',
            'subtotal',
            'discount_type',
            'discount_value',
            'discount_amount',
            'tax_rate',
            'tax_amount',
            'total_amount',
            'converted_from_id',
            'created_by',
            'created_at',
            'updated_at',
        ];

        $baseQuery = Quotation::query()->unarchived();

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $baseQuery->where(function ($q) use ($search) {
                $q->where('quotation_number', 'like', "%{$search}%")
                    ->orWhere('title', 'like', "%{$search}%")
                    ->orWhere('client_name', 'like', "%{$search}%")
                    ->orWhere('client_company', 'like', "%{$search}%")
                    ->orWhere('client_phone', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['document_type'])) {
            $baseQuery->where('document_type', $filters['document_type']);
        }

        if (!empty($filters['status'])) {
            $baseQuery->where('status', $filters['status']);
        }

        if (!empty($filters['client_id'])) {
            $baseQuery->where('client_id', (int) $filters['client_id']);
        }

        if (!empty($filters['currency'])) {
            $baseQuery->where('currency', strtoupper((string) $filters['currency']));
        }

        if (!empty($filters['start_date'])) {
            $baseQuery->whereDate('issue_date', '>=', $filters['start_date']);
        }

        if (!empty($filters['end_date'])) {
            $baseQuery->whereDate('issue_date', '<=', $filters['end_date']);
        }

        $stats = (clone $baseQuery)
            ->toBase()
            ->selectRaw("
                COUNT(*) as total_count,
                SUM(CASE WHEN document_type = 'quotation' THEN 1 ELSE 0 END) as quotations_count,
                SUM(CASE WHEN document_type = 'invoice' THEN 1 ELSE 0 END) as invoices_count,
                SUM(CASE WHEN status IN ('approved', 'invoiced') THEN 1 ELSE 0 END) as approved_count,
                COALESCE(SUM(CASE WHEN status NOT IN ('cancelled', 'rejected', 'invoiced') THEN total_amount ELSE 0 END), 0) as active_total_amount
            ")
            ->first();

        $perPage = min(max((int) ($filters['per_page'] ?? 20), 5), 100);
        $paginator = $baseQuery
            ->select($selectColumns)
            ->with(['creator:id,name', 'convertedFrom:id,quotation_number'])
            ->withCount('items')
            ->latest('issue_date')
            ->latest('id')
            ->paginate($perPage);

        return [
            'paginator' => $paginator,
            'summary' => [
                'total_count' => (int) ($stats->total_count ?? 0),
                'quotations_count' => (int) ($stats->quotations_count ?? 0),
                'invoices_count' => (int) ($stats->invoices_count ?? 0),
                'approved_count' => (int) ($stats->approved_count ?? 0),
                'active_total_amount' => number_format((float) ($stats->active_total_amount ?? 0), 2, '.', ''),
            ],
        ];
    }

    public function getQuotationDetails(int $id): Quotation
    {
        return Quotation::with([
            'items',
            'client:id,name,phones,emails',
            'creator:id,name',
            'convertedFrom:id,quotation_number',
        ])->findOrFail($id);
    }

    public function createQuotation(array $data, ?int $userId = null): Quotation
    {
        return DB::transaction(function () use ($data, $userId) {
            $docType = DocumentType::from((string) $data['document_type']);
            $status = !empty($data['status'])
                ? QuotationStatus::from((string) $data['status'])
                : QuotationStatus::DRAFT;

            $number = $this->generateDocumentNumber($docType);
            $clientSnapshot = $this->resolveClientSnapshot($data);
            $defaultCurrency = (string) SettingService::get('default_currency', config('pricing.defaults.currency', 'EGP'));
            $currency = !empty($data['currency']) ? strtoupper((string) $data['currency']) : $defaultCurrency;

            $discountType = DiscountType::tryFrom((string) ($data['discount_type'] ?? DiscountType::NONE->value)) ?? DiscountType::NONE;
            $discountValue = $data['discount_value'] ?? 0;
            $taxRate = $data['tax_rate'] ?? 0;

            [$resolvedItems, $totals] = $this->buildItemsAndCalculateTotals(
                $data['items'] ?? [],
                $discountType,
                $discountValue,
                $taxRate
            );

            $quotation = Quotation::create([
                'quotation_number' => $number,
                'document_type' => $docType->value,
                'status' => $status->value,
                'title' => $data['title'] ?? null,
                'client_id' => $clientSnapshot['client_id'],
                'client_name' => $clientSnapshot['client_name'],
                'client_company' => $clientSnapshot['client_company'],
                'client_phone' => $clientSnapshot['client_phone'],
                'client_email' => $clientSnapshot['client_email'],
                'client_address' => $clientSnapshot['client_address'],
                'issue_date' => $data['issue_date'],
                'valid_until' => $data['valid_until'] ?? null,
                'currency' => $currency,
                'subtotal' => $totals['subtotal'],
                'discount_type' => $totals['discount_type'],
                'discount_value' => $totals['discount_value'],
                'discount_amount' => $totals['discount_amount'],
                'tax_rate' => $totals['tax_rate'],
                'tax_amount' => $totals['tax_amount'],
                'total_amount' => $totals['total_amount'],
                'notes' => $data['notes'] ?? null,
                'terms_and_conditions' => $data['terms_and_conditions'] ?? null,
                'converted_from_id' => $data['converted_from_id'] ?? null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->syncItems($quotation, $resolvedItems);

            return $quotation->load(['items', 'creator:id,name', 'convertedFrom:id,quotation_number']);
        });
    }

    public function updateQuotation(Quotation $quotation, array $data, ?int $userId = null): Quotation
    {
        return DB::transaction(function () use ($quotation, $data, $userId) {
            $locked = Quotation::lockForUpdate()->findOrFail($quotation->id);

            if ($locked->status === QuotationStatus::INVOICED) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن تعديل عرض سعر تم تحويله إلى فاتورة رسمية.'],
                ]);
            }

            $docType = DocumentType::from((string) ($data['document_type'] ?? $locked->document_type->value));
            $status = !empty($data['status'])
                ? QuotationStatus::from((string) $data['status'])
                : $locked->status;

            $clientSnapshot = $this->resolveClientSnapshot($data);
            $currency = !empty($data['currency']) ? strtoupper((string) $data['currency']) : $locked->currency;
            $discountType = DiscountType::tryFrom((string) ($data['discount_type'] ?? DiscountType::NONE->value)) ?? DiscountType::NONE;

            [$resolvedItems, $totals] = $this->buildItemsAndCalculateTotals(
                $data['items'] ?? [],
                $discountType,
                $data['discount_value'] ?? 0,
                $data['tax_rate'] ?? 0
            );

            $locked->update([
                'quotation_number' => $docType === DocumentType::INVOICE && str_starts_with((string) $locked->quotation_number, DocumentType::QUOTATION->prefix() . '-')
                    ? $this->generateDocumentNumber(DocumentType::INVOICE)
                    : ($docType === DocumentType::QUOTATION && str_starts_with((string) $locked->quotation_number, DocumentType::INVOICE->prefix() . '-')
                        ? $this->generateDocumentNumber(DocumentType::QUOTATION)
                        : $locked->quotation_number),
                'document_type' => $docType->value,
                'status' => $status->value,
                'title' => $data['title'] ?? null,
                'client_id' => $clientSnapshot['client_id'],
                'client_name' => $clientSnapshot['client_name'],
                'client_company' => $clientSnapshot['client_company'],
                'client_phone' => $clientSnapshot['client_phone'],
                'client_email' => $clientSnapshot['client_email'],
                'client_address' => $clientSnapshot['client_address'],
                'issue_date' => $data['issue_date'],
                'valid_until' => $data['valid_until'] ?? null,
                'currency' => $currency,
                'subtotal' => $totals['subtotal'],
                'discount_type' => $totals['discount_type'],
                'discount_value' => $totals['discount_value'],
                'discount_amount' => $totals['discount_amount'],
                'tax_rate' => $totals['tax_rate'],
                'tax_amount' => $totals['tax_amount'],
                'total_amount' => $totals['total_amount'],
                'notes' => $data['notes'] ?? null,
                'terms_and_conditions' => $data['terms_and_conditions'] ?? null,
                'updated_by' => $userId,
            ]);

            $this->syncItems($locked, $resolvedItems);

            return $locked->fresh(['items', 'creator:id,name', 'convertedFrom:id,quotation_number']);
        });
    }

    public function updateStatus(Quotation $quotation, QuotationStatus $newStatus, ?int $userId = null): Quotation
    {
        return DB::transaction(function () use ($quotation, $newStatus, $userId) {
            $locked = Quotation::lockForUpdate()->findOrFail($quotation->id);
            $locked->status = $newStatus->value;
            $locked->updated_by = $userId;
            $locked->save();

            return $locked->fresh(['items', 'creator:id,name', 'convertedFrom:id,quotation_number']);
        });
    }

    public function duplicate(Quotation $source, ?int $userId = null): Quotation
    {
        $source->loadMissing('items');

        $payload = [
            'document_type' => $source->document_type instanceof DocumentType ? $source->document_type->value : (string) $source->document_type,
            'status' => QuotationStatus::DRAFT->value,
            'title' => $source->title ? ($source->title . ' (نسخة)') : null,
            'client_id' => $source->client_id,
            'client_name' => $source->client_name,
            'client_company' => $source->client_company,
            'client_phone' => $source->client_phone,
            'client_email' => $source->client_email,
            'client_address' => $source->client_address,
            'issue_date' => date('Y-m-d'),
            'valid_until' => date('Y-m-d', strtotime('+' . (int) config('pricing.defaults.quotation_validity_days', 14) . ' days')),
            'currency' => $source->currency,
            'discount_type' => $source->discount_type instanceof DiscountType ? $source->discount_type->value : (string) $source->discount_type,
            'discount_value' => (float) $source->discount_value,
            'tax_rate' => (float) $source->tax_rate,
            'notes' => $source->notes,
            'terms_and_conditions' => $source->terms_and_conditions,
            'items' => $source->items->map(fn (QuotationItem $it) => [
                'pricing_service_id' => $it->pricing_service_id,
                'service_name' => $it->service_name,
                'service_code' => $it->service_code,
                'billing_type' => $it->billing_type instanceof ServiceBillingType ? $it->billing_type->value : (string) $it->billing_type,
                'description' => $it->description,
                'deliverables' => $it->deliverables ?? [],
                'quantity' => (float) $it->quantity,
                'unit_price' => (float) $it->unit_price,
            ])->all(),
        ];

        return $this->createQuotation($payload, $userId);
    }

    public function convertToInvoice(Quotation $quotation, ?int $userId = null): Quotation
    {
        return DB::transaction(function () use ($quotation, $userId) {
            $locked = Quotation::with('items')->lockForUpdate()->findOrFail($quotation->id);

            $docType = $locked->document_type instanceof DocumentType ? $locked->document_type : DocumentType::from((string) $locked->document_type);
            if ($docType === DocumentType::INVOICE) {
                throw ValidationException::withMessages([
                    'document_type' => ['هذا المستند هو فاتورة بالفعل.'],
                ]);
            }

            if ($locked->status === QuotationStatus::CANCELLED || $locked->status === QuotationStatus::REJECTED) {
                throw ValidationException::withMessages([
                    'status' => ['لا يمكن تحويل عرض سعر مرفوض أو ملغي إلى فاتورة.'],
                ]);
            }

            // Convert the same row in-place to an invoice so financial totals & counts are never duplicated
            $locked->update([
                'quotation_number' => $this->generateDocumentNumber(DocumentType::INVOICE),
                'document_type' => DocumentType::INVOICE->value,
                'status' => QuotationStatus::APPROVED->value,
                'issue_date' => date('Y-m-d'),
                'valid_until' => null,
                'updated_by' => $userId,
            ]);

            return $locked->fresh(['items', 'creator:id,name', 'convertedFrom:id,quotation_number']);
        });
    }

    public function deleteQuotation(Quotation $quotation): void
    {
        $quotation->delete();
    }

    private function resolveClientSnapshot(array $data): array
    {
        $clientId = !empty($data['client_id']) ? (int) $data['client_id'] : null;
        $client = $clientId ? Client::findOrFail($clientId, ['id', 'name', 'phones', 'emails']) : null;

        $defaultPhone = $client ? $this->extractFirstContact($client->phones, ['number', 'phone', 'value']) : null;
        $defaultEmail = $client ? $this->extractFirstContact($client->emails, ['email', 'address', 'value']) : null;

        return [
            'client_id' => $client?->id,
            'client_name' => !empty($data['client_name']) ? trim((string) $data['client_name']) : (string) $client->name,
            'client_company' => $data['client_company'] ?? null,
            'client_phone' => !empty($data['client_phone']) ? trim((string) $data['client_phone']) : $defaultPhone,
            'client_email' => !empty($data['client_email']) ? trim((string) $data['client_email']) : $defaultEmail,
            'client_address' => $data['client_address'] ?? null,
        ];
    }

    private function extractFirstContact($list, array $keys): ?string
    {
        if (!is_array($list) || empty($list)) {
            return null;
        }
        $first = reset($list);
        if (is_string($first) && trim($first) !== '') {
            return trim($first);
        }
        if (is_array($first)) {
            foreach ($keys as $k) {
                if (!empty($first[$k]) && is_string($first[$k])) {
                    return trim($first[$k]);
                }
            }
        }
        return null;
    }

    /**
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, string>}
     */
    private function buildItemsAndCalculateTotals(
        array $itemsInput,
        DiscountType $discountType,
        float|int|string $discountValInput,
        float|int|string $taxRateInput
    ): array {
        $serviceIds = collect($itemsInput)->pluck('pricing_service_id')->filter()->unique()->map(fn ($id) => (int) $id)->all();
        $servicesMap = !empty($serviceIds)
            ? PricingService::whereIn('id', $serviceIds)->get()->keyBy('id')
            : collect();

        $resolvedItems = [];
        $subtotal = '0.00';

        foreach ($itemsInput as $index => $item) {
            $serviceId = !empty($item['pricing_service_id']) ? (int) $item['pricing_service_id'] : null;
            $catalogService = $serviceId ? $servicesMap->get($serviceId) : null;

            $serviceName = trim((string) ($item['service_name'] ?? $catalogService?->name ?? ''));
            $serviceCode = $item['service_code'] ?? $catalogService?->code;
            $billingType = $item['billing_type']
                ?? ($catalogService?->billing_type instanceof ServiceBillingType ? $catalogService->billing_type->value : $catalogService?->billing_type)
                ?? ServiceBillingType::FIXED->value;
            $description = $item['description'] ?? $catalogService?->summary;
            $deliverables = array_key_exists('deliverables', $item)
                ? (is_array($item['deliverables']) ? array_values($item['deliverables']) : [])
                : ($catalogService?->deliverables ?? []);

            $quantityStr = number_format((float) $item['quantity'], 2, '.', '');
            $unitPriceRaw = $item['unit_price'] ?? $catalogService?->unit_price ?? 0;
            $unitPriceStr = number_format((float) $unitPriceRaw, 2, '.', '');
            $lineTotalStr = bcmul($quantityStr, $unitPriceStr, 2);

            $subtotal = bcadd($subtotal, $lineTotalStr, 2);

            $resolvedItems[] = [
                'pricing_service_id' => $catalogService?->id,
                'service_name' => $serviceName,
                'service_code' => $serviceCode,
                'billing_type' => $billingType,
                'description' => $description,
                'deliverables' => $deliverables,
                'quantity' => $quantityStr,
                'unit_price' => $unitPriceStr,
                'line_total' => $lineTotalStr,
                'sort_order' => $index,
            ];
        }

        $discountValStr = number_format(max(0, (float) $discountValInput), 2, '.', '');
        $discountAmount = '0.00';

        if ($discountType === DiscountType::PERCENTAGE && bccomp($discountValStr, '0.00', 2) === 1) {
            $discountAmount = bcmul($subtotal, bcdiv($discountValStr, '100', 6), 2);
        } elseif ($discountType === DiscountType::FIXED && bccomp($discountValStr, '0.00', 2) === 1) {
            $discountAmount = bccomp($discountValStr, $subtotal, 2) === 1 ? $subtotal : $discountValStr;
        } else {
            $discountValStr = '0.00';
        }

        $afterDiscount = bcsub($subtotal, $discountAmount, 2);
        if (bccomp($afterDiscount, '0.00', 2) === -1) {
            $afterDiscount = '0.00';
        }

        $taxRateStr = number_format(max(0, min(100, (float) $taxRateInput)), 2, '.', '');
        $taxAmount = bccomp($taxRateStr, '0.00', 2) === 1
            ? bcmul($afterDiscount, bcdiv($taxRateStr, '100', 6), 2)
            : '0.00';

        $totalAmount = bcadd($afterDiscount, $taxAmount, 2);

        return [
            $resolvedItems,
            [
                'subtotal' => $subtotal,
                'discount_type' => $discountType->value,
                'discount_value' => $discountValStr,
                'discount_amount' => $discountAmount,
                'tax_rate' => $taxRateStr,
                'tax_amount' => $taxAmount,
                'total_amount' => $totalAmount,
            ],
        ];
    }

    private function syncItems(Quotation $quotation, array $items): void
    {
        $quotation->items()->delete();
        foreach ($items as $item) {
            $quotation->items()->create($item);
        }
    }

    private function generateDocumentNumber(DocumentType $docType): string
    {
        $prefix = $docType->prefix();
        $yearMonth = date('Ym');
        $pattern = "{$prefix}-{$yearMonth}-%";

        $lastNumber = Quotation::withTrashed()
            ->where('quotation_number', 'like', $pattern)
            ->orderByDesc('quotation_number')
            ->lockForUpdate()
            ->value('quotation_number');

        $nextSeq = 1;
        if ($lastNumber) {
            $parts = explode('-', $lastNumber);
            $lastSeq = (int) end($parts);
            $nextSeq = $lastSeq + 1;
        }

        do {
            $candidate = sprintf('%s-%s-%05d', $prefix, $yearMonth, $nextSeq);
            $exists = Quotation::withTrashed()->where('quotation_number', $candidate)->exists();
            $nextSeq++;
        } while ($exists);

        return $candidate;
    }
}
