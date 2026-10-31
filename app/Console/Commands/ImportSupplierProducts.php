<?php
namespace App\Console\Commands;

use App\Models\Component;
use App\Models\Category;
use App\Models\Manufacturer;
use App\Services\SupplierImporter\SpecExtractor;
use App\Services\SupplierImporter\ImageDownloader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
                empty($spec['brand']) ||
                empty($spec['name'])) {
                $skipped++;
                continue;
            }

            $category = Category::where('slug', $spec['category'])->first();
            if (!$category) {
                $skipped++;
                continue;
            }

            // Duplicate check by name + category
            $exists = Component::where('category_id', $category->id)
                ->where('name', $spec['name'])
                ->exists();
            if ($exists) {
                $skipped++;
                continue;
            }

            $manufacturer = Manufacturer::firstOrCreate(
                ['slug' => Str::slug($spec['brand'])],
                ['name' => $spec['brand'], 'active' => true]
            );

            $imageUrl = $downloader->download($data);
            $spec['image_url'] = $imageUrl;

            if ($this->option('force')) {
                DB::transaction(function () use ($spec, $category, $manufacturer, $imageUrl) {
                    Component::create([
                        'category_id'     => $category->id,
                        'manufacturer_id' => $manufacturer->id,
                        'name'            => $spec['name'],
                        'slug'            => Str::slug($spec['name']),
                        'description'     => $spec['model'] ?? '',
                        'price'           => 0,
                        'currency'        => 'GBP',
                        'stock'           => 0,
                        'active'          => true,
                        'specs'           => $spec,
                        'image_url'       => $imageUrl,
                    ]);
                });
                $imported++;
            } else {
                $this->info("Dry-run: would create " . $spec['name']);
            }
        }

        $this->info("Processed $total files - imported: $imported, skipped: $skipped");
    }
}
