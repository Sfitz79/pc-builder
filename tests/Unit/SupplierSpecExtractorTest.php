<?php

namespace Tests\Unit;

use App\Models\Component;
use App\Services\BuildPolicyGate;
use App\Services\SupplierImporter\SpecExtractor;
use Tests\TestCase;

class SupplierSpecExtractorTest extends TestCase
{
    public function test_normalizes_storage_capacity_and_interface_for_the_build_gate(): void
    {
        $spec = (new SpecExtractor())->extract($this->storageDetails('1 TB', 'PCI Express 4.0'));

        $this->assertSame('1000 GB', $spec['specs']['capacity']);
        $this->assertSame('1 TB', $spec['specs']['capacity_raw']);
        $this->assertSame('PCIe 4.0', $spec['interface']);

        $storage = new Component();
        $storage->name = $spec['name'];
        $storage->storage_type = $spec['storage_type'];
        $storage->interface = $spec['interface'];
        $storage->specs = $spec['specs'];

        $this->assertTrue(app(BuildPolicyGate::class)->storageAllowed($storage)['ok']);
    }

    public function test_storage_capacity_without_a_unit_fails_closed(): void
    {
        $spec = (new SpecExtractor())->extract($this->storageDetails('1000', 'Serial ATA'));

        $this->assertSame('', $spec['specs']['capacity']);
        $this->assertSame('SATA', $spec['interface']);

        $storage = new Component();
        $storage->name = $spec['name'];
        $storage->storage_type = $spec['storage_type'];
        $storage->interface = $spec['interface'];
        $storage->specs = $spec['specs'];

        $this->assertFalse(app(BuildPolicyGate::class)->storageAllowed($storage)['ok']);
    }

    private function storageDetails(string $capacity, string $interface): array
    {
        return [
            'data' => [
                'GeneralInfo' => [
                    'Brand' => 'Example',
                    'ProductName' => 'Example NVMe SSD',
                    'Category' => ['Name' => ['Value' => 'Internal Solid State Drives']],
                ],
                'FeaturesGroups' => [[
                    'Features' => [
                        [
                            'Feature' => ['Name' => ['Value' => 'SSD capacity']],
                            'PresentationValue' => $capacity,
                        ],
                        [
                            'Feature' => ['Name' => ['Value' => 'Interface']],
                            'PresentationValue' => $interface,
                        ],
                    ],
                ]],
            ],
        ];
    }
}
