<?php

namespace Tests\Feature\SupplierOrders;

use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\User;
use App\Security\Roles;
use App\Services\Configuration\LookupService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S5 1.7: the customer manager decides whether an order contract's goods load directly at the
 * factory or go to one of MASDAR's preset warehouses — a list MASDAR fills on Lists & options.
 */
class WarehousesTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    public function test_an_order_contract_loads_at_the_factory_or_from_a_warehouse(): void
    {
        app()->setLocale('en');
        $manager = User::factory()->create(['locale' => 'en'])->assignRole(Roles::MANAGER);
        $order = SupplierOrder::factory()->create(['created_by' => $manager->id]);
        $line = SupplierOrderLine::factory()->create(['supplier_order_id' => $order->id]);
        $base = ['currency' => $order->currency];

        // Not decided until someone says; with no warehouse on the list, only the factory is offered.
        $this->actingAs($manager)->get(route('supplier-orders.show', $order))->assertOk()->assertSee('Loads from')->assertSee('Not decided yet');
        $this->assertSame(['factory' => 'At the factory'], SupplierOrder::loadFromOptions());
        $this->actingAs($manager)->put(route('supplier-orders.update', $order), $base + ['load_from' => 'factory'])->assertSessionHasNoErrors();
        $this->assertSame('At the factory', $order->fresh()->loadFromLabel());

        // MASDAR names its warehouses on Lists & options; an order can then go to one.
        app(LookupService::class)->create(['list' => 'warehouse', 'code' => 'yiwu-1', 'name' => 'Yiwu warehouse 1']);
        $this->actingAs($manager)->put(route('supplier-orders.update', $order), $base + ['load_from' => 'yiwu-1'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->get(route('supplier-orders.show', $order))->assertOk()->assertSee('Yiwu warehouse 1');
        $this->actingAs($manager)->get(route('goods-receipts.index', ['order' => $order->id]))->assertOk()
            ->assertSee('<datalist id="warehouse-names"><option value="Yiwu warehouse 1">', false);

        // Anywhere else is refused next to the field, and by the database.
        $this->actingAs($manager)->from(route('supplier-orders.show', $order))->put(route('supplier-orders.update', $order), $base + ['load_from' => 'nowhere'])
            ->assertSessionHasErrors('load_from');
        DB::beginTransaction();
        try {
            DB::table('supplier_orders')->where('id', $order->id)->update(['load_from' => 'nowhere']);
            $this->fail('the database accepted a warehouse that is not on the list');
        } catch (QueryException) {
            $this->assertTrue(true);
        } finally {
            DB::rollBack();
        }
        $this->assertNotNull($line->id);
    }
}
