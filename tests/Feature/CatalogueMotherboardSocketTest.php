<?php

namespace Tests\Feature;

use App\Models\Component;
use App\Services\AIRecommendationService;
use App\Services\CatalogueGate;
use Illuminate\Support\Collection;
use ReflectionMethod;
use Tests\TestCase;

class CatalogueMotherboardSocketTest extends TestCase
{
    public function test_board_socket_is_derived_from_model_name_not_stale_database_socket(): void
    {
        $service = app(AIRecommendationService::class);
        $fitsSocket = new ReflectionMethod(AIRecommendationService::class, 'fitsSocket');
        $fitsSocket->setAccessible(true);
        $board = new Component([
            'name' => 'Gigabyte A520M K V2',
            'socket' => 'AM5',
        ]);

        $this->assertSame('AM5', CatalogueGate::cpuSocket('AMD Ryzen 5 8500G'));
        $this->assertSame('AM4', CatalogueGate::boardSocket($board->name));
        $this->assertFalse($fitsSocket->invoke($service, 'motherboard', $board, 'AM5'));
        $this->assertTrue($fitsSocket->invoke($service, 'motherboard', $board, 'AM4'));
    }

    public function test_cheapest_board_fallback_never_returns_a_socket_mismatch(): void
    {
        $service = app(AIRecommendationService::class);
        $pickBoard = new ReflectionMethod(AIRecommendationService::class, 'cheapestCompatibleMotherboard');
        $pickBoard->setAccessible(true);
        $boards = new Collection([
            new Component([
                'name' => 'Gigabyte A520M K V2',
                'socket' => 'AM5',
                'price' => 42.99,
            ]),
        ]);

        $this->assertNull($pickBoard->invoke($service, $boards, 'AM5'));
    }
}
