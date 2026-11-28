<?php
namespace Tests\Feature;
use App\Models\{Category,Component,Manufacturer};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class CheckoutCompatibilityGateTest extends TestCase
{
    use RefreshDatabase;
    private function parts(): array
    {
        $maker=Manufacturer::create(['name'=>'Checkout Test','slug'=>'checkout-test']);$parts=[];
        foreach(Component::REQUIRED_CATEGORIES as $slug){
            $category=Category::create(['name'=>$slug,'slug'=>$slug]);
            $part=Component::create(['category_id'=>$category->id,'manufacturer_id'=>$maker->id,'name'=>$slug==='cpu'?'AMD Ryzen 5 7600':($slug==='motherboard'?'MSI MAG B550 TOMAHAWK':'Test '.$slug),'slug'=>'checkout-test-'.$slug,'active'=>true,'stock'=>10,'price'=>100,'specs'=>[]]);
            $parts[]=['category'=>$slug,'id'=>$part->id];
        }
        return $parts;
    }
    public function test_incompatible_order_is_rejected_before_any_build_or_order_is_saved(): void
    {
        $this->postJson('/builder/orders',['components'=>$this->parts()])->assertStatus(422)->assertJsonPath('compatibility.cpuMotherboard',false);
        $this->assertDatabaseCount('orders',0);$this->assertDatabaseCount('builds',0);
    }
    public function test_inactive_component_is_rejected_before_any_order_is_saved(): void
    {
        $parts=$this->parts();Component::find($parts[0]['id'])->update(['active'=>false]);
        $this->postJson('/builder/orders',['components'=>$parts])->assertStatus(422);
        $this->assertDatabaseCount('orders',0);$this->assertDatabaseCount('builds',0);
    }
    public function test_no_graphics_card_is_rejected_for_a_non_apu_cpu(): void
    {
        $parts=array_values(array_filter($this->parts(),fn($part)=>$part['category']!=='gpu'));
        $this->postJson('/builder/orders',['components'=>$parts])->assertStatus(422);
        $this->assertDatabaseCount('orders',0);$this->assertDatabaseCount('builds',0);
    }
    public function test_out_of_stock_component_is_rejected_before_any_order_is_saved(): void
    {
        $parts=$this->parts();Component::find($parts[0]['id'])->update(['stock'=>0]);
        $this->postJson('/builder/orders',['components'=>$parts])->assertStatus(422);
        $this->assertDatabaseCount('orders',0);$this->assertDatabaseCount('builds',0);
    }
    public function test_verified_apu_without_discrete_gpu_can_create_a_checked_draft(): void
    {
        $parts=array_values(array_filter($this->parts(),fn($part)=>$part['category']!=='gpu'));
        Component::find($parts[0]['id'])->update(['name'=>'AMD Ryzen 5 8600G']);
        $compatibility=\Mockery::mock(\App\Services\CompatibilityService::class)->makePartial();
        $compatibility->shouldReceive('summary')->once()->andReturn(array_fill_keys(['cpuMotherboard','ramSupported','powerEnough','gpuClearance','coolerMount','storageSupported','pcieSlot','ramSpeedOptimal','gpuPowerConnector','formFactorFits'],true));
        $this->app->instance(\App\Services\CompatibilityService::class,$compatibility);
        $pricing=\Mockery::mock(\App\Services\BuildPricingService::class);
        $pricing->shouldReceive('sourcedParts')->once()->andReturn(['total'=>700,'snapshots'=>array_fill_keys(array_column($parts,'id'),100)]);
        $pricing->shouldReceive('completePrice')->once()->with(700)->andReturn(1000.0);
        $pricing->shouldReceive('foldedDelivery')->once()->andReturn(250.0);
        $this->app->instance(\App\Services\BuildPricingService::class,$pricing);
        $this->postJson('/builder/orders',['components'=>$parts])->assertCreated()->assertJsonCount(7,'line_items');
        $this->assertDatabaseCount('orders',1);$this->assertDatabaseCount('builds',1);
    }
}
