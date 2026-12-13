<?php

namespace App\Modules\Pricing\Services;

use App\Modules\Pricing\Enums\ServiceBillingType;
use App\Modules\Pricing\Models\PricingCategory;
use App\Modules\Pricing\Models\PricingService;
use App\Services\SettingService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PricingCatalogService
{
    public function listCategories(bool $activeOnly = false): Collection
    {
        if (!$activeOnly) {
            return PricingCategory::withCount('services')->ordered()->get();
        }

        $cacheKey = (string) config('pricing.cache.categories_key', 'pricing_active_categories_v1');
        $ttl = (int) config('pricing.cache.ttl_seconds', 3600);

        return Cache::remember($cacheKey, $ttl, function () {
            return PricingCategory::active()->withCount('services')->ordered()->get();
        });
    }

    public function createCategory(array $data): PricingCategory
    {
        return DB::transaction(function () use ($data) {
            $slug = $this->generateUniqueCategorySlug($data['name']);

            $category = PricingCategory::create([
                'name' => trim($data['name']),
                'slug' => $slug,
                'color' => $data['color'] ?? '#0f172a',
                'description' => $data['description'] ?? null,
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            ]);

            $this->clearCache();

            return $category->loadCount('services');
        });
    }

    public function updateCategory(PricingCategory $category, array $data): PricingCategory
    {
        return DB::transaction(function () use ($category, $data) {
            $update = [];
            if (array_key_exists('name', $data)) {
                $update['name'] = trim($data['name']);
            }
            if (array_key_exists('color', $data)) {
                $update['color'] = $data['color'] ?: '#0f172a';
            }
            if (array_key_exists('description', $data)) {
                $update['description'] = $data['description'];
            }
            if (array_key_exists('sort_order', $data)) {
                $update['sort_order'] = (int) ($data['sort_order'] ?? 0);
            }
            if (array_key_exists('is_active', $data)) {
                $update['is_active'] = (bool) $data['is_active'];
            }

            if (!empty($update)) {
                $category->update($update);
                $this->clearCache();
            }

            return $category->fresh()->loadCount('services');
        });
    }

    public function deleteCategory(PricingCategory $category): void
    {
        if ($category->services()->exists()) {
            throw ValidationException::withMessages([
                'category' => ['لا يمكن حذف التصنيف لوجود خدمات مسجلة تحته. يمكنك نقل الخدمات أو تعطيل التصنيف بدلاً من الحذف.'],
            ]);
        }

        $category->delete();
        $this->clearCache();
    }

    /**
     * @return array{paginator: LengthAwarePaginator, summary: array<string, int>}
     */
    public function listServices(array $filters = []): array
    {
        $selectColumns = [
            'id',
            'category_id',
            'code',
            'name',
            'summary',
            'deliverables',
            'billing_type',
            'unit_price',
            'currency',
            'is_active',
            'sort_order',
            'created_by',
            'created_at',
            'updated_at',
        ];

        $query = PricingService::query()
            ->unarchived()
            ->select($selectColumns)
            ->with([
                'category:id,name,color',
                'creator:id,name',
            ])
            ->ordered()
            ->orderByDesc('id');

        if (!empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('summary', 'like', "%{$search}%");
            });
        }

        if (!empty($filters['category_id'])) {
            $query->where('category_id', (int) $filters['category_id']);
        }

        if (!empty($filters['billing_type'])) {
            $query->where('billing_type', $filters['billing_type']);
        }

        if (!empty($filters['currency'])) {
            $query->where('currency', strtoupper((string) $filters['currency']));
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== 'all' && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }

        $perPage = min(max((int) ($filters['per_page'] ?? 24), 5), 100);
        $paginator = $query->paginate($perPage);

        $stats = PricingService::query()
            ->unarchived()
            ->selectRaw('COUNT(*) as total_count, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count')
            ->first();

        return [
            'paginator' => $paginator,
            'summary' => [
                'total_services' => (int) ($stats->total_count ?? 0),
                'active_services' => (int) ($stats->active_count ?? 0),
                'inactive_services' => max(0, (int) ($stats->total_count ?? 0) - (int) ($stats->active_count ?? 0)),
                'categories_count' => PricingCategory::active()->count(),
            ],
        ];
    }

    /**
     * Cached lightweight options payload for Quotation Builder dropdowns/selectors.
     */
    public function getServiceOptions(): array
    {
        $cacheKey = (string) config('pricing.cache.options_key', 'pricing_service_options_v1');
        $ttl = (int) config('pricing.cache.ttl_seconds', 3600);

        return Cache::remember($cacheKey, $ttl, function () {
            return PricingService::query()
                ->select(['id', 'category_id', 'code', 'name', 'summary', 'deliverables', 'billing_type', 'unit_price', 'currency'])
                ->with(['category:id,name,color'])
                ->active()
                ->ordered()
                ->get()
                ->map(function (PricingService $s) {
                    $billingEnum = $s->billing_type instanceof ServiceBillingType
                        ? $s->billing_type
                        : ServiceBillingType::tryFrom((string) $s->billing_type);

                    return [
                        'id' => $s->id,
                        'category_id' => $s->category_id,
                        'category_name' => $s->category?->name,
                        'category_color' => $s->category?->color,
                        'code' => $s->code,
                        'name' => $s->name,
                        'summary' => $s->summary,
                        'deliverables' => is_array($s->deliverables) ? array_values($s->deliverables) : [],
                        'billing_type' => $billingEnum?->value ?? (string) $s->billing_type,
                        'billing_type_label' => $billingEnum?->labelAr() ?? (string) $s->billing_type,
                        'billing_unit_label' => $billingEnum?->unitLabelAr() ?? '',
                        'unit_price' => (float) $s->unit_price,
                        'currency' => $s->currency ?: 'EGP',
                    ];
                })
                ->values()
                ->all();
        });
    }

    public function createService(array $data, ?int $userId = null): PricingService
    {
        return DB::transaction(function () use ($data, $userId) {
            $defaultCurrency = (string) SettingService::get('default_currency', config('pricing.defaults.currency', 'EGP'));
            $code = !empty($data['code']) ? strtoupper(trim((string) $data['code'])) : $this->generateUniqueServiceCode();

            $service = PricingService::create([
                'category_id' => $data['category_id'] ?? null,
                'code' => $code,
                'name' => trim((string) $data['name']),
                'summary' => $data['summary'] ?? null,
                'deliverables' => $this->normalizeDeliverables($data['deliverables'] ?? []),
                'billing_type' => $data['billing_type'],
                'unit_price' => number_format((float) $data['unit_price'], 2, '.', ''),
                'currency' => !empty($data['currency']) ? strtoupper((string) $data['currency']) : $defaultCurrency,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->clearCache();

            return $service->load(['category:id,name,color', 'creator:id,name']);
        });
    }

    public function updateService(PricingService $service, array $data, ?int $userId = null): PricingService
    {
        return DB::transaction(function () use ($service, $data, $userId) {
            $payload = ['updated_by' => $userId];

            if (array_key_exists('category_id', $data)) {
                $payload['category_id'] = $data['category_id'];
            }
            if (array_key_exists('code', $data)) {
                $payload['code'] = !empty($data['code'])
                    ? strtoupper(trim((string) $data['code']))
                    : ($service->code ?: $this->generateUniqueServiceCode());
            }
            if (array_key_exists('name', $data)) {
                $payload['name'] = trim((string) $data['name']);
            }
            if (array_key_exists('summary', $data)) {
                $payload['summary'] = $data['summary'];
            }
            if (array_key_exists('deliverables', $data)) {
                $payload['deliverables'] = $this->normalizeDeliverables($data['deliverables']);
            }
            if (array_key_exists('billing_type', $data)) {
                $payload['billing_type'] = $data['billing_type'];
            }
            if (array_key_exists('unit_price', $data)) {
                $payload['unit_price'] = number_format((float) $data['unit_price'], 2, '.', '');
            }
            if (array_key_exists('currency', $data) && !empty($data['currency'])) {
                $payload['currency'] = strtoupper((string) $data['currency']);
            }
            if (array_key_exists('is_active', $data)) {
                $payload['is_active'] = (bool) $data['is_active'];
            }
            if (array_key_exists('sort_order', $data)) {
                $payload['sort_order'] = (int) ($data['sort_order'] ?? 0);
            }

            $service->update($payload);
            $this->clearCache();

            return $service->fresh(['category:id,name,color', 'creator:id,name']);
        });
    }

    public function deleteService(PricingService $service): void
    {
        $service->delete();
        $this->clearCache();
    }

    public function clearCache(): void
    {
        Cache::forget((string) config('pricing.cache.catalog_key', 'pricing_active_catalog_v1'));
        Cache::forget((string) config('pricing.cache.options_key', 'pricing_service_options_v1'));
        Cache::forget((string) config('pricing.cache.categories_key', 'pricing_active_categories_v1'));
    }

    private function normalizeDeliverables(array $deliverables): array
    {
        return array_values(array_filter(
            array_map(fn ($item) => is_string($item) ? trim($item) : '', $deliverables),
            fn ($item) => $item !== ''
        ));
    }

    private function generateUniqueCategorySlug(string $name): string
    {
        $base = Str::slug($name);
        if ($base === '') {
            $base = 'cat-' . substr(md5($name), 0, 8);
        }

        $slug = $base;
        $counter = 1;
        while (PricingCategory::withTrashed()->where('slug', $slug)->exists()) {
            $slug = "{$base}-{$counter}";
            $counter++;
        }

        return $slug;
    }

    private function generateUniqueServiceCode(): string
    {
        $lastId = (int) PricingService::withTrashed()->max('id');
        $seq = $lastId + 1;

        do {
            $candidate = 'SRV-' . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
            $exists = PricingService::withTrashed()->where('code', $candidate)->exists();
            $seq++;
        } while ($exists);

        return $candidate;
    }
}
