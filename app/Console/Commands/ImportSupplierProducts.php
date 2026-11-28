<?php
namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Component;
use App\Models\Manufacturer;
use App\Services\BuildPolicyGate;
use App\Services\CatalogueGate;
use App\Services\SupplierImporter\ImageDownloader;
use App\Services\SupplierImporter\SpecExtractor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportSupplierProducts extends Command
{
    protected $signature = 'import:supplier-products
        {--force : Write to the database (default is dry-run)}
        {--limit= : Process only the first N candidates}
        {--category= : Only process candidates of this category slug}
        {--dataset= : Path to candidates.json (default: storage/app/private/supplier-import/candidates.json)}
        {--details-dir= : Path to Icecat details dir}
        {--undo= : Undo a previous --force run from a backup JSONL file}';

    protected $description = 'Import supplier-feed PC components with verified Icecat specs, images and VAT-inclusive pricing';

    public function handle(): int
    {
        if ($this->option('undo')) {
            return $this->undoRun((string) $this->option('undo'));
        }

        $dataset = $this->option('dataset') ?: storage_path('app/private/supplier-import/candidates.json');
        $detailsDir = $this->option('details-dir') ?: storage_path('app/private/supplier-import/details');

        if (! is_file($dataset)) {
            $this->error("dataset not found: {$dataset}");
            return self::FAILURE;
        }

        $candidates = json_decode(file_get_contents($dataset), true);
        if (! is_array($candidates)) {
            $this->error('dataset is not a JSON array');
            return self::FAILURE;
        }

        if ($this->option('limit')) {
            $candidates = array_slice($candidates, 0, (int) $this->option('limit'));
        }

        $force = (bool) $this->option('force');

        // --- dedupe indexes built from ALL components (active + inactive) ---
        $existingGtin = [];
        $existingMpn = [];
        $existingName = [];
        foreach (Component::with('category')->get() as $c) {
            $specs = is_array($c->specs) ? $c->specs : [];
            $gtins = [];
            foreach (['gtin', 'ean', 'upc'] as $k) {
                if (! empty($specs[$k])) {
                    $gtins[] = preg_replace('/\D/', '', (string) $specs[$k]);
                }
            }
            if (is_numeric($c->sku) && strlen((string) $c->sku) >= 8) {
                $gtins[] = preg_replace('/\D/', '', (string) $c->sku);
            }
            foreach (array_unique(array_filter($gtins)) as $g) {
                $existingGtin[$g] = $c;
            }
            $mpn = $c->mpn ?: ($specs['mpn'] ?? null);
            if (is_string($mpn) && trim($mpn) !== '') {
                $existingMpn[strtoupper(preg_replace('/[^a-z0-9]/i', '', $mpn))] = $c;
            }
            $catSlug = $c->category?->slug ?? 'misc';
            $normName = $this->normaliseName((string) $c->name);
            $existingName[$catSlug . '|' . $normName] = $c;
        }

        $extractor = new SpecExtractor();
        $downloader = new ImageDownloader();
        $policy = app(BuildPolicyGate::class);

        $stats = [
            'total' => count($candidates),
            'no_datasheet' => 0,
            'unknown_category' => 0,
            'missing_identity' => 0,
            'duplicate' => 0,
            'gate_rejected' => 0,
            'no_image' => 0,
            'would_import' => 0,
            'imported' => 0,
        ];
        $rejectReasons = [];
        $backupPath = null;
        $backupHandle = null;
        if ($force) {
            $backupPath = storage_path('app/private/supplier-import/backup-' . date('YmdHis') . '.jsonl');
            if (! is_dir(dirname($backupPath))) {
                mkdir(dirname($backupPath), 0755, true);
            }
            $backupHandle = fopen($backupPath, 'ab');
        }

        $bar = $this->output->createProgressBar(count($candidates));
        $bar->start();

        foreach ($candidates as $candidate) {
            $bar->advance();
            $catFilter = $this->option('category');
            $candCat = (string) ($candidate['category'] ?? '');
            if ($catFilter && $candCat !== $catFilter) {
                continue;
            }

            $key = (string) ($candidate['key'] ?? '');
            $detailFile = $detailsDir . '/' . $key . '.json';
            if (! is_file($detailFile)) {
                $stats['no_datasheet']++;
                continue;
            }
            $detail = json_decode(file_get_contents($detailFile), true);
            if (! is_array($detail) || isset($detail['error']) || empty($detail['data']['GeneralInfo'])) {
                $stats['no_datasheet']++;
                continue;
            }

            $spec = $extractor->extract($detail);

            $categorySlug = (string) ($spec['category'] ?? 'unknown');
            if ($categorySlug === 'unknown') {
                $stats['unknown_category']++;
                continue;
            }

            $categoryModel = Category::where('slug', $categorySlug)->first();
            if (! $categoryModel) {
                $stats['unknown_category']++;
                continue;
            }

            $brand = trim((string) ($spec['brand'] ?? ''));
            $name = trim((string) ($spec['name'] ?? ''));
            if ($brand === '' || $name === '') {
                $stats['missing_identity']++;
                continue;
            }

            // pick best offer
            $offers = is_array($candidate['offers'] ?? null) ? $candidate['offers'] : [];
            $offer = null;
            foreach ($offers as $o) {
                if (! empty($o['in_stock'])) { $offer = $o; break; }
            }
            if ($offer === null && $offers !== []) {
                $offer = $offers[0];
            }
            $price = $offer ? (float) ($offer['price'] ?? 0) : 0.0;
            $stock = $offer ? (int) ($offer['stock'] ?? 0) : 0;
            if ($price <= 0) {
                // fallback to net*1.2
                if ($offer && isset($offer['net'])) {
                    $price = round((float) $offer['net'] * 1.2, 2);
                }
            }
            $mpn = trim((string) ($spec['mpn'] ?? ''));
            if ($mpn === '' && $offer) {
                $mpn = trim((string) ($offer['mpn'] ?? ''));
            }
            $gtin = $spec['gtin'] ?? null;
            if ($gtin === null && $offer) {
                $gtin = trim((string) ($offer['gtin'] ?? ''));
                if ($gtin === '') $gtin = null;
            }

            // dedupe
            $isDup = false;
            if ($gtin !== null) {
                $g = preg_replace('/\D/', '', (string) $gtin);
                if ($g !== '' && isset($existingGtin[$g])) {
                    $isDup = true;
                }
            }
            if (! $isDup && $mpn !== '') {
                $m = strtoupper(preg_replace('/[^a-z0-9]/i', '', $mpn));
                if ($m !== '' && isset($existingMpn[$m])) {
                    $isDup = true;
                }
            }
            if (! $isDup) {
                $nn = $this->normaliseName($name);
                if (isset($existingName[$categorySlug . '|' . $nn])) {
                    $isDup = true;
                }
            }
            if ($isDup) {
                $stats['duplicate']++;
                continue;
            }

            // build transient component for gating
            $comp = new Component();
            $comp->name = $name;
            $comp->socket = $spec['specs']['socket'] ?? ($spec['socket'] ?? null);
            $comp->chipset = $spec['chipset'] ?? ($spec['specs']['chipset'] ?? null);
            $comp->wattage = $spec['wattage'] ?? null;
            $comp->storage_type = $spec['storage_type'] ?? null;
            $comp->interface = $spec['interface'] ?? null;
            $comp->module_config = $spec['module_config'] ?? null;
            $comp->specs = $spec['specs'] ?? [];
            $comp->manufacturer_name = $brand;
            $comp->setRelation('category', $categoryModel);

            // gate chain
            $reason = CatalogueGate::rejectReason($comp);
            if ($reason === null) {
                $br = $policy->brandAllowed($name, $brand);
                if (! $br['ok']) {
                    $reason = $br['reason'];
                } elseif ($categorySlug === 'cpu') {
                    $r = $policy->cpuAllowed($comp);
                    if (! $r['ok']) $reason = $r['reason'];
                } elseif ($categorySlug === 'motherboard') {
                    $r = $policy->boardAllowed($comp);
                    if (! $r['ok']) $reason = $r['reason'];
                } elseif ($categorySlug === 'ram') {
                    $okAm4 = $policy->ramAllowed($comp, 'AM4')['ok'];
                    $okAm5 = $policy->ramAllowed($comp, 'AM5')['ok'];
                    if (! $okAm4 && ! $okAm5) {
                        $r = $policy->ramAllowed($comp, 'AM5');
                        $reason = $r['reason'];
                    }
                } elseif ($categorySlug === 'storage') {
                    $r = $policy->storageAllowed($comp);
                    if (! $r['ok']) $reason = $r['reason'];
                } elseif ($categorySlug === 'gpu') {
                    $r = $policy->gpuAllowed($comp);
                    if (! $r['ok']) $reason = $r['reason'];
                }
            }

            if ($reason !== null) {
                $stats['gate_rejected']++;
                $rejectReasons[$reason] = ($rejectReasons[$reason] ?? 0) + 1;
                continue;
            }

            // image
            $tmpImage = $downloader->fetch($detail);
            if ($tmpImage === null) {
                $stats['no_image']++;
                continue;
            }
            $imageUrl = $downloader->sourceUrl($detail);
            if ($imageUrl === null) {
                @unlink($tmpImage);
                throw new \LogicException("Validated image source missing for {$name}");
            }

            // create
            if (! $force) {
                @unlink($tmpImage);
                $this->rememberCandidate($existingGtin, $existingMpn, $existingName, $categorySlug, $gtin, $mpn, $name);
                $stats['would_import']++;
                continue;
            }

            $manufacturer = Manufacturer::firstOrCreate(
                ['slug' => Str::slug($brand)],
                ['name' => $brand, 'active' => true]
            );

            $slug = $this->uniqueSlug($name);

            $colour = $spec['colour'] ?? null;
            $variantKey = $spec['variant_key'] ?? null;

            $component = null;
            try {
                $component = Component::create([
                    'category_id' => $categoryModel->id,
                    'manufacturer_id' => $manufacturer->id,
                    'name' => $name,
                    'slug' => $slug,
                    'sku' => $gtin,
                    'mpn' => $mpn !== '' ? $mpn : null,
                    'description' => $spec['title'] ?? '',
                    'price' => $price,
                    'currency' => 'GBP',
                    'socket' => $comp->socket,
                    'chipset' => $comp->chipset,
                    'wattage' => $spec['wattage'] ?? null,
                    'memory_speed' => $spec['memory_speed'] ?? null,
                    'memory_type' => $spec['memory_type'] ?? null,
                    'cas_latency' => $spec['cas_latency'] ?? null,
                    'module_config' => $spec['module_config'] ?? null,
                    'interface' => $spec['interface'] ?? null,
                    'storage_type' => $spec['storage_type'] ?? null,
                    'case_type' => $spec['case_type'] ?? null,
                    'side_panel' => $spec['side_panel'] ?? null,
                    'included_fans' => $spec['included_fans'] ?? null,
                    'radiator_size' => $spec['radiator_size'] ?? null,
                    'colour' => $colour,
                    'variant_key' => $variantKey,
                    'stock' => $stock,
                    'active' => true,
                    'specs' => $spec['specs'] ?? [],
                    'image_url' => $imageUrl,
                    'price_checked_at' => now(),
                ]);
            } catch (\Throwable $e) {
                @unlink($tmpImage);
                $this->warn("create failed for {$name}: " . $e->getMessage());
                continue;
            }

            @unlink($tmpImage);

            $this->rememberCandidate($existingGtin, $existingMpn, $existingName, $categorySlug, $gtin, $mpn, $name);

            if ($backupHandle) {
                fwrite($backupHandle, json_encode([
                    'id' => $component->id,
                    'candidate_key' => $key,
                    'category' => $categorySlug,
                    'name' => $name,
                ]) . "\n");
            }

            $stats['imported']++;
        }

        $bar->finish();
        $this->newLine(2);

        $this->info('=== Import summary ===');
        foreach ($stats as $k => $v) {
            $this->line(str_pad($k, 20) . $v);
        }

        if ($rejectReasons) {
            $this->newLine();
            $this->info('=== Gate reject reasons ===');
            arsort($rejectReasons);
            foreach ($rejectReasons as $r => $n) {
                $this->line(str_pad((string) $n, 6) . $r);
            }
        }

        if ($force && $backupPath) {
            fclose($backupHandle);
            $this->newLine();
            $this->info("Backup written: {$backupPath}");
            $this->info("Undo with: php artisan import:supplier-products --undo={$backupPath}");
        }

        return self::SUCCESS;
    }

    protected function rememberCandidate(
        array &$existingGtin,
        array &$existingMpn,
        array &$existingName,
        string $categorySlug,
        ?string $gtin,
        string $mpn,
        string $name
    ): void {
        if ($gtin !== null) {
            $g = preg_replace('/\D/', '', (string) $gtin);
            if ($g !== '') {
                $existingGtin[$g] = true;
            }
        }

        if ($mpn !== '') {
            $m = strtoupper(preg_replace('/[^a-z0-9]/i', '', $mpn));
            if ($m !== '') {
                $existingMpn[$m] = true;
            }
        }

        $existingName[$categorySlug . '|' . $this->normaliseName($name)] = true;
    }

    protected function normaliseName(string $name): string
    {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
    }

    protected function uniqueSlug(string $name): string
    {
        $base = Str::slug($name);
        if ($base === '') $base = 'component';
        $slug = $base;
        $i = 2;
        while (Component::where('slug', $slug)->exists()) {
            $slug = $base . '-' . $i;
            $i++;
        }
        return $slug;
    }

    protected function undoRun(string $backupPath): int
    {
        if (! is_file($backupPath)) {
            $this->error("backup not found: {$backupPath}");
            return self::FAILURE;
        }
        $ids = [];
        foreach (file($backupPath) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            $row = json_decode($line, true);
            if (is_array($row) && isset($row['id'])) {
                $ids[] = (int) $row['id'];
            }
        }
        $deleted = 0;
        foreach ($ids as $id) {
            $c = Component::find($id);
            if ($c) {
                $img = public_path('img/components/' . $id . '.jpg');
                if (is_file($img)) @unlink($img);
                $c->delete();
                $deleted++;
            }
        }
        $this->info("Undo complete: deleted {$deleted} of " . count($ids) . " components.");
        return self::SUCCESS;
    }
}
