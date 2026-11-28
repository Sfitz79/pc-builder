<?php

namespace App\Services;

/** Exact supplier-subset search: three suppliers means only seven combinations. */
class SupplierSourcingService
{
    public function quote(array $components, array $offers, ?int $timestamp = null): array
    {
        $timestamp ??= time();
        $choices = [];
        foreach ($components as $key => $component) {
            $id = (int) ($component['id'] ?? 0);
            $choices[$key] = [];
            foreach ($offers[$id] ?? [] as $offer) {
                $asOf = strtotime($offer['as_of'] ?? '') ?: 0;
                if (! in_array($offer['supplier'] ?? '', SupplierFeedService::SUPPLIERS, true)
                    || ! ($offer['in_stock'] ?? false) || ($offer['stock'] ?? 0) < 1
                    || ($offer['price'] ?? 0) <= 0 || $asOf > $timestamp || $timestamp - $asOf > 7 * 86400) {
                    continue;
                }
                $choices[$key][] = $offer;
            }
            // Unmatched catalogue parts retain their existing retail price.
            // Supplier imports never overwrite this independent retail fallback.
            if ($choices[$key] === []) {
                $choices[$key][] = ['supplier' => null, 'price' => (float) $component['price']];
            }
        }
        $best = null;
        for ($mask = 0; $mask < 8; $mask++) {
            $selected = [];
            $suppliers = [];
            foreach ($choices as $key => $options) {
                $eligible = array_values(array_filter($options, function ($offer) use ($mask) {
                    $index = array_search($offer['supplier'], SupplierFeedService::SUPPLIERS, true);
                    return $offer['supplier'] === null || ($index !== false && ($mask & (1 << $index)) !== 0);
                }));
                if ($eligible === []) {
                    continue 2;
                }
                usort($eligible, fn ($a, $b) => $a['price'] <=> $b['price']);
                $selected[$key] = $eligible[0];
                if ($eligible[0]['supplier'] !== null) {
                    $suppliers[$eligible[0]['supplier']] = true;
                }
            }
            // Inbound supplier freight is covered by the existing build/delivery allowance.
            $delivery = 0.0;
            $total = round(array_sum(array_column($selected, 'price')) + $delivery, 2);
            if ($best === null || $total < $best['total']) {
                $best = ['total' => $total, 'delivery' => $delivery, 'suppliers' => array_keys($suppliers), 'selected' => $selected];
            }
        }
        return $best;
    }

    public function storedOffers(): array
    {
        if (! config('supplier_feeds.snapshot_path')
            && \Illuminate\Support\Facades\Schema::hasTable('supplier_feed_snapshots')) {
            $payload = \Illuminate\Support\Facades\DB::table('supplier_feed_snapshots')->where('name', 'active')->value('payload');
            if ($payload !== null) {
                return json_decode($payload, true, 512, JSON_THROW_ON_ERROR)['offers'];
            }
        }
        $path = self::snapshotPath();
        if (! is_file($path)) {
            return [];
        }
        return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)['offers'];
    }

    public static function snapshotPath(): string
    {
        return config('supplier_feeds.snapshot_path') ?: storage_path(app()->environment('testing')
            ? 'framework/testing/supplier-offers.json'
            : 'app/private/supplier-offers.json');
    }
}
