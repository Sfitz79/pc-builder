<?php

namespace App\Console\Commands;

use App\Models\Component;
use App\Services\PcppPriceService;
use App\Services\RetailerPriceScrapeService;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Collect retailer price evidence for every active component.
 *
 * This command is deliberately read-only against the database. The CSV files
 * it writes are evidence feeds for review/ingest, never a price write path.
 */
class ScrapeRetailerPriceFeeds extends Command
{
    private const FILE_NAMES = [
        'pcpp' => 'pcpartpicker_prices.csv',
        'awd_it' => 'awd_it_prices.csv',
    ];

    protected $signature = 'prices:scrape-retailer-feeds
        {--directory= : Defaults to Price Feeds in the project root}
        {--checkpoint= : Checkpoint path, defaults under storage/app/private}
        {--resume : Continue from an existing checkpoint instead of starting fresh}
        {--checkpoint-every=1 : Save the checkpoint after this many completed tasks}
        {--retailer= : Comma-separated subset of pcpp,box,moreco,amazon,ccl,awd_it,overclockers,scan}
        {--limit=0 : Cap components for a controlled run (0 = all)}
        {--offset=0 : Skip this many components before applying --limit}
        {--max-requests=0 : Stop after this many HTTP requests (0 = unlimited)}
        {--delay=1.5 : Seconds between requests to non-PCPartPicker hosts}
        {--pcpp-delay=60 : Seconds between PCPartPicker requests (published crawl delay)}
        {--byparr= : Byparr /v1 URL, overriding BYPARR_URL}
        {--skip-confirm : Dry-run only: do not fetch merchant pages to confirm stock}
        {--dry-run : Fetch and report without replacing CSV files or the checkpoint}';

    protected $description = 'Search every active component across UK retailers and write read-only price feed CSVs';

    private array $lastRequestAt = [];

    private int $requests = 0;

    private bool $limitReached = false;

    private bool $skipConfirm = false;

    private float $delay = 1.5;

    private float $pcppDelay = 60.0;

    private int $maxRequests = 0;

