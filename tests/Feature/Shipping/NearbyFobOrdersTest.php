<?php

namespace Tests\Feature\Shipping;

use App\Models\BusinessSetting;
use App\Models\Party;
use App\Models\SupplierOrder;
use App\Security\Roles;
use App\Services\Shipping\NearbyOrders;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 2.9 (spec §5.10): a container loading FOB orders at a factory is offered the open FOB orders
 * of factories nearby (within the setting's km, or in the same city when a place has no map
 * position) that are not booked yet, with whether they fit what is left; booking one puts it on the
 * shipment's plan.
 */
class NearbyFobOrdersTest extends TestCase
{
    use RefreshDatabase, SeedsReference, ShippingFixtures;

    private function factoryAt(string $name, ?string $lat, ?string $lng, ?string $city = 'Yiwu'): Party
    {
        return Party::factory()->supplier()->create(['name' => $name, 'latitude' => $lat, 'longitude' => $lng, 'city' => $city]);
    }

    private function fobOrder(Party $factory, int $cartons, string $cbm = '0.5000'): SupplierOrder
    {
        [, $order] = $this->orderFor(null, [['cartons' => $cartons, 'cbm' => $cbm, 'kg' => '10.0000']]);
        $order->update(['supplier_id' => $factory->id, 'load_from' => 'factory', 'status' => 'open']);

        return $order;
    }

    public function test_orders_of_factories_nearby_are_suggested_with_whether_they_fit(): void
    {
        $logistics = $this->userWithRole(Roles::LOGISTICS);
        $anchor = $this->factoryAt('Yiwu Bright Housewares', '29.306800', '120.075100');   // Yiwu
        $near = $this->factoryAt('Yiwu Glassworks', '29.350000', '120.100000');             // ~5 km
        $far = $this->factoryAt('Ningbo Plastics', '29.868300', '121.544000');              // ~155 km
        $sameCity = $this->factoryAt('Yiwu Market Booth', null, null, 'Yiwu');               // no position, same city
        $elsewhere = $this->factoryAt('Shantou Toys', null, null, 'Shantou');

        $first = $this->fobOrder($anchor, 40, '1.0000');            // 40 CBM booked and planned
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment, ['container_type' => '40HQ']);
        $this->book($shipment, $first, $logistics);

        $fits = $this->fobOrder($near, 20, '1.0000');               // 20 CBM: fits the 28 left
        $tooBig = $this->fobOrder($near, 40, '1.0000');             // 40 CBM: does not
        $this->fobOrder($far, 10);
        $cityOrder = $this->fobOrder($sameCity, 10);
        $this->fobOrder($elsewhere, 10);
        $warehouseOrder = $this->fobOrder($near, 10);
        $warehouseOrder->update(['load_from' => null]);
        $booked = $this->fobOrder($near, 10);
        $this->book($this->shipmentWith(), $booked, $logistics);

        $this->actingAs($logistics)->put(route('containers.plan.update', $container), ['plan' => [$first->lines()->first()->id => '40']])->assertSessionHasNoErrors();

        $result = app(NearbyOrders::class)->for($container, null);
        $this->assertSame(0, bccomp('28', (string) $result['left_cbm'], 4));
        $this->assertSame([$fits->id, $cityOrder->id, $tooBig->id], $result['rows']->pluck('id')->all());
        $row = $result['rows']->firstWhere('id', $fits->id);
        $this->assertTrue($row->fits);
        $this->assertLessThanOrEqual(10, $row->distance_km);
        $this->assertFalse($result['rows']->firstWhere('id', $tooBig->id)->fits);
        $this->assertNull($result['rows']->firstWhere('id', $cityOrder->id)->distance_km);

        // Wider: the Ningbo factory comes in.
        BusinessSetting::current()->fill(['fob_nearby_km' => 200])->save();
        $this->assertCount(4, app(NearbyOrders::class)->for($container, null)['rows']);
        BusinessSetting::current()->fill(['fob_nearby_km' => 50])->save();

        // On the page, and booked onto the shipment from there, back on the plan.
        $this->actingAs($logistics)->get(route('containers.show', $container))->assertOk()
            ->assertSee('FOB orders nearby')->assertSee($fits->number)->assertSee('Does not fit');
        $this->actingAs($logistics)->post(route('shipments.orders.store', $shipment), ['supplier_order_id' => $fits->id, 'container_id' => $container->id])
            ->assertRedirect(route('containers.show', $container).'#plan');
        $this->assertTrue(DB::table('shipment_orders')->where(['shipment_id' => $shipment->id, 'supplier_order_id' => $fits->id])->exists());
        $this->assertNotContains($fits->id, app(NearbyOrders::class)->for($container, null)['rows']->pluck('id')->all());
    }

    public function test_a_factory_has_both_coordinates_or_neither(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        $factory = $this->factoryAt('Yiwu Bright Housewares', null, null);

        $this->actingAs($manager)->put(route('suppliers.update', $factory), [
            'name' => $factory->name, 'country' => 'CN', 'latitude' => '29.3068',
        ])->assertSessionHasErrors('longitude');
        $this->actingAs($manager)->put(route('suppliers.update', $factory), [
            'name' => $factory->name, 'country' => 'CN', 'latitude' => '29.3068', 'longitude' => '120.0751',
        ])->assertSessionHasNoErrors();
        $this->assertSame('29.306800', (string) $factory->fresh()->latitude);

        $this->expectException(QueryException::class);
        DB::table('parties')->where('id', $factory->id)->update(['longitude' => null]);
    }
}
