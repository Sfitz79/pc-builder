<?php

namespace App\Console\Commands;

use App\Models\Component;
use App\Services\PcppPriceService;
use Illuminate\Console\Command;
use RuntimeException;

class ExportRetailerPriceFeeds extends Command
{
    private const PCPP_CRAWL_DELAY_SECONDS = 60;

    private const RETAILERS = [
        'scan' => ['scan', 'scancouk', 'scanco'],
        'box' => ['box', 'boxcouk'],
        'ccl' => ['ccl', 'cclonline', 'cclonlinecom'],
        'moreco' => ['moreco', 'morethanpc'],
        'overclockers' => ['overclockers', 'overclockerscouk', 'ocuk'],
    ];

    private const RETAILER_HOSTS = [
        'scan' => ['scan.co.uk'],
        'box' => ['box.co.uk'],
        'ccl' => ['cclonline.com'],
        'moreco' => ['morethanpc.co.uk', 'morethanpc.com'],
        'overclockers' => ['overclockers.co.uk'],
    ];

    protected $signature = 'prices:export-retailer-feeds
        {--directory= : Defaults to Price Feeds in the project root}
        {--limit=0 : Cap product pages for a controlled run (0 = all)}
        {--byparr= : Byparr /v1 URL, overriding BYPARR_URL}
        {--dry-run : Fetch and report without replacing CSV files}';

    protected $description = 'Export read-only PCPartPicker and retailer price evidence to separate CSV feeds';

    public function handle(): int
    {
        $pcpp = $this->option('byparr') !== null
            ? app()->makeWith(PcppPriceService::class, ['byparrUrl' => $this->option('byparr')])
            : app(PcppPriceService::class);

        if (! $pcpp->configured()) {
            $this->error('No Byparr or ScraperAPI price lane is configured.');

            return self::FAILURE;
        }

        $query = Component::query()
            ->where('active', true)
            ->whereNotNull('source_url')
            ->where('source_url', 'like', '%pcpartpicker.com/product/%')
            ->orderBy('id');

        $limit = (int) $this->option('limit');
        if ($limit < 0) {
            $this->error('--limit must be zero or a positive integer.');

            return self::FAILURE;
        }
        if ($limit > 0) {
            $query->limit($limit);
        }

        $components = $query->get(['id', 'name', 'sku', 'mpn', 'source_url']);
        if ($components->isEmpty()) {
            $this->error('No active components have PCPartPicker product URLs; no feed files were changed.');

            return self::FAILURE;
        }

        $this->line('Lane: '.$pcpp->laneDescription());
        $this->line('PCPartPicker product pages: '.$components->count());
        $this->line('Crawl delay: '.self::PCPP_CRAWL_DELAY_SECONDS.' seconds between PCPartPicker pages');
        $this->line('Mode: '.($this->option('dry-run') ? 'DRY RUN' : 'write CSV files only; database is read-only'));

        $csvRows = ['pcpp' => []];
        foreach (array_keys(self::RETAILERS) as $retailer) {
            $csvRows[$retailer] = [];
        }
        $seenUrls = [];

        foreach ($components as $index => $component) {
            $url = trim((string) $component->source_url);
            if (! $pcpp->supports($url)) {
                $this->error("Component {$component->id} has an unsupported product URL; no feed files were changed.");

                return self::FAILURE;
            }
            if (isset($seenUrls[$url])) {
                continue;
            }
            $seenUrls[$url] = true;

            if ($index > 0) {
                sleep(self::PCPP_CRAWL_DELAY_SECONDS);
            }

            try {
                $html = $pcpp->fetchHtml($url);
            } catch (\Throwable $e) {
                $this->error("PCPartPicker fetch failed for component {$component->id}: ".$e->getMessage());
                $this->error('Existing CSV files were preserved.');

                return self::FAILURE;
            }

            $offers = $pcpp->extractRows($html);
            if ($offers === []) {
                $this->error("PCPartPicker returned no parsable retailer offers for component {$component->id}.");
                $this->error('Existing CSV files were preserved.');

                return self::FAILURE;
            }

            foreach ($offers as $offer) {
                $merchantKey = PcppPriceService::normaliseMerchant($offer['merchant'] ?? null);
                $retailer = $this->retailerFor($merchantKey);
                if ($retailer === null) {
                    continue;
                }

                $row = $this->feedRow($component, $url, $offer, $retailer, $pcpp);
                $csvRows['pcpp'][] = array_replace($row, ['source' => 'pcpartpicker']);
                $csvRows[$retailer][] = $row;
            }

            $this->line(sprintf('  %s: %d offers', $component->name, count($offers)));
        }

        $empty = [];
        foreach ($csvRows as $source => $rows) {
            if ($rows === []) {
                $empty[] = $source;
            }
        }

        if ($this->option('dry-run')) {
            foreach ($csvRows as $source => $rows) {
                $this->line(sprintf('%-14s %d rows%s', $source, count($rows), $this->statusSummary($rows)));
            }
            $this->line('DRY RUN - no files were written.');

            return self::SUCCESS;
        }

        $directory = $this->option('directory') ?: base_path('Price Feeds');
        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            $this->error("Cannot create feed directory: {$directory}");

            return self::FAILURE;
        }

