<?php

namespace Tests\Feature\Invariants;

use App\Models\AuditLog;
use App\Models\Container;
use App\Models\ContainerLoad;
use App\Models\SupplierOrder;
use App\Security\Roles;
use App\Services\Shipping\ContainerTrackingService;
use App\Services\Shipping\ShipmentService;
use App\Services\SupplierOrders\SupplierOrderService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SeedsReference;
use Tests\Feature\Shipping\ShippingFixtures;
use Tests\TestCase;

/**
 * S7 section 6 (spec §5.10): closed records change only with a permission and a reason. A container
 * on board keeps its number, type, seal, client and loads unless someone who approves containers
 * gives the reason; an order contract completed or cancelled opens again only with a reason.
 * PostgreSQL refuses the change without the reason, whatever path it takes.
 */
class ClosedRecordsTest extends TestCase
{
    use RefreshDatabase, SeedsReference, ShippingFixtures;

    private function shippedContainer(): array
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        [, $order, [$line]] = $this->orderFor(null, [['name' => 'Kettle', 'cartons' => 10]]);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment, ['container_no' => 'MSKU1234565']);
        $this->book($shipment, $order, $manager);
        $this->receive($line, 10);
        app(ContainerTrackingService::class)->load($container, $line, '6', now()->toDateString(), $manager);
        foreach (['loaded_sealed', 'on_board'] as $status) {
            $this->actingAs($manager)->post(route('containers.events.store', $container), [
                'status' => $status, 'happened_at' => now()->subMinutes(5)->format('Y-m-d\TH:i'), 'warnings_seen' => 1,
            ])->assertSessionHasNoErrors();
        }

        return [$manager, $container->fresh(), $line];
    }

    private function refusedOn(string $field, callable $change): void
    {
        try {
            $change();
            $this->fail("The change went through without the {$field} it needs.");
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors());
        }
    }

    public function test_a_container_on_board_takes_loads_only_with_the_permission_and_a_reason(): void
    {
        [$manager, $container, $line] = $this->shippedContainer();
        $logistics = $this->userWithRole(Roles::LOGISTICS);
        $tracking = app(ContainerTrackingService::class);
        $today = now()->toDateString();

        $this->refusedOn('change_reason', fn () => $tracking->load($container, $line, '2', $today, $logistics, 'Forgot two cartons'));
        $this->refusedOn('change_reason', fn () => $tracking->load($container, $line, '2', $today, $manager));
        $this->refusedOn('change_reason', fn () => $tracking->unload($container, $line, '1', $today, $manager, '   '));

        $tracking->load($container, $line, '2', $today, $manager, 'Two cartons were loaded and not recorded');
        $tracking->unload($container, $line, '1', $today, $manager, 'One carton left at the port');
        $this->assertSame(7, (int) DB::table('container_loads')->where('container_id', $container->id)->sum('cartons'));
        $reasons = AuditLog::query()->where('model_type', $container->getMorphClass())->where('model_id', $container->id)
            ->whereIn('action', ['loaded', 'unloaded'])->orderBy('id')->get()->map(fn ($l) => $l->new_values['reason'] ?? null)->filter()->values()->all();
        $this->assertSame(['Two cartons were loaded and not recorded', 'One carton left at the port'], $reasons);

        // The database holds it whatever the path, and a reason never carries over to the next change.
        $this->expectException(QueryException::class);
        ContainerLoad::create(['container_id' => $container->id, 'supplier_order_line_id' => $line->id, 'cartons' => 1, 'loaded_on' => $today, 'user_id' => $manager->id]);
    }

    public function test_a_container_on_board_keeps_its_details_unless_a_reason_is_given(): void
    {
        [$manager, $container] = $this->shippedContainer();
        $logistics = $this->userWithRole(Roles::LOGISTICS);
        $service = app(ShipmentService::class);

        // Notes stay free; the number does not.
        $service->updateContainer($container, ['notes' => 'Vessel delayed at Ningbo'], $logistics);
        $this->refusedOn('change_reason', fn () => $service->updateContainer($container, ['container_no' => 'MSKU7712342'], $logistics));
        $this->actingAs($manager)->put(route('containers.update', $container), ['container_no' => 'MSKU7712342'])
            ->assertSessionHasErrors('change_reason');
        $this->assertSame('MSKU1234565', $container->fresh()->container_no);

        $this->actingAs($manager)->put(route('containers.update', $container), [
            'container_no' => 'MSKU7712342', 'notes' => 'Vessel delayed at Ningbo', 'change_reason' => 'The number was typed wrong',
        ])->assertSessionHasNoErrors();
        $this->assertSame('MSKU7712342', $container->fresh()->container_no);
        $this->actingAs($manager)->get(route('containers.edit', $container))->assertOk()->assertSee('Reason for changing a container on board');

        $this->expectException(QueryException::class);
        DB::table('containers')->where('id', $container->id)->update(['seal_no' => 'SEAL9']);
    }

    public function test_a_container_not_yet_on_board_changes_freely(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        [, $order, [$line]] = $this->orderFor(null, [['cartons' => 4]]);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment);
        $this->book($shipment, $order, $manager);
        $this->receive($line, 4);

        app(ContainerTrackingService::class)->load($container, $line, '4', now()->toDateString(), $this->userWithRole(Roles::LOGISTICS));
        DB::table('containers')->where('id', $container->id)->update(['seal_no' => 'SEAL1']);
        $this->assertSame('SEAL1', Container::query()->find($container->id)->seal_no);
        $this->actingAs($manager)->get(route('containers.show', $container))->assertOk()->assertDontSee('Reason for changing a container on board');
    }

    public function test_a_closed_order_contract_opens_again_only_with_a_reason(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        [, $order] = $this->orderFor(null, [['cartons' => 4]]);
        $orders = app(SupplierOrderService::class);
        $orders->complete($order, $manager);

        $this->refusedOn('reason', fn () => $orders->reopen($order->fresh(), $manager));
        $this->actingAs($manager)->post(route('supplier-orders.reopen', $order))->assertSessionHasErrors('reason');
        $this->assertSame('completed', $order->fresh()->status);

        $orders->reopen($order->fresh(), $manager, 'The factory sends ten more cartons');
        $this->assertSame('open', $order->fresh()->status);

        $orders->complete($order->fresh(), $manager);
        $this->expectException(QueryException::class);
        SupplierOrder::query()->whereKey($order->id)->update(['status' => 'open']);
    }
}
