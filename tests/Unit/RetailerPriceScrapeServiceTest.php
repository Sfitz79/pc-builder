<?php

namespace Tests\Unit;

use App\Models\Category;
use App\Models\Component;
use App\Services\PcppPriceService;
use App\Services\RetailerPriceScrapeService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class RetailerPriceScrapeServiceTest extends TestCase
{
    private function service(): RetailerPriceScrapeService
    {
        return new RetailerPriceScrapeService(new PcppPriceService());
    }

    private function component(): Component
    {
        $component = new Component([
            'id' => 42,
            'name' => 'Intel Core i5-12400F',
            'sku' => '5054347000000',
            'mpn' => 'BX8071512400F',
        ]);
        $component->setRelation('category', new Category(['slug' => 'cpu']));

        return $component;
    }

    public function test_search_urls_use_the_verified_html_endpoints(): void
    {
        $service = $this->service();
        $component = $this->component();

        $this->assertSame(
            'https://uk.pcpartpicker.com/products/cpu/?search=BX8071512400F',
            $service->buildSearchUrl('pcpp', $component)
        );
        $this->assertSame(
            'https://www.scan.co.uk/search?q=BX8071512400F',
            $service->buildSearchUrl('scan', $component)
        );
        $this->assertSame(
            'https://www.cclonline.com/search?query=BX8071512400F',
            $service->buildSearchUrl('ccl', $component)
        );
        $this->assertSame(
            'https://www.overclockers.co.uk/search?q=BX8071512400F&lang=en_GB',
            $service->buildSearchUrl('overclockers', $component)
        );
        $this->assertSame(
            'https://www.amazon.co.uk/s?k=BX8071512400F',
            $service->buildSearchUrl('amazon', $component)
        );
        $this->assertSame(
            'https://www.awd-it.co.uk/catalogsearch/result/?q=BX8071512400F',
            $service->buildSearchUrl('awd_it', $component)
        );
        // Box and moreco have no working HTML search endpoint through Byparr;
        // their offers are collected from PCPartPicker's offer table.
        $this->assertNull($service->buildSearchUrl('box', $component));
        $this->assertNull($service->buildSearchUrl('moreco', $component));
    }

    public function test_scan_parser_extracts_price_url_sku_and_stock(): void
    {
        $html = '<li class="product" data-wpid="3390571" data-price="133.49" data-description="Intel Core i5 12400F, S 1700">'
            .'<a href="/products/intel-core-i5-12400f"><img alt="Intel Core i5 12400F"></a>'
            .'<span class="linkNo">LN122257</span>'
            .'<div class="buyButton medium" data-instock="1">Buy</div></li>';

        $rows = $this->service()->parseSearchResults('scan', $html);

        $this->assertCount(1, $rows);
        $this->assertSame('Intel Core i5 12400F, S 1700', $rows[0]['name']);
        $this->assertSame(133.49, $rows[0]['price']);
        $this->assertSame('https://www.scan.co.uk/products/intel-core-i5-12400f', $rows[0]['url']);
        $this->assertSame('LN122257', $rows[0]['sku']);
        $this->assertTrue($rows[0]['in_stock']);
    }

    public function test_ccl_parser_extracts_split_price_and_retailer_sku(): void
    {
        $html = '<div class="col product-preview-card" data-productid="408496">'
            .'<div class="card" data-sku="CPU0823">'
            .'<a class="text-decoration-none text-white h5" href="/bx8071512400f-12400f-408496/">Intel Core i5-12400F Processor</a>'
            .'<span class="fw-bold h5 text-white">£129.<span class="fw-bold h6 text-white">99</span></span>'
            .'<div class="btn primary" onclick="addItemToBasket(408496, 1, true, this,);">ADD TO BASKET</div>'
            .'</div></div>';

        $rows = $this->service()->parseSearchResults('ccl', $html);

        $this->assertCount(1, $rows);
        $this->assertSame('Intel Core i5-12400F Processor', $rows[0]['name']);
        $this->assertSame(129.99, $rows[0]['price']);
        $this->assertSame('https://www.cclonline.com/bx8071512400f-12400f-408496/', $rows[0]['url']);
        $this->assertSame('CPU0823', $rows[0]['sku']);
        $this->assertTrue($rows[0]['in_stock']);
    }

    public function test_awd_it_and_overclockers_parsers_use_embedded_product_data(): void
    {
        $service = $this->service();

        $awd = '<li class="product-item"><div class="product-item-details">'
            .'<strong class="product-item-name"><a class="product-item-link" href="/intel-core-i5-12400f.html">Intel Core i5-12400F - BX8071512400F</a></strong>'
            .'<div class="price-box" data-price-amount="132.95"></div>'
            .'<div class="stock-status available" title="In stock">In stock</div>'
            .'<script>window[\'YIREO_GOOGLETAGMANAGER2_PRODUCT_DATA_ID_123\'] = {"item_sku":"BX8071512400F"};</script>'
            .'</div></li>';
        $awdRows = $service->parseSearchResults('awd_it', $awd);
        $this->assertCount(1, $awdRows);
        $this->assertSame(132.95, $awdRows[0]['price']);
        $this->assertSame('BX8071512400F', $awdRows[0]['sku']);
        $this->assertTrue($awdRows[0]['in_stock']);

        $ocuk = '<div class="product-tile" role="article" data-tracking-product-tile="{&quot;item_name&quot;:&quot;Intel Core i5-12400F Processor - Retail&quot;,&quot;item_id&quot;:&quot;CP-6AR-IN&quot;,&quot;stock_status&quot;:&quot;in_stock&quot;,&quot;price&quot;:116.66}">'
            .'<a class="link d-block" data-qa="product-tile-name-link" href="/intel-core-i5-12400f/CP-6AR-IN.html">Intel Core i5-12400F</a></div>';
        $ocukRows = $service->parseSearchResults('overclockers', $ocuk);
        $this->assertCount(1, $ocukRows);
        $this->assertSame('Intel Core i5-12400F Processor - Retail', $ocukRows[0]['name']);
        $this->assertSame(116.66, $ocukRows[0]['price']);
        $this->assertSame('https://www.overclockers.co.uk/intel-core-i5-12400f/CP-6AR-IN.html', $ocukRows[0]['url']);
        $this->assertTrue($ocukRows[0]['in_stock']);
    }

    public function test_exact_mpn_wins_over_descriptive_name_and_b_grade_is_rejected(): void
    {
        $rows = [
            [
                'name' => 'Intel Core i5 12400F bulk tray',
                'url' => 'https://www.scan.co.uk/products/cheap',
                'price' => 99.0,
                'raw' => 'Intel Core i5 12400F BX8071512400F bulk',
                'in_stock' => true,
            ],
            [
                'name' => 'B Grade Intel Core i5-12400F',
                'url' => 'https://www.scan.co.uk/products/b-grade',
                'price' => 60.0,
                'raw' => 'B Grade Intel Core i5-12400F BX8071512400F',
                'in_stock' => true,
            ],
        ];

        $match = $this->service()->matchRows($this->component(), $rows);

        $this->assertNotNull($match);
        $this->assertSame('mpn', $match['key']);
        $this->assertSame('https://www.scan.co.uk/products/cheap', $match['row']['url']);
    }

    public function test_ambiguous_unique_name_candidates_fail_closed(): void
    {
        $rows = [
            ['name' => 'Intel Core i5-12400F OEM', 'price' => 100.0, 'raw' => 'OEM', 'url' => 'https://www.scan.co.uk/a'],
            ['name' => 'Intel Core i5-12400F Retail', 'price' => 120.0, 'raw' => 'Retail', 'url' => 'https://www.scan.co.uk/b'],
        ];

        $this->assertNull($this->service()->matchRows($this->component(), $rows));
    }

    public function test_catalogue_duplicate_names_are_never_identity_evidence(): void
    {
        $service = $this->service();
        $service->setAmbiguousNames(['Intel Core i5-12400F', 'Intel Core i5-12400F OEM']);
        $rows = [[
            'name' => 'Intel Core i5-12400F, S 1700, Retail',
            'url' => 'https://www.scan.co.uk/products/intel-core-i5-12400f',
            'price' => 133.49,
            'raw' => 'Intel Core i5-12400F Retail',
            'in_stock' => true,
        ]];

        $this->assertNull($service->matchRows($this->component(), $rows));
    }

    public function test_blocked_and_transport_failures_are_classified(): void
    {
        $service = $this->service();
        $this->assertTrue($service->isBlocked('<html><title>Just a moment...</title><body>Checking browser</body></html>'));
        $this->assertFalse($service->isBlocked('<html><title>Scan search</title><body>Intel Core i5</body></html>'));
        $this->assertSame('blocked_or_challenge', $service->classifyFetchFailure(new RuntimeException('Byparr status 403: Forbidden')));
        $this->assertSame('not_found', $service->classifyFetchFailure(new RuntimeException('Byparr status 404: Not Found')));
        $this->assertSame('fetch_error', $service->classifyFetchFailure(new RuntimeException('Byparr transport error: timeout')));
    }

    public function test_feed_row_keeps_the_existing_csv_shape(): void
    {
        $row = $this->service()->feedRow(
            $this->component(),
            'scan',
            ['price' => 133.49, 'url' => 'https://www.scan.co.uk/products/intel-core-i5-12400f'],
            'confirmed_in_stock',
            '2026-11-28T00:00:00+00:00',
            'https://uk.pcpartpicker.com/product/x/y'
        );

        $this->assertSame([
            'source', 'component_id', 'sku', 'mpn', 'product_name', 'price_gbp',
            'currency', 'vat_inclusive', 'delivery_included', 'in_stock',
            'stock_status', 'merchant', 'product_url', 'pcpp_product_url', 'as_of',
        ], array_keys($row));
        $this->assertSame('true', $row['in_stock']);
        $this->assertSame('133.49', $row['price_gbp']);
    }
}