        $asOf = gmdate('c');
        $manifest = [
            'as_of' => $asOf,
            'source' => 'PCPartPicker UK pages; retailer stock is confirmed against the linked merchant page where possible',
            'scope' => 'Active components with a supported PCPartPicker product URL',
            'products' => count($seenUrls),
            'vat_inclusive' => true,
            'delivery_included' => true,
            'crawl_delay_seconds' => self::PCPP_CRAWL_DELAY_SECONDS,
            'empty_sources' => $empty,
            'files' => [],
        ];

        try {
            foreach ($csvRows as $source => $rows) {
                $name = $source === 'pcpp' ? 'pcpartpicker_prices.csv' : $source.'_prices.csv';
                $path = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$name;
                $this->atomicWrite($path, $this->csv($rows));
                $manifest['files'][$name] = ['rows' => count($rows), 'as_of' => $asOf];
            }
            $this->atomicWrite(
                rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'retailer-price-feed-manifest.json',
                json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL
            );
        } catch (\Throwable $e) {
            $this->error('Feed export failed: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($manifest['files'] as $name => $details) {
            $source = $name === 'pcpartpicker_prices.csv' ? 'pcpp' : str_replace('_prices.csv', '', $name);
            $this->line(sprintf('%-32s %d rows%s', $name, $details['rows'], $this->statusSummary($csvRows[$source] ?? [])));
        }
        if ($empty !== []) {
            $this->warn('No offers were available for: '.implode(', ', $empty).'. Their CSVs contain headers only; see retailer-price-feed-manifest.json.');
        }
        $this->info('CSV feeds written; no catalogue prices or database rows were changed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $offer
     * @return array<string, mixed>
     */
    private function feedRow(Component $component, string $sourceUrl, array $offer, string $retailer, PcppPriceService $pcpp): array
    {
        $merchantUrl = $offer['merchant_url'] ?? null;
        $stockStatus = ! empty($offer['in_stock']) ? 'pcpp_in_stock_unverified' : 'pcpp_out_of_stock';

        if ($retailer !== null && ! empty($offer['in_stock'])) {
            if (! $this->hostMatches($merchantUrl, self::RETAILER_HOSTS[$retailer])) {
                $stockStatus = 'unverified_merchant_host';
            } else {
                $check = $pcpp->confirmAtMerchant($merchantUrl, (string) ($offer['merchant'] ?? $retailer));
                $stockStatus = $check['confirmed'] ? 'confirmed_in_stock' : 'not_confirmed';
            }
        }

        return [
            'source' => $retailer ?? 'pcpartpicker',
            'component_id' => $component->id,
            'sku' => (string) ($component->sku ?? ''),
            'mpn' => (string) ($component->mpn ?? ''),
            'product_name' => (string) $component->name,
            'price_gbp' => number_format((float) $offer['price'], 2, '.', ''),
            'currency' => 'GBP',
            'vat_inclusive' => 'true',
            'delivery_included' => 'true',
            'in_stock' => $stockStatus === 'confirmed_in_stock' ? 'true' : 'false',
            'stock_status' => $stockStatus,
            'merchant' => (string) ($offer['merchant'] ?? ''),
            'product_url' => (string) ($merchantUrl ?? ''),
            'pcpp_product_url' => $sourceUrl,
            'as_of' => gmdate('c'),
        ];
    }

    private function retailerFor(string $merchantKey): ?string
    {
        foreach (self::RETAILERS as $retailer => $keys) {
            if (in_array($merchantKey, $keys, true)) {
                return $retailer;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function statusSummary(array $rows): string
    {
        if ($rows === []) {
            return ' (no matching offers)';
        }
        $counts = [];
        foreach ($rows as $row) {
            $status = (string) ($row['stock_status'] ?? 'unknown');
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        ksort($counts);

        return ' ('.implode(', ', array_map(
            fn ($status, $count) => $status.': '.$count,
            array_keys($counts),
            array_values($counts)
        )).')';
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    private function hostMatches(?string $url, array $allowedHosts): bool
    {
        if (! is_string($url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        foreach ($allowedHosts as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function csv(array $rows): string
    {
        $headers = [
            'source', 'component_id', 'sku', 'mpn', 'product_name', 'price_gbp',
            'currency', 'vat_inclusive', 'delivery_included', 'in_stock',
            'stock_status', 'merchant', 'product_url', 'pcpp_product_url', 'as_of',
        ];
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new RuntimeException('Could not allocate a CSV buffer.');
        }
        fputcsv($stream, $headers);
        foreach ($rows as $row) {
            fputcsv($stream, array_map(fn ($header) => $row[$header] ?? '', $headers));
        }
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);
        if (! is_string($contents)) {
            throw new RuntimeException('Could not read the generated CSV buffer.');
        }

        return $contents;
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $temp = tempnam(dirname($path), 'retailer-feed-');
        if ($temp === false) {
            throw new RuntimeException('Could not create a temporary feed file.');
        }
        try {
            if (file_put_contents($temp, $contents, LOCK_EX) === false || ! rename($temp, $path)) {
                throw new RuntimeException('Could not replace '.$path);
            }
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
