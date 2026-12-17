<?php

namespace Tests\Feature\Shipping;

use App\Models\Container;
use App\Models\ContainerPlanLine;
use App\Models\SupplierOrderLine;
use App\Models\User;
use App\Services\Shipping\ContainerPlanQueries;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\MasdarDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S5 1.6: the customer manager plans what goes into a container before loading, sees how full it
 * will be, prints the planned list, and compares it with what was loaded.
 */
class ContainerPlanTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    private User $manager;

    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoUsersSeeder::class);
        $this->seed(MasdarDemoSeeder::class);
        app()->setLocale('en');
        User::query()->update(['locale' => 'en']);
        $this->manager = User::where('email', 'manager@example.test')->sole();
        $this->container = Container::query()->whereNotNull('container_no')->firstOrFail();
    }

    public function test_a_container_is_planned_printed_and_compared_with_its_loads(): void
    {
        $lines = app(ContainerPlanQueries::class)->lines($this->container, null);
        $this->assertNotEmpty($lines, 'every line of the orders booked on its shipment can be planned');
        $first = $lines->first();
        $id = $first->supplier_order_line_id;

        $this->actingAs($this->manager)->get(route('containers.show', $this->container))->assertOk()->assertSee('Loading plan')->assertSee($first->supplier_order_number);
        $this->actingAs($this->manager)->put(route('containers.plan.update', $this->container), ['plan' => [$id => '10']])->assertSessionHasNoErrors();
        $this->assertSame('10.0000', (string) ContainerPlanLine::where('container_id', $this->container->id)->sole()->cartons);

        $totals = app(ContainerPlanQueries::class)->totals(app(ContainerPlanQueries::class)->lines($this->container, null), null);
        $this->assertSame('10.0000', $totals['cartons']);
        $this->actingAs($this->manager)->get(route('containers.plan.print', $this->container))->assertOk()
            ->assertSee('CONTAINER LOADING PLAN')->assertSee($first->supplier_order_number)->assertSee($first->pi_number);

        // Leaving a line empty takes it out of the plan.
        $this->actingAs($this->manager)->put(route('containers.plan.update', $this->container), ['plan' => [$id => '']])->assertSessionHasNoErrors();
        $this->assertSame(0, ContainerPlanLine::count());
    }

    public function test_a_plan_stays_within_the_orders_booked_on_the_shipment(): void
    {
        $first = app(ContainerPlanQueries::class)->lines($this->container, null)->first();
        $page = route('containers.show', $this->container);

        // No more cartons than the order contract has, said next to the line.
        $too = bcadd((string) $first->ordered, '1', 0);
        $this->actingAs($this->manager)->from($page)->put(route('containers.plan.update', $this->container), ['plan' => [$first->supplier_order_line_id => $too]])
            ->assertSessionHasErrors("plan.{$first->supplier_order_line_id}");

        // A line of an order not booked on this shipment is refused, here and by the database.
        $stranger = SupplierOrderLine::factory()->create();
        $this->actingAs($this->manager)->from($page)->put(route('containers.plan.update', $this->container), ['plan' => [$stranger->id => '1']])
            ->assertSessionHasErrors("plan.{$stranger->id}");
        DB::beginTransaction();
        try {
            DB::table('container_plan_lines')->insert(['container_id' => $this->container->id, 'supplier_order_line_id' => $stranger->id, 'cartons' => 1,
                'planned_by' => $this->manager->id, 'created_at' => now(), 'updated_at' => now()]);
            $this->fail('the database accepted a line of an order not booked on the shipment');
        } catch (QueryException) {
            $this->assertTrue(true);
        } finally {
            DB::rollBack();
        }

        // Someone who only sees containers reads the plan but cannot change it.
        $sales = User::where('email', 'sales@example.test')->sole();
        if ($sales->can('containers.view') && ! $sales->can('containers.edit')) {
            $this->actingAs($sales)->put(route('containers.plan.update', $this->container), ['plan' => [$first->supplier_order_line_id => '1']])->assertForbidden();
        }
    }
}
