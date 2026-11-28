<?php

namespace Tests\Feature;

use App\Console\Commands\ExportPremiumCatalogueCsv;
use ReflectionMethod;
use Tests\TestCase;

class PremiumCatalogueCsvFieldsTest extends TestCase
{
    public function test_each_component_column_is_filled_from_its_own_category(): void
    {
        $command = new ExportPremiumCatalogueCsv();
        $componentNamesFor = new ReflectionMethod(ExportPremiumCatalogueCsv::class, 'componentNamesFor');
        $componentNamesFor->setAccessible(true);
        $system = [
            'parts' => [
                ['category' => 'cpu', 'name' => 'AMD Ryzen 5 8500G'],
                ['category' => 'motherboard', 'name' => 'Gigabyte A520M K V2'],
                ['category' => 'psu', 'name' => 'Deepcool PL750D'],
                ['category' => 'case', 'name' => 'Montech AIR 100 ARGB'],
                ['category' => 'cooler', 'name' => 'ID-COOLING FROSTFLOW X'],
            ],
        ];

        $this->assertSame('Deepcool PL750D', $componentNamesFor->invoke($command, $system, ['psu']));
        $this->assertSame('Montech AIR 100 ARGB', $componentNamesFor->invoke($command, $system, ['case']));
        $this->assertSame('Gigabyte A520M K V2', $componentNamesFor->invoke($command, $system, ['motherboard']));
        $this->assertSame('ID-COOLING FROSTFLOW X', $componentNamesFor->invoke($command, $system, ['cooler']));
    }

    public function test_customer_descriptions_list_parts_without_exposing_part_costs(): void
    {
        $command = new ExportPremiumCatalogueCsv();
        $shopifyBody = new ReflectionMethod(ExportPremiumCatalogueCsv::class, 'shopifyBody');
        $shopifyBody->setAccessible(true);
        $plainDescription = new ReflectionMethod(ExportPremiumCatalogueCsv::class, 'plainDescription');
        $plainDescription->setAccessible(true);
        $row = [
            'product_name' => 'PCTechGuy Apex 1440p #1',
            'usage_label' => 'Gaming',
            'complete_price_gbp' => '1800.00',
            'parts_full' => 'Cpu: AMD Ryzen 5 (GBP 120.00) | Gpu: Radeon 7900 (GBP 650.00)',
            'image_url' => 'https://cdn.shopify.com/example.jpg',
        ];

        foreach ([$shopifyBody->invoke($command, $row), $plainDescription->invoke($command, $row)] as $description) {
            $this->assertStringContainsString('AMD Ryzen 5', $description);
            $this->assertStringContainsString('Radeon 7900', $description);
            $this->assertStringNotContainsString('GBP 120.00', $description);
            $this->assertStringNotContainsString('GBP 650.00', $description);
            $this->assertStringContainsString('AI-generated illustrative concept', $description);
            $this->assertStringContainsString('before delivery', $description);
            $this->assertStringNotContainsString('Review this draft', $description);
        }
    }
}
