<?php

namespace Tests\Unit;

use App\Services\BuildPricingService;
use App\Services\SupplierFeedService;
use App\Services\SupplierSourcingService;
use PHPUnit\Framework\TestCase;

class SupplierSourcingServiceTest extends TestCase
{
    private function offer(string $supplier, float $price, array $extra = []): array
    {
        return $extra + ['supplier' => $supplier, 'price' => $price, 'stock' => 5, 'in_stock' => true, 'as_of' => gmdate('c')];
    }

    public function test_supplier_freight_is_covered_by_the_build_allowance(): void
    {
        $parts = $offers = [];
        foreach (range(1, 5) as $id) {
            $parts[] = ['id' => $id, 'price' => 150];
            $offers[$id] = [$this->offer('caseking', 100)];
        }
        $quote = (new SupplierSourcingService)->quote($parts, $offers);
        self::assertEquals(500, $quote['total']);
        self::assertEquals(0, $quote['delivery']);
    }

    public function test_supplier_split_uses_the_lowest_available_parts_total(): void
    {
        $parts = [['id' => 1, 'price' => 200], ['id' => 2, 'price' => 200]];
        $offers = [
            1 => [$this->offer('caseking', 100), $this->offer('westcoast', 102)],
            2 => [$this->offer('caseking', 100), $this->offer('westcoast', 99)],
        ];
        $quote = (new SupplierSourcingService)->quote($parts, $offers);
        self::assertEquals(199, $quote['total']);
        self::assertSame(['caseking', 'westcoast'], $quote['suppliers']);
    }

    public function test_split_order_does_not_add_supplier_freight(): void
    {
        $parts = [['id' => 1, 'price' => 200], ['id' => 2, 'price' => 200]];
        $offers = [1 => [$this->offer('caseking', 50)], 2 => [$this->offer('westcoast', 60)]];
        $quote = (new SupplierSourcingService)->quote($parts, $offers);
        self::assertEquals(110, $quote['total']);
        self::assertEquals(0, $quote['delivery']);
    }

    public function test_stale_future_and_out_of_stock_offers_do_not_replace_retail_prices(): void
    {
        foreach ([['stock' => 0], ['in_stock' => false], ['as_of' => gmdate('c', time() - 8 * 86400)], ['as_of' => gmdate('c', time() + 86400)]] as $invalid) {
            $quote = (new SupplierSourcingService)->quote([['id' => 1, 'price' => 150]], [1 => [$this->offer('caseking', 100, $invalid)]]);
            self::assertEquals(150, $quote['total']);
            self::assertEquals(0, $quote['delivery']);
        }
    }

    public function test_caseking_uses_reseller_price_and_retains_ean_leading_zeroes(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'supplier-test-');
        try {
            file_put_contents($file, "Brand,SKU,Description,Stock,Reseller Price,EAN,MPN,Web Price\nBrand,SKU1,Part,5,100.00,0123456789012,MPN1,200.00\n");
            $rows = (new SupplierFeedService)->read('caseking', $file);
            self::assertSame('0123456789012', $rows[0]['gtin']);
            self::assertEquals(100, $rows[0]['net']);
            self::assertEquals(120, $rows[0]['price']);
            self::assertSame(5, $rows[0]['stock']);
        } finally {
            unlink($file);
        }
    }

    public function test_westcoast_uses_sell_price_and_ignores_due_stock(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'supplier-test-');
        try {
            file_put_contents($file, "PART NO,DESCRIPTION,SELL_PRICE,RRP,QTY,DUE QTY,EAN\nMPN1,Part,100,200,0,100,0123456789012\n");
            $rows = (new SupplierFeedService)->read('westcoast', $file);
            self::assertEquals(120, $rows[0]['price']);
            self::assertFalse($rows[0]['in_stock']);
        } finally {
            unlink($file);
        }
    }

    public function test_filter_keeps_memory_bounded_without_losing_totals(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'supplier-test-');
        try {
            file_put_contents($file, "PART NO,DESCRIPTION,SELL_PRICE,QTY,EAN\nMPN1,One,100,5,0123456789012\nMPN2,Two,150,0,0123456789013\n");
            $reader = new SupplierFeedService;
            $rows = $reader->read('westcoast', $file, fn ($r) => $r['mpn'] === 'MPN1');
            self::assertCount(1, $rows);
            self::assertSame(['priced' => 2, 'in_stock' => 1], $reader->stats);
        } finally {
            unlink($file);
        }
    }
}
