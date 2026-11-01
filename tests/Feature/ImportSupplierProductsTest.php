<?php
namespace Tests\Feature;

use App\Models\Component;
use Database\Seeders\CategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportSupplierProductsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_does_not_create_components()
    {
        Storage::fake('public');
        $before = Component::count();
        $this->artisan('import:supplier-products');
        $this->assertEquals($before, Component::count());
    }

    public function test_forced_import_creates_component()
    {
        $this->seed(CategorySeeder::class);
        Storage::fake('public');
        $before = Component::count();
        $this->artisan('import:supplier-products', ['--force' => true]);
        $this->assertGreaterThan($before, Component::count());
    }
}
