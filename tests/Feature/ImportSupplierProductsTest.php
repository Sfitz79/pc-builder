<?php
namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportSupplierProductsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_does_not_create_products()
    {
        Storage::fake('public');
        $before = Product::count();
        $this->artisan('import:supplier-products');
        $this->assertEquals($before, Product::count());
    }

    public function test_forced_import_creates_product()
    {
        Storage::fake('public');
        $before = Product::count();
        $this->artisan('import:supplier-products', ['--force' => true]);
        $this->assertGreaterThan($before, Product::count());
    }
}
