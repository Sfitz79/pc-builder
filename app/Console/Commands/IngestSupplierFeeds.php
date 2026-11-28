<?php

namespace App\Console\Commands;

use App\Models\Component;
use App\Services\MerchantFeedMatcher;
use App\Services\SupplierFeedService;
use Illuminate\Console\Command;

class IngestSupplierFeeds extends Command
{
    protected $signature = 'prices:ingest-suppliers {--directory= : Defaults to Price Feeds in the project root} {--write : Save matched offers privately for build pricing} {--database : Persist the active snapshot in the configured database for hosted pricing}';

    protected $description = 'Compare FiveTech, Caseking and Westcoast trade feeds; VAT 20%, delivery GBP 10 per supplier order';

    public function handle(SupplierFeedService $reader, MerchantFeedMatcher $matcher): int
    {
        $directory = $this->option('directory') ?: base_path('Price Feeds');
        $files = [
            'fivetech' => glob($directory.'/New Fivetech Price List *.xlsx') ?: [],
            'caseking' => glob($directory.'/b2b_ftp_price3_new.csv') ?: [],
            'westcoast' => glob($directory.'/PCT700STOCK.csv') ?: [],
        ];
        $components = Component::query()->where('active', true)->get()->map(function ($component) {
            $data = $component->toArray();
            $data['specs'] = $component->specs ?? [];
            if ($component->getAttribute('mpn')) {
                $data['specs']['mpn'] = $component->getAttribute('mpn');
            }
            return $data;
        });
        $accept = $matcher->candidateRowFilter($components);
        $offers = [];
        $summary = [];
        try {
            foreach ($files as $supplier => $paths) {
                if (count($paths) !== 1) {
                    throw new \RuntimeException("Expected exactly one {$supplier} feed; found ".count($paths));
                }
                $rows = $reader->read($supplier, $paths[0], $accept);
                $asOf = $rows === [] ? filemtime($paths[0]) : strtotime($rows[0]['as_of']);
                if ($asOf > time() || time() - $asOf > 7 * 86400) {
                    throw new \RuntimeException("{$supplier} feed is future-dated or more than seven days old.");
                }
                $result = $matcher->match($rows, $components);
                $trusted = 0;
                foreach ($result['matches'] as $id => $match) {
                    if ($match['confidence'] === 'low' || ! $match['row']['in_stock']) {
                        continue;
                    }
                    $offers[$id][] = $match['row'] + ['match' => $match['key']];
                    $trusted++;
                }
                $summary[] = [$supplier, $reader->stats['priced'], $reader->stats['in_stock'], $result['counts']['gtin'], $result['counts']['mpn'], $result['counts']['name'], $trusted];
            }
            $this->table(['Supplier', 'Priced rows', 'In stock', 'EAN matches', 'MPN matches', 'Name only (review)', 'Usable offers'], $summary);
            $this->line('Components with trusted supplier offers: '.count($offers).' / '.$components->count());
            $this->line('Trade prices exclude VAT. Build sourcing adds 20% VAT and GBP 10 including VAT per supplier order.');
            if (! $this->option('write')) {
                $this->info('DRY RUN - nothing written. Use --write to save the offers for build pricing.');
                return self::SUCCESS;
            }
            if ($offers === []) {
                throw new \RuntimeException('No trusted in-stock matches: existing supplier offers left unchanged. Product identifiers need enrichment.');
            }
            if ($this->option('database')) {
                if (! \Illuminate\Support\Facades\Schema::hasTable('supplier_feed_snapshots')) {
                    throw new \RuntimeException('Run the supplier_feed_snapshots migration before importing to the database.');
                }
                \Illuminate\Support\Facades\DB::table('supplier_feed_snapshots')->updateOrInsert(
                    ['name' => 'active'],
                    ['payload' => json_encode(['imported_at' => gmdate('c'), 'offers' => $offers], JSON_THROW_ON_ERROR), 'imported_at' => now()]
                );
                $this->info('Saved supplier offers in private database storage for local and hosted pricing.');
                return self::SUCCESS;
            }
            $path = \App\Services\SupplierSourcingService::snapshotPath();
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0750, true);
            }
            $temp = tempnam(dirname($path), 'supplier-');
            try {
                file_put_contents($temp, json_encode(['imported_at' => gmdate('c'), 'offers' => $offers], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
                if (! rename($temp, $path)) {
                    throw new \RuntimeException('Could not replace the private supplier offer snapshot.');
                }
            } finally {
                if (is_file($temp)) {
                    unlink($temp);
                }
            }
            $this->info('Saved private supplier offers. Catalogue retail prices were preserved.');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
    }
}
