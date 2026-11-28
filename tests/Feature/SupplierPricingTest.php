<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Component;
use App\Models\Manufacturer;
use App\Services\BuildPricingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierPricingTest extends TestCase
{
    use RefreshDatabase;

    private string $snapshot;

    public function test_hosted_pricing_reads_the_private_database_snapshot(): void
    {
        config(['supplier_feeds.snapshot_path' => null]);
        $offer = ['supplier' => 'caseking', 'price' => 120, 'in_stock' => true, 'stock' => 5, 'as_of' => gmdate('c')];
        \Illuminate\Support\Facades\DB::table('supplier_feed_snapshots')->insert([
            'name' => 'active', 'payload' => json_encode(['offers' => [123 => [$offer]]]), 'imported_at' => now(),
        ]);
        $stored = (new \App\Services\SupplierSourcingService)->storedOffers();
        self::assertEquals([$offer], $stored[123]);
        $pricing = app(BuildPricingService::class);
        self::assertEquals(120, $pricing->sourcedParts([['id' => 123, 'price' => 200]])['total']);
    }

    public function test_supplier_quote_uses_a_fixture_with_real_neon_catalogue_rows(): void
    {
        if (getenv('SUPPLIER_PRICING_REGRESSION') !== 'neon') {
            $this->markTestSkipped('set SUPPLIER_PRICING_REGRESSION=neon to query the production catalogue');
        }

        require base_path('scripts/genie-prod-guard.php');

        $components = Component::query()->active()->orderBy('id')->limit(3)->get()->keyBy('id');
        self::assertNotEmpty($components, 'Neon must return real active catalogue rows.');
        $first = $components->first();
        $offers = [
            $first->id => [[
                'supplier' => 'caseking',
                'price' => 1.0,
                'stock' => 1,
                'in_stock' => true,
                'as_of' => gmdate('c'),
            ]],
        ];
        file_put_contents($this->snapshot, json_encode(['offers' => $offers], JSON_THROW_ON_ERROR));

        $quote = app(BuildPricingService::class)->sourcedParts($components);
        $expected = $components->sum(fn (Component $component) => (float) $component->price)
            - (float) $first->price + 1.0;

        self::assertSame(['caseking'], $quote['suppliers']);
        self::assertCount($components->count(), $quote['selected']);
        self::assertEquals($expected, $quote['total']);
        self::assertEquals(1.0, $quote['snapshots'][$first->id]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->snapshot = tempnam(sys_get_temp_dir(), 'supplier-pricing-test-');
        config(['supplier_feeds.snapshot_path' => $this->snapshot]);
    }

    protected function tearDown(): void
    {
        if (is_file($this->snapshot)) {
            unlink($this->snapshot);
        }
        parent::tearDown();
    }

    public function test_price_endpoint_and_saved_build_use_the_same_supplier_delivery_total(): void
    {
        $manufacturer = Manufacturer::query()->create(['name' => 'Test Supplier Brand', 'slug' => 'supplier-test-brand']);
        $selection = [];
        $offers = [];
        foreach (Component::REQUIRED_CATEGORIES as $index => $slug) {
            $category = Category::query()->create(['name' => $slug, 'slug' => $slug]);
            $component = Component::query()->create([
                'category_id' => $category->id, 'manufacturer_id' => $manufacturer->id,
                'name' => 'Test '.$slug, 'slug' => 'supplier-test-'.$slug, 'price' => 200,
                'currency' => 'GBP', 'stock' => 10, 'active' => true, 'specs' => [],
            ]);
            $selection[$slug] = ['id' => $component->id, 'category' => $slug];
            $offers[$component->id] = [[
                'supplier' => $index < 5 ? 'caseking' : 'westcoast',
                'price' => 120, 'stock' => 10, 'in_stock' => true, 'as_of' => gmdate('c'),
            ]];
        }
        file_put_contents($this->snapshot, json_encode(['offers' => $offers]));
        $expectedParts = 8 * 120;
        $expected = app(BuildPricingService::class)->completePrice($expectedParts);
        $this->postJson('/builder/price', ['selection' => $selection])
            ->assertOk()->assertJsonPath('parts_total', $expectedParts)->assertJsonPath('complete_price', $expected);

        $response = $this->postJson('/builder/builds', ['name' => 'Supplier pricing test', 'components' => array_values($selection)]);
        $response->assertCreated();
        $build = \App\Models\Build::query()->firstOrFail();
        self::assertEquals($expectedParts, $build->build_cost);
        self::assertEquals($expected, $build->total_price);
        self::assertEquals($expected, app(BuildPricingService::class)->fromBuild($build));
        self::assertStringNotContainsString('caseking', $response->getContent());
        self::assertStringNotContainsString('westcoast', $response->getContent());
        $orderResponse = $this->postJson('/builder/orders', ['name' => 'Supplier checkout test', 'components' => array_values($selection)]);
        $orderResponse->assertCreated()->assertJsonPath('amounts.system_price', $expected)->assertJsonPath('amounts.total', $expected);
        $order = \App\Models\Order::query()->firstOrFail();
        self::assertEquals($expectedParts, $order->parts_total);
        self::assertEquals($expected, $order->total);
        self::assertEquals($expectedParts, $order->build->build_cost);
    }
}
