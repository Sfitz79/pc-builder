<?php
namespace App\Console\Commands;

use App\Models\Product;
use App\Services\SupplierImporter\SpecExtractor;
use App\Services\SupplierImporter\ImageDownloader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class ImportSupplierProducts extends Command
{
    protected $signature = 'import:supplier-products {--force : Write to production}';
    protected $description = 'Import fresh supplier data';

    public function handle()
    {
        $path   = storage_path('app/private/supplier-import/details');
        $files  = glob($path . '/*.json');
        $extractor = new SpecExtractor();
        $downloader = new ImageDownloader();

        $total = count($files);
        $imported = $skipped = 0;

        foreach ($files as $file) {
            $data = json_decode(file_get_contents($file), true);
            $spec = $extractor->extract($data);

            if ($spec['category'] === 'unknown' ||
                empty($spec['gtin']) ||
                empty($spec['brand'])) {
                $skipped++;
                continue;
            }

            $exists = Product::where('gtin', $spec['gtin'])->exists();
            if ($exists) {
                $skipped++;
                continue;
            }

            $imageUrl = $downloader->download($data);
            $spec['image_url'] = $imageUrl;

            if ($this->option('force')) {
                DB::transaction(function () use ($spec) {
                    Product::create([
                        'gtin'      => $spec['gtin'],
                        'name'      => $spec['name'],
                        'brand'     => $spec['brand'],
                        'model'     => $spec['model'],
                        'category'  => $spec['category'],
                        'image_url' => $spec['image_url'] ?? null,
                        'spec'      => json_encode($spec),
                        'price'     => 0,
                        'stock'     => 0,
                        'active'    => true,
                    ]);
                });
                $imported++;
            } else {
                $this->info("Dry-run: would create GTIN {$spec['gtin']}");
            }
        }

        $this->info("Processed $total files - imported: $imported, skipped: $skipped");
    }
}
