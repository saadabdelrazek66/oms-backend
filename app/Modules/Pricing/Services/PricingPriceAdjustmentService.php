<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Pricing\Enums\PriceAdjustmentType;
use App\Modules\Pricing\Enums\RoundingMode;
use App\Modules\Pricing\Models\PricingAdjustmentLog;
use App\Modules\Pricing\Models\PricingService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PricingPriceAdjustmentService
{
    public function __construct(
        protected PricingCatalogService $catalogService
    ) {}

    public function preview(array $data): array
    {
        $services = $this->resolveTargetServices($data, false);

        if ($services->isEmpty()) {
            throw ValidationException::withMessages([
                'scope_type' => ['لا توجد خدمات مطابقة للنطاق المحدد لتطبيق التعديل عليها.'],
            ]);
        }

        $type = PriceAdjustmentType::from((string) $data['adjustment_type']);
        $value = number_format((float) $data['adjustment_value'], 2, '.', '');
        $rounding = RoundingMode::tryFrom((string) ($data['rounding_mode'] ?? 'none')) ?? RoundingMode::NONE;

        return $this->computeAdjustmentPlan($services, $type, $value, $rounding);
    }

    public function apply(array $data, ?int $userId = null): array
    {
        return DB::transaction(function () use ($data, $userId) {
            $services = $this->resolveTargetServices($data, true);

            if ($services->isEmpty()) {
                throw ValidationException::withMessages([
                    'scope_type' => ['لا توجد خدمات مطابقة للنطاق المحدد لتطبيق التعديل عليها.'],
                ]);
            }

            $type = PriceAdjustmentType::from((string) $data['adjustment_type']);
            $value = number_format((float) $data['adjustment_value'], 2, '.', '');
            $rounding = RoundingMode::tryFrom((string) ($data['rounding_mode'] ?? 'none')) ?? RoundingMode::NONE;

            $plan = $this->computeAdjustmentPlan($services, $type, $value, $rounding);

            $snapshot = [];
            foreach ($services as $idx => $service) {
                $item = $plan['items'][$idx];
                $newPrice = $item['new_price_decimal'];

                if (bccomp($newPrice, $item['old_price_decimal'], 2) !== 0) {
                    $service->unit_price = $newPrice;
                    $service->updated_by = $userId;
                    $service->save();
                }

                $snapshot[] = [
                    'service_id' => $service->id,
                    'code' => $service->code,
                    'name' => $service->name,
                    'currency' => $service->currency,
                    'old_price' => (float) $item['old_price'],
                    'new_price' => (float) $item['new_price'],
                    'diff' => (float) $item['diff'],
                ];
            }

            $log = PricingAdjustmentLog::create([
                'adjustment_type' => $type->value,
                'adjustment_value' => $value,
                'rounding_mode' => $rounding->value,
                'scope_type' => $data['scope_type'],
                'category_id' => $data['scope_type'] === 'category' ? (int) $data['category_id'] : null,
                'affected_count' => count($snapshot),
                'reason' => $data['reason'] ?? null,
                'changes_snapshot' => $snapshot,
                'created_by' => $userId,
            ]);

            $this->catalogService->clearCache();

            $causer = $userId ? \App\Models\User::find($userId) : auth()->user();
            if ($causer) {
                activity('PricingAdjustment')
                    ->causedBy($causer)
                    ->performedOn($log)
                    ->log("تنفيذ تعديل جماعي لأسعار ({$log->affected_count}) خدمة: {$type->labelAr()} بقيمة {$value}");
            }

            return [
                'log_id' => $log->id,
                'affected_count' => $log->affected_count,
                'summary' => $plan['summary'],
                'items' => $plan['items'],
            ];
        });
    }

    public function listLogs(int $perPage = 15): LengthAwarePaginator
    {
        return PricingAdjustmentLog::with([
            'category:id,name',
            'creator:id,name',
        ])
            ->latest('id')
            ->paginate(min(max($perPage, 5), 50));
    }

    protected function resolveTargetServices(array $data, bool $lockForUpdate): Collection
    {
        $query = PricingService::query()
            ->unarchived()
            ->with('category:id,name')
            ->ordered();

        if (!filter_var($data['include_inactive'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->active();
        }

        if (!empty($data['currency'])) {
            $query->where('currency', strtoupper((string) $data['currency']));
        }

        $scope = (string) ($data['scope_type'] ?? 'all');
        if ($scope === 'category') {
            $query->where('category_id', (int) $data['category_id']);
        } elseif ($scope === 'selected') {
            $query->whereIn('id', array_map('intval', $data['service_ids'] ?? []));
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    protected function computeAdjustmentPlan(
        Collection $services,
        PriceAdjustmentType $type,
        string $value,
        RoundingMode $rounding
    ): array {
        $items = [];
        $invalidServices = [];
        $changedCount = 0;

        foreach ($services as $service) {
            $oldPriceStr = number_format((float) $service->unit_price, 2, '.', '');
            $newPriceStr = $this->calculateAdjustedPrice($oldPriceStr, $type, $value, $rounding);

            if (bccomp($newPriceStr, '0.00', 2) <= 0) {
                $invalidServices[] = $service->name;
            }

            $diffStr = bcsub($newPriceStr, $oldPriceStr, 2);
            $diffPct = bccomp($oldPriceStr, '0.00', 2) > 0
                ? round(((float) $diffStr / (float) $oldPriceStr) * 100, 2)
                : 0.0;

            if (bccomp($diffStr, '0.00', 2) !== 0) {
                $changedCount++;
            }

            $items[] = [
                'id' => $service->id,
                'code' => $service->code,
                'name' => $service->name,
                'category_name' => $service->category?->name,
                'currency' => $service->currency ?: 'EGP',
                'old_price' => (float) $oldPriceStr,
                'old_price_decimal' => $oldPriceStr,
                'new_price' => (float) $newPriceStr,
                'new_price_decimal' => $newPriceStr,
                'diff' => (float) $diffStr,
                'diff_decimal' => $diffStr,
                'diff_percentage' => $diffPct,
            ];
        }

        if (!empty($invalidServices)) {
            $sampleNames = implode('، ', array_slice($invalidServices, 0, 3));
            throw ValidationException::withMessages([
                'adjustment_value' => ["لا يمكن تطبيق التعديل لأن السعر الجديد سيصبح صفراً أو سالباً للخدمات التالية: {$sampleNames}."],
            ]);
        }

        return [
            'items' => $items,
            'summary' => [
                'affected_count' => count($items),
                'changed_count' => $changedCount,
                'adjustment_type' => $type->value,
                'adjustment_type_label' => $type->labelAr(),
                'adjustment_value' => (float) $value,
                'rounding_mode' => $rounding->value,
                'rounding_mode_label' => $rounding->labelAr(),
            ],
        ];
    }

    public function calculateAdjustedPrice(
        string $currentPrice,
        PriceAdjustmentType $type,
        string $value,
        RoundingMode $rounding
    ): string {
        $raw = match ($type) {
            PriceAdjustmentType::PERCENTAGE_INCREASE => bcmul(
                $currentPrice,
                bcadd('1', bcdiv($value, '100', 6), 6),
                4
            ),
            PriceAdjustmentType::PERCENTAGE_DECREASE => bcmul(
                $currentPrice,
                bcsub('1', bcdiv($value, '100', 6), 6),
                4
            ),
            PriceAdjustmentType::FIXED_INCREASE => bcadd($currentPrice, $value, 2),
            PriceAdjustmentType::FIXED_DECREASE => bcsub($currentPrice, $value, 2),
        };

        $step = $rounding->step();
        if ($step > 0) {
            $rounded = round(((float) $raw) / $step) * $step;
            return number_format($rounded, 2, '.', '');
        }

        return number_format(round((float) $raw, 2), 2, '.', '');
    }
}