    public function __construct(
        private RetailerPriceScrapeService $scraper,
        private PcppPriceService $pcpp
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $byparr = $this->option('byparr');
        if ($byparr !== null) {
            $this->pcpp = app()->makeWith(PcppPriceService::class, ['byparrUrl' => $byparr]);
            $this->scraper = new RetailerPriceScrapeService($this->pcpp);
        }

        if (! $this->pcpp->configured()) {
            $this->error('No Byparr or ScraperAPI price lane is configured.');

            return self::FAILURE;
        }

        $this->skipConfirm = (bool) $this->option('skip-confirm');
        if ($this->skipConfirm && ! $this->option('dry-run')) {
            $this->error('--skip-confirm is only allowed with --dry-run.');

            return self::FAILURE;
        }

        $this->delay = $this->floatOption('delay', 0.0);
        $this->pcppDelay = $this->floatOption('pcpp-delay', 0.0);
        $this->maxRequests = $this->intOption('max-requests', 0);
        $checkpointEvery = $this->intOption('checkpoint-every', 1);
        $offset = $this->intOption('offset', 0);
        $limit = $this->intOption('limit', 0);
        if ($this->delay < 0 || $this->pcppDelay < 0 || $checkpointEvery < 1 || $offset < 0 || $limit < 0 || $this->maxRequests < 0) {
            $this->error('Numeric options must be zero or positive; --checkpoint-every must be at least 1.');

            return self::FAILURE;
        }

        try {
            $retailers = $this->scraper->retailerKeys($this->listOption($this->option('retailer')));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        // PCPartPicker's offer table can cover several requested retailers at
        // once, so do it first and skip duplicate direct searches afterwards.
        usort($retailers, static fn (string $a, string $b): int => $a === 'pcpp' ? -1 : ($b === 'pcpp' ? 1 : 0));

        $baseQuery = Component::query()->where('active', true)->with('category');
        $totalActive = (clone $baseQuery)->count();
        $query = (clone $baseQuery)->orderBy('id');
        if ($offset > 0) {
            $query->skip($offset);
        }
        if ($limit > 0) {
            $query->take($limit);
        }
        $components = $query->get();
        if ($components->isEmpty()) {
            $this->error('No active components matched the requested offset/limit; no feed files were changed.');

            return self::FAILURE;
        }

        $nameCounts = [];
        foreach ((clone $baseQuery)->pluck('name') as $catalogueName) {
            $key = $this->scraper->normaliseName((string) $catalogueName);
            if ($key !== '') {
                $nameCounts[$key] = ($nameCounts[$key] ?? 0) + 1;
            }
        }
        $this->scraper->setAmbiguousNames(array_keys(array_filter(
            $nameCounts,
            static fn (int $count): bool => $count > 1
        )));

        $directory = $this->option('directory') ?: base_path('Price Feeds');
        $checkpointPath = $this->option('checkpoint') ?: base_path('storage/app/private/retailer-feed-scrape/checkpoint.json');
        $resume = (bool) $this->option('resume');
        if (is_file($checkpointPath) && ! $resume) {
            $this->error('Checkpoint already exists: '.$checkpointPath.' Use --resume to continue it, or choose another path.');

            return self::FAILURE;
        }
        if ($resume && ! is_file($checkpointPath)) {
            $this->error('Checkpoint not found: '.$checkpointPath);

            return self::FAILURE;
        }

        $checkpoint = $resume ? $this->readJson($checkpointPath) : [
            'version' => 1,
            'created_at' => gmdate('c'),
            'retailers' => $retailers,
            'tasks' => [],
        ];
        if (! isset($checkpoint['tasks']) || ! is_array($checkpoint['tasks'])) {
            $this->error('Checkpoint is missing its tasks map.');

            return self::FAILURE;
        }
        if ($resume) {
            $checkpointRetailers = $checkpoint['retailers'] ?? null;
            if (! is_array($checkpointRetailers)
                || array_diff($checkpointRetailers, $retailers) !== []
            ) {
                $this->error('Checkpoint contains retailers that are not in this run. Resume with a superset of the original --retailer list.');

                return self::FAILURE;
            }
            // Allow a narrower first pass (for example direct retailers) to be
            // resumed later with PCPartPicker added.
            $checkpoint['retailers'] = $retailers;
        }
        if ($resume) {
            // A task stopped only because the request budget ran out is not
            // finished work. Drop it so the resumed pass actually attempts it.
            $checkpoint['tasks'] = array_filter(
                $checkpoint['tasks'],
                static fn ($task): bool => ! is_array($task) || ($task['status'] ?? '') !== 'skipped_no_budget'
            );
        }

        $this->line('Lane: '.$this->pcpp->laneDescription());
        $this->line(sprintf(
            'Active components: %d; selected: %d (offset %d, limit %d)',
            $totalActive,
            $components->count(),
            $offset,
            $limit > 0 ? $limit : 0
        ));
        $this->line('Retailers: '.implode(', ', $retailers));
        $this->line(sprintf('Delays: PCPartPicker %.1fs, other hosts %.1fs', $this->pcppDelay, $this->delay));
        $this->line('Mode: '.($this->option('dry-run') ? 'DRY RUN' : 'CSV and checkpoint writes only; database is read-only'));
        if ($this->maxRequests > 0) {
            $this->line('Request budget: '.$this->maxRequests);
        }

        $completed = 0;
        $expected = $components->count() * count($retailers);
        foreach ($components as $index => $component) {
            foreach ($retailers as $retailer) {
                $key = $retailer.':'.$component->id;
                if (isset($checkpoint['tasks'][$key])) {
                    continue;
                }
                if ($this->limitReached) {
                    $checkpoint['tasks'][$key] = $this->task($retailer, 'skipped_no_budget', [], [[
                        'status' => 'skipped_no_budget',
                        'message' => 'Request budget exhausted; resume to complete this task.',
                        'url' => '',
                    ]]);
                    continue;
                }

                $task = $this->scrapeTask($component, $retailer, $retailers, $checkpoint);
                $checkpoint['tasks'][$key] = $task;
                $completed++;

                if (! $this->option('dry-run') && $completed % $checkpointEvery === 0) {
                    $this->writeJson($checkpointPath, $checkpoint);
                }
            }

            if ($index % 10 === 0 || $index === $components->count() - 1) {
                $this->line(sprintf(
                    '  %d/%d components, %d requests, %d tasks complete',
                    $index + 1,
                    $components->count(),
                    $this->requests,
                    count($checkpoint['tasks'])
                ));
            }
        }

        $selectedIds = $components->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $csvRows = $this->rowsFromCheckpoint($checkpoint, $retailers, $selectedIds);
        $failures = $this->failureCounts($checkpoint, $selectedIds);
        $empty = [];
        foreach ($retailers as $retailer) {
            if (($csvRows[$retailer] ?? []) === []) {
                $empty[] = $retailer;
            }
        }

        $manifest = [
            'as_of' => gmdate('c'),
            'source' => 'Retailer search results; stock is confirmed against the linked merchant page where possible',
            'scope' => 'All active catalogue components with fail-closed GTIN/MPN/name matching',
            'products' => $components->count(),
            'active_components' => $totalActive,
            'offset' => $offset,
            'limit' => $limit,
            'retailers' => $retailers,
            'vat_inclusive' => true,
            'delivery_included' => true,
            'crawl_delay_seconds' => (int) ceil($this->pcppDelay),
            'other_host_delay_seconds' => $this->delay,
            'requests_this_run' => $this->requests,
            'complete' => ! $this->limitReached && count($checkpoint['tasks']) >= $expected,
            'failures' => $failures,
            'empty_sources' => $empty,
            'files' => [],
        ];

        if ($this->option('dry-run')) {
            foreach ($retailers as $retailer) {
                $this->line(sprintf(
                    '%-14s %4d rows%s',
                    $retailer,
                    count($csvRows[$retailer] ?? []),
                    $this->statusSummary($csvRows[$retailer] ?? [])
                ));
            }
            $this->line('Failure counts: '.($failures === [] ? 'none' : json_encode($failures)));
            $this->line('DRY RUN - no CSV files or checkpoint were written.');

            return self::SUCCESS;
        }

        try {
            if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
                throw new RuntimeException('Cannot create feed directory: '.$directory);
            }
            foreach ($retailers as $retailer) {
                $name = self::FILE_NAMES[$retailer] ?? $retailer.'_prices.csv';
                $path = rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$name;
                $this->atomicWrite($path, $this->csv($csvRows[$retailer] ?? []));
                $manifest['files'][$name] = ['rows' => count($csvRows[$retailer] ?? []), 'as_of' => $manifest['as_of']];
            }
            $this->atomicWrite(
                rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'retailer-price-feed-manifest.json',
                json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL
            );
            $this->writeJson($checkpointPath, $checkpoint);
        } catch (Throwable $e) {
            $this->error('Feed scrape export failed: '.$e->getMessage());

            return self::FAILURE;
        }

        foreach ($manifest['files'] as $name => $details) {
            $this->line(sprintf('%-30s %4d rows', $name, $details['rows']));
        }
        if ($empty !== []) {
            $this->warn('No offers were available for: '.implode(', ', $empty).'. Their CSVs contain headers only.');
        }
        if ($this->limitReached) {
            $this->warn('Stopped at the request budget. Re-run with --resume to finish the pass.');
        }
        $this->info('CSV feeds written; no catalogue prices or database rows were changed.');

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $retailers
     * @param  array<string, mixed>  $checkpoint
     * @return array<string, mixed>
     */
    private function scrapeTask(Component $component, string $retailer, array $retailers, array $checkpoint): array
    {
        $searchUrl = $this->scraper->buildSearchUrl($retailer, $component);
        if ($searchUrl === null) {
            return $this->task($retailer, 'no_search_url', [], [[
                'status' => 'no_search_url',
                'message' => 'No direct HTML search endpoint; prices for this retailer come from PCPartPicker offers.',
                'url' => '',
            ]]);
        }

        if ($retailer !== 'pcpp' && $this->hasRowFor($checkpoint, $retailer, (int) $component->id)) {
            return $this->task($retailer, 'deduped_from_pcpp', [], []);
        }

        try {
            $html = $this->fetch($searchUrl, $retailer === 'pcpp' ? $this->pcppDelay : $this->delay);
        } catch (Throwable $e) {
            $status = $this->scraper->classifyFetchFailure($e);

            return $this->task($retailer, $status, [], [[
                'status' => $status,
                'message' => $e->getMessage(),
                'url' => $searchUrl,
            ]]);
        }
        if ($html === null) {
            return $this->task($retailer, 'skipped_no_budget', [], [[
                'status' => 'skipped_no_budget',
                'message' => 'Request budget exhausted before this search.',
                'url' => $searchUrl,
            ]]);
        }

        if ($this->scraper->isBlocked($html)) {
            return $this->task($retailer, 'blocked_or_challenge', [], [[
                'status' => 'blocked_or_challenge',
                'message' => 'Search page was a challenge or access-denied page.',
                'url' => $searchUrl,
            ]]);
        }
        if ($this->scraper->isNotFound($html)) {
            return $this->task($retailer, 'not_found', [], [[
                'status' => 'not_found',
                'message' => 'Search endpoint returned a not-found page.',
                'url' => $searchUrl,
            ]]);
        }

        $rows = [];
        try {
            $results = $this->scraper->parseSearchResults($retailer, $html);
            $match = $this->scraper->matchRows($component, $results);
        } catch (Throwable $e) {
            return $this->task($retailer, 'parse_error', [], [[
                'status' => 'parse_error',
                'message' => $e->getMessage(),
                'url' => $searchUrl,
            ]]);
        }
        if ($match === null) {
            return $this->task($retailer, 'no_match', [], [[
                'status' => 'no_match',
                'message' => 'No row passed GTIN, exact MPN or unique-name identity matching.',
                'url' => $searchUrl,
            ]]);
        }

        $pcppUrl = $retailer === 'pcpp'
            ? (string) ($match['row']['url'] ?? '')
            : $this->pcppUrl($component);
        $asOf = gmdate('c');

        if ($retailer === 'pcpp') {
            try {
                $productHtml = $this->fetch($pcppUrl, $this->pcppDelay);
            } catch (Throwable $e) {
                $status = $this->scraper->classifyFetchFailure($e);

                return $this->task($retailer, $status, [], [[
                    'status' => $status,
                    'message' => $e->getMessage(),
                    'url' => $pcppUrl,
                ]]);
            }
            if ($productHtml === null) {
                return $this->task($retailer, 'skipped_no_budget', [], [[
                    'status' => 'skipped_no_budget',
                    'message' => 'Request budget exhausted before the PCPartPicker product page.',
                    'url' => $pcppUrl,
                ]]);
            }
            if ($this->scraper->isBlocked($productHtml)) {
                return $this->task($retailer, 'blocked_or_challenge', [], [[
                    'status' => 'blocked_or_challenge',
                    'message' => 'PCPartPicker product page was a challenge or access-denied page.',
                    'url' => $pcppUrl,
                ]]);
            }

            $offers = $this->scraper->parsePcppProductOffers($productHtml);
            foreach ($offers as $offer) {
                $offerUrl = (string) ($offer['merchant_url'] ?? '');
                $price = (float) ($offer['price'] ?? 0);
                if ($price <= 0) {
                    continue;
                }

                // The PCPartPicker feed keeps every offer it can parse; the
                // retailer feeds contain only offers whose merchant host is
                // one of the requested retailers.
                $rows[] = $this->scraper->feedRow($component, 'pcpp', [
                    'price' => $price,
                    'url' => $offerUrl,
                ], $this->pcppStockStatus($offer), $asOf, $pcppUrl);

                $target = $this->scraper->retailerForOffer($offer, $retailers);
                if ($target === null || ! $this->scraper->hostMatches($offerUrl, $target)) {
                    continue;
                }
                $status = $this->stockStatus($target, [
                    'url' => $offerUrl,
                    'in_stock' => $offer['in_stock'] ?? false,
                ], 'pcpp');
                $rows[] = $this->scraper->feedRow($component, $target, [
                    'price' => $price,
                    'url' => $offerUrl,
                ], $status, $asOf, $pcppUrl);
            }

            if ($rows === []) {
                return $this->task($retailer, 'no_offers', [], [[
                    'status' => 'no_offers',
                    'message' => 'PCPartPicker product page returned no requested retailer offers.',
                    'url' => $pcppUrl,
                ]]);
            }

            return $this->task($retailer, 'ok', $rows, []);
        }

        $offer = $match['row'];
        $price = (float) ($offer['price'] ?? 0);
        if ($price <= 0) {
            return $this->task($retailer, 'no_price', [], [[
                'status' => 'no_price',
                'message' => 'Matched row had no usable GBP price.',
                'url' => (string) ($offer['url'] ?? ''),
            ]]);
        }

        $status = $this->stockStatus($retailer, $offer, 'search');
        $rows[] = $this->scraper->feedRow($component, $retailer, $offer, $status, $asOf, $pcppUrl);

        return $this->task($retailer, 'ok', $rows, []);
    }

    /**
     * @param  array<string, mixed>  $offer
     */
    private function stockStatus(string $retailer, array $offer, string $mode): string
    {
        $url = (string) ($offer['url'] ?? '');
        if (empty($offer['in_stock'])) {
            return $mode === 'pcpp' ? 'pcpp_out_of_stock' : 'search_out_of_stock';
        }
        if (! $this->scraper->hostMatches($url, $retailer)) {
            return 'unverified_merchant_host';
        }
        if ($this->skipConfirm) {
            return 'search_in_stock_unverified';
        }
        if (! $this->reserveRequest($url, $this->delay)) {
            return 'not_confirmed';
        }

        try {
            return $this->scraper->confirmStock($url, $retailer) ? 'confirmed_in_stock' : 'not_confirmed';
        } catch (Throwable) {
            return 'not_confirmed';
        }
    }

    /**
     * @param  array<string, mixed>  $offer
     */
    private function pcppStockStatus(array $offer): string
    {
        return ! empty($offer['in_stock']) ? 'pcpp_in_stock_unverified' : 'pcpp_out_of_stock';
    }

    private function fetch(string $url, float $delay): ?string
    {
        if (! $this->reserveRequest($url, $delay)) {
            return null;
        }

        // A failed page still consumes the reserved request. The caller
        // classifies it from the exception rather than aborting the whole pass.
        return $this->pcpp->fetchHtml($url);
    }

    private function reserveRequest(string $url, float $delay): bool
    {
        if ($this->maxRequests > 0 && $this->requests >= $this->maxRequests) {
            $this->limitReached = true;

            return false;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host !== '') {
            $now = microtime(true);
            $last = $this->lastRequestAt[$host] ?? null;
            if ($last !== null && $delay > 0) {
                $wait = ($last + $delay) - $now;
                if ($wait > 0) {
                    usleep((int) round($wait * 1000000));
                }
            }
            $this->lastRequestAt[$host] = microtime(true);
        }
        $this->requests++;

        return true;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $failures
     * @return array<string, mixed>
     */
    private function task(string $retailer, string $status, array $rows, array $failures): array
    {
        return [
            'retailer' => $retailer,
            'status' => $status,
            'rows' => $rows,
            'failures' => $failures,
            'as_of' => gmdate('c'),
        ];
    }

    /**
     * @param  array<string, mixed>  $checkpoint
     */
    private function hasRowFor(array $checkpoint, string $retailer, int $componentId): bool
    {
        foreach ($checkpoint['tasks'] as $task) {
            if (! is_array($task) || ! isset($task['rows']) || ! is_array($task['rows'])) {
                continue;
            }
            foreach ($task['rows'] as $row) {
                if (is_array($row)
                    && ($row['source'] ?? null) === $retailer
                    && (int) ($row['component_id'] ?? 0) === $componentId
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $checkpoint
     * @param  list<string>  $retailers
     * @param  list<int>  $selectedIds
     * @return array<string, list<array<string, mixed>>>
     */
    private function rowsFromCheckpoint(array $checkpoint, array $retailers, array $selectedIds): array
    {
        $out = array_fill_keys($retailers, []);
        $selected = array_fill_keys($selectedIds, true);
        $seen = [];
        foreach ($checkpoint['tasks'] as $task) {
            if (! is_array($task) || ! isset($task['rows']) || ! is_array($task['rows'])) {
                continue;
            }
            foreach ($task['rows'] as $row) {
                if (! is_array($row)
                    || ! isset($row['source'])
                    || ! in_array($row['source'], $retailers, true)
                    || ! isset($selected[(int) ($row['component_id'] ?? 0)])
                ) {
                    continue;
                }
                $fingerprint = implode('|', [
                    $row['source'],
                    $row['component_id'] ?? '',
                    $row['product_url'] ?? '',
                    $row['price_gbp'] ?? '',
                ]);
                if (isset($seen[$fingerprint])) {
                    continue;
                }
                $seen[$fingerprint] = true;
                $out[$row['source']][] = $row;
            }
        }

        foreach ($out as &$rows) {
            usort($rows, static fn (array $a, array $b): int =>
                (int) $a['component_id'] <=> (int) $b['component_id']
                ?: strcmp((string) $a['product_url'], (string) $b['product_url']));
        }
        unset($rows);

        return $out;
    }

    /**
     * @param  array<string, mixed>  $checkpoint
     * @param  list<int>  $selectedIds
     * @return array<string, int>
     */
    private function failureCounts(array $checkpoint, array $selectedIds): array
    {
        $counts = [];
        $selected = array_fill_keys($selectedIds, true);
        foreach ($checkpoint['tasks'] as $key => $task) {
            $parts = explode(':', (string) $key, 2);
            if (! isset($parts[1]) || ! isset($selected[(int) $parts[1]]) || ! is_array($task)) {
                continue;
            }
            $status = (string) ($task['status'] ?? 'unknown');
            if ($status === 'ok' || $status === 'deduped_from_pcpp' || $status === 'skipped_no_budget') {
                continue;
            }
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }
        ksort($counts);

        return $counts;
    }

    private function pcppUrl(Component $component): ?string
    {
        $url = (string) ($component->source_url ?? '');

        return str_contains($url, 'pcpartpicker.com/product/') ? $url : null;
    }

    /**
     * @return list<string>
     */
    private function listOption(?string $value): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }

    private function intOption(string $name, int $default): int
    {
        $value = $this->option($name);

        return $value === null || $value === '' ? $default : (int) $value;
    }

    private function floatOption(string $name, float $default): float
    {
        $value = $this->option($name);

        return $value === null || $value === '' ? $default : (float) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $path): array
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Could not read checkpoint: '.$path);
        }
        $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('Checkpoint must contain a JSON object.');
        }

        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $checkpoint
     */
    private function writeJson(string $path, array $checkpoint): void
    {
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Cannot create checkpoint directory: '.$directory);
        }
        $this->atomicWrite(
            $path,
            json_encode($checkpoint, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL
        );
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
            fn (string $status, int $count): string => $status.': '.$count,
            array_keys($counts),
            array_values($counts)
        )).')';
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
            // The legacy exporter called the PCPartPicker feed "pcpp" internally
            // but wrote "pcpartpicker" in the source column. Keep that value so
            // existing consumers do not see a new source token.
            if (($row['source'] ?? '') === 'pcpp') {
                $row['source'] = 'pcpartpicker';
            }
            fputcsv($stream, array_map(fn (string $header): string => (string) ($row[$header] ?? ''), $headers));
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
        $temp = tempnam(dirname($path), 'retailer-scrape-');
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
