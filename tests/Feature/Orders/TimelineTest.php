<?php

namespace Tests\Feature\Orders;

use App\Models\Party;
use App\Models\PartyNotice;
use App\Security\Roles;
use App\Services\Compliance\CertificateService;
use App\Services\Timeline\Timeline;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsReference;
use Tests\Feature\Shipping\ShippingFixtures;
use Tests\TestCase;

/**
 * S7 section 4 (spec §5.10): one file per order and per container, its stages, documents,
 * certificates and messages in time order — and only what the reader may see.
 */
class TimelineTest extends TestCase
{
    use RefreshDatabase, SeedsReference, ShippingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_an_order_and_its_container_keep_their_history_in_time_order(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        $sales = $this->userWithRole(Roles::SALES);
        $client = Party::factory()->client()->create(['name' => 'Gulf Home', 'account_manager_id' => $sales->id]);
        [$pi, $order, [$line]] = $this->orderFor($client, [['name' => 'Kettle', 'pi' => ['needs_pc' => true]]]);
        $order->supplier->forceFill(['name' => 'Yiwu Bright Factory'])->save();

        app(CertificateService::class)->record($line->piLine->product, ['supplier_id' => $order->supplier_id, 'number' => 'PC-77', 'expires_on' => now()->addYear()->toDateString()], $manager);
        $this->receive($line, 5);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment, ['container_no' => 'MSKU1234565', 'client_id' => null]);
        $this->book($shipment, $order, $manager);
        $this->actingAs($manager)->post(route('containers.loads.store', $container), [
            'supplier_order_line_id' => $line->id, 'cartons' => 5, 'loaded_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('containers.events.store', $container), [
            'status' => 'loaded_sealed', 'happened_at' => now()->subMinutes(5)->format('Y-m-d\TH:i'), 'warnings_seen' => 1,
        ])->assertSessionHasNoErrors();

        $titles = app(Timeline::class)->forPi($pi->fresh(), $manager)->pluck('title')->all();
        $issued = array_search('PI '.$pi->reference().' issued to the client', $titles, true);
        $loaded = array_search('5 cartons loaded in MSKU1234565', $titles, true);
        $this->assertNotFalse($issued);
        $this->assertNotFalse($loaded);
        $this->assertLessThan($loaded, $issued, 'oldest first');
        foreach (['Order contract '.$order->number.' made', 'PC PC-77 recorded for', '5 cartons received at the warehouse', 'MSKU1234565: ', 'Message to Gulf Home: Goods loaded'] as $needle) {
            $this->assertNotEmpty(array_filter($titles, fn ($t) => str_contains($t, $needle)), $needle);
        }

        // On the pages; the factory only for those who see suppliers.
        $this->actingAs($manager)->get(route('proforma-invoices.show', $pi))->assertOk()->assertSee('History')->assertSee('Yiwu Bright Factory');
        $salesPage = $this->actingAs($sales)->get(route('proforma-invoices.show', $pi))->assertOk();
        $salesPage->assertSee('PC PC-77 recorded for', false)->assertDontSee('Yiwu Bright Factory');

        // The container's file: its loads by PI and client, its statuses and messages.
        $mine = app(Timeline::class)->forContainer($container->fresh(), $sales)->pluck('title')->implode("\n");
        $this->assertStringContainsString('5 cartons of '.$pi->pi_number.' loaded', $mine);
        $this->assertStringContainsString('Message to Gulf Home', $mine);
        $this->actingAs($manager)->get(route('containers.show', $container))->assertOk()->assertSee('History')->assertSee('Container added to shipment');
        $this->assertSame(1, PartyNotice::query()->where('event', 'goods_loaded')->count(), 'the client was told what was loaded');
    }
}
