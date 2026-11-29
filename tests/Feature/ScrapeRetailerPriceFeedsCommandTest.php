<?php

namespace Tests\Feature;

use App\Console\Commands\ScrapeRetailerPriceFeeds;
use App\Models\Category;
use App\Models\Component;
use App\Models\Manufacturer;
use App\Services\PcppPriceService;
use App\Services\RetailerPriceScrapeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScrapeRetailerPriceFeedsCommandTest extends TestCase
{
    use RefreshDatabase;

    private function makeTestComponent(): Component
    {
        $category = Category::query()->create(['name' => 'CPU '.uniqid(), 'slug' => 'cpu']);
        $manufacturer = new Manufacturer();
        $manufacturer->name = 'Intel '.uniqid();
        $manufacturer->slug = 'intel-'.uniqid();
        $manufacturer->save();

        $component = new Component();
        $component->category_id = $category->id;
        $component->manufacturer_id = $manufacturer->id;
        $component->name = 'Intel Core i5-12400F';
        $component->slug = 'intel-core-i5-12400f-'.uniqid();
        $component->sku = '5054347000000';
        $component->mpn = 'BX8071512400F';
        $component->price = 150.0;
        $component->currency = 'GBP';
        $component->stock = 3;
        $component->active = true;
        $component->specs = [];
        $component->save();

        return $component->fresh();
    }

    private function fakePcpp(): PcppPriceService
    {
        return new class extends PcppPriceService
        {
            public function configured(): bool
            {
                return true;
            }

            public function laneDescription(): string
            {
                return 'Fake lane';
            }

            public function fetchHtml(string $url): string
            {
                return '<html><head><title>Search results</title></head><body>Intel Core i5-12400F</body></html>';
            }
        };
    }

    private function fakeScraper(): RetailerPriceScrapeService
    {
        return new class($this->fakePcpp()) extends RetailerPriceScrapeService
        {
            public function buildSearchUrl(string $retailer, Component $component): ?string
            {
                return 'https://www.scan.co.uk/search?q=BX8071512400F';
            }

            public function parseSearchResults(string $retailer, string $html): array
            {
                return [[
                    'name' => 'Intel Core i5-12400F, S 1700, Retail',
                    'url' => 'https://www.scan.co.uk/products/intel-core-i5-12400f',
                    'price' => 133.49,
                    'sku' => 'LN122257',
                    'in_stock' => true,
                    'raw' => 'Intel Core i5-12400F BX8071512400F',
                ]];
            }

            public function matchRows(Component $component, array $rows): ?array
            {
                return ['index' => 0, 'row' => $rows[0], 'key' => 'mpn', 'confidence' => 'high'];
            }

            public function confirmStock(string $url, string $retailer): bool
            {
                return true;
            }
        };
    }

    public function test_dry_run_writes_no_files_and_never_touches_the_catalogue(): void
    {
        $component = $this->makeTestComponent();
        $directory = sys_get_temp_dir().'/retailer-feed-dry-'.uniqid();
        $pcpp = $this->fakePcpp();
        $this->app->instance(PcppPriceService::class, $pcpp);
        $this->app->instance(RetailerPriceScrapeService::class, new class($pcpp) extends RetailerPriceScrapeService
        {
            public function buildSearchUrl(string $retailer, Component $component): ?string
            {
                return 'https://www.scan.co.uk/search?q=BX8071512400F';
            }

            public function parseSearchResults(string $retailer, string $html): array
            {
                return [[
                    'name' => 'Intel Core i5-12400F, S 1700, Retail',
                    'url' => 'https://www.scan.co.uk/products/intel-core-i5-12400f',
                    'price' => 133.49,
                    'in_stock' => true,
                    'raw' => 'Intel Core i5-12400F BX8071512400F',
                ]];
            }

            public function matchRows(Component $component, array $rows): ?array
            {
                return ['index' => 0, 'row' => $rows[0], 'key' => 'mpn', 'confidence' => 'high'];
            }
        });

        $this->artisan('prices:scrape-retailer-feeds', [
            '--retailer' => 'scan',
            '--limit' => 1,
            '--directory' => $directory,
            '--checkpoint' => $directory.'/checkpoint.json',
            '--dry-run' => true,
            '--skip-confirm' => true,
            '--delay' => 0,
            '--pcpp-delay' => 0,
        ])->expectsOutputToContain('scan              1 rows')
            ->assertSuccessful();

        $this->assertDirectoryDoesNotExist($directory);
        $fresh = $component->fresh();
        $this->assertEquals(150.0, $fresh->price);
        $this->assertNull($fresh->price_checked_at);
    }

    public function test_csv_keeps_the_legacy_pcpp_source_value(): void
    {
        $command = $this->app->make(ScrapeRetailerPriceFeeds::class);
        $method = new \ReflectionMethod($command, 'csv');
        $method->setAccessible(true);
        $csv = $method->invoke($command, [[
            'source' => 'pcpp',
            'component_id' => 1,
            'sku' => '',
            'mpn' => '',
            'product_name' => 'Part',
            'price_gbp' => '10.00',
            'currency' => 'GBP',
            'vat_inclusive' => 'true',
            'delivery_included' => 'true',
            'in_stock' => 'false',
            'stock_status' => 'pcpp_in_stock_unverified',
            'merchant' => 'Example',
            'product_url' => 'https://example.test/part',
            'pcpp_product_url' => '',
            'as_of' => '2026-11-29T00:00:00+00:00',
        ]]);

        $lines = explode("\n", trim((string) $csv));
        $this->assertStringStartsWith('pcpartpicker,1,', $lines[1]);
    }

    public function test_write_keeps_csv_schema_and_manifest_without_writing_prices(): void
    {
        $component = $this->makeTestComponent();
        $directory = sys_get_temp_dir().'/retailer-feed-write-'.uniqid();
        $pcpp = $this->fakePcpp();
        $this->app->instance(PcppPriceService::class, $pcpp);
        $this->app->instance(RetailerPriceScrapeService::class, $this->fakeScraper());

        $this->artisan('prices:scrape-retailer-feeds', [
            '--retailer' => 'scan',
            '--limit' => 1,
            '--directory' => $directory,
            '--checkpoint' => $directory.'/checkpoint.json',
            '--delay' => 0,
            '--pcpp-delay' => 0,
        ])->assertSuccessful();

        $csv = (string) file_get_contents($directory.'/scan_prices.csv');
        $lines = explode("\n", trim($csv));
        $this->assertSame(
            'source,component_id,sku,mpn,product_name,price_gbp,currency,vat_inclusive,delivery_included,in_stock,stock_status,merchant,product_url,pcpp_product_url,as_of',
            $lines[0]
        );
        $this->assertCount(2, $lines);
        $this->assertStringContainsString('confirmed_in_stock', $lines[1]);
        $this->assertStringContainsString('133.49', $lines[1]);
        $this->assertFileExists($directory.'/checkpoint.json');

        $manifest = json_decode((string) file_get_contents($directory.'/retailer-price-feed-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $manifest['files']['scan_prices.csv']['rows']);
        $this->assertSame('All active catalogue components with fail-closed GTIN/MPN/name matching', $manifest['scope']);

        $fresh = $component->fresh();
        $this->assertEquals(150.0, $fresh->price);
        $this->assertNull($fresh->price_checked_at);

        array_map('unlink', glob($directory.'/*') ?: []);
        rmdir($directory);
    }
}
