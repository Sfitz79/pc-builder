<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Component;
use App\Models\Manufacturer;
use App\Services\BuildPricingService;
use App\Services\MemoryFormFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemoryFormFactorCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_manual_selection_rejects_laptop_memory_but_allows_desktop_ddr4(): void
    {
        [$board, $short, $desktop] = $this->parts();
        $this->postJson('/builder/validate', ['selection' => [
            'motherboard' => ['id' => $board->id],
            'ram' => ['id' => $short->id, 'specs' => ['form_factor' => 'DIMM']],
        ]])->assertOk()->assertJsonPath('selectionValid', true)->assertJsonPath('ramSupported', false);

        $this->postJson('/builder/validate', ['selection' => [
            'motherboard' => ['id' => $board->id],
            'ram' => ['id' => $desktop->id],
        ]])->assertOk()->assertJsonPath('ramSupported', true);
    }

    public function test_quote_refuses_incompatible_memory_before_sourcing_prices(): void
    {
        [$board, $short] = $this->parts();
        $pricing = \Mockery::mock(BuildPricingService::class);
        $pricing->shouldNotReceive('sourcedParts');
        $this->app->instance(BuildPricingService::class, $pricing);

        $this->postJson('/builder/price', ['selection' => [
            'motherboard' => ['id' => $board->id],
            'ram' => ['id' => $short->id],
        ]])->assertUnprocessable()->assertJsonPath(
            'message', 'The selected memory module does not match the motherboard memory slot format.'
        );
    }

    public function test_short_slots_and_modules_are_normalised_without_using_board_size(): void
    {
        $short = ['specs' => ['form_factor' => '260-pin SO-DIMM']];
        $desktop = ['specs' => ['form_factor' => '288-pin UDIMM']];
        $board = ['specs' => ['form_factor' => 'Mini-ITX', 'memory_slot_type' => 'DDR4 SODIMM']];

        $this->assertTrue(MemoryFormFactor::fits($short, $board));
        $this->assertFalse(MemoryFormFactor::fits($desktop, $board));
        $this->assertFalse(MemoryFormFactor::fits($short, ['specs' => ['form_factor' => 'Mini-ITX']]));
        $this->assertTrue(MemoryFormFactor::fits($short, null));
    }

    private function parts(): array
    {
        $maker = Manufacturer::create(['name' => 'Memory fit fixture', 'slug' => 'memory-fit-fixture']);
        $motherboards = Category::create(['name' => 'Motherboard', 'slug' => 'motherboard']);
        $memory = Category::create(['name' => 'RAM', 'slug' => 'ram']);

        $make = static fn (Category $category, string $name, string $slug, array $specs) => Component::create([
            'category_id' => $category->id,
            'manufacturer_id' => $maker->id,
            'name' => $name,
            'slug' => $slug,
            'active' => true,
            'stock' => 10,
            'price' => 100,
            'specs' => $specs,
        ]);

        return [
            $make($motherboards, 'ASUS TUF Gaming B550-PLUS', 'asus-tuf-b550-plus-fixture', ['form_factor' => 'ATX', 'memory_type' => 'DDR4-SDRAM']),
            $make($memory, 'AD4S32008G22-DTGN', 'laptop-memory-fixture', ['form_factor' => '260-pin SO-DIMM', 'type' => 'DDR4', 'speed' => 3200]),
            $make($memory, 'Desktop DIMM kit', 'desktop-memory-fixture', ['form_factor' => '288-pin DIMM', 'type' => 'DDR4', 'speed' => 3200]),
        ];
    }
}
