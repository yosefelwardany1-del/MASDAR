<?php

namespace Tests\Feature\Orders;

use App\Models\OrderStepDefinition;
use App\Models\Party;
use App\Models\ProformaInvoice;
use App\Models\SupplierOrder;
use App\Security\Roles;
use App\Services\Orders\OrderBoard;
use App\Support\IO\Spreadsheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsReference;
use Tests\Feature\Shipping\ShippingFixtures;
use Tests\TestCase;

/**
 * S7 section 4 (spec §5.10): every client order with the stage it has reached, coloured done, in
 * progress or needs action, searched and filtered, and exported to Excel — as are the order
 * contracts and the container boards.
 */
class OrderBoardTest extends TestCase
{
    use RefreshDatabase, SeedsReference, ShippingFixtures;

    private function sheet($response): array
    {
        $response->assertOk()->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $path = tempnam(sys_get_temp_dir(), 'ob').'.xlsx';
        file_put_contents($path, $response->getContent());
        $rows = Spreadsheet::parseAssoc($path);
        @unlink($path);

        return $rows;
    }

    public function test_each_order_shows_its_stage_and_what_holds_it(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        $sales = $this->userWithRole(Roles::SALES);
        $mine = Party::factory()->client()->create(['name' => 'Mine Trading', 'account_manager_id' => $sales->id]);
        $other = Party::factory()->client()->create(['name' => 'Other Trading']);

        // An order in production with a late step; an order only issued; a draft, not on the board.
        [$late, $order] = $this->orderFor($mine, [['name' => 'Kettle', 'cartons' => 10]]);
        $this->pay($late, '12000');
        DB::table('proforma_invoices')->where('id', $late->id)->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        $order->forceFill(['delivery_date' => Carbon::today()->subDays(2)])->save();
        $this->receive($order->lines->first(), 4);
        [$issued] = $this->orderFor($other, [['name' => 'Lamp']]);
        $draft = ProformaInvoice::factory()->create(['client_id' => $other->id]);
        $this->assertTrue(OrderStepDefinition::query()->where('active', true)->whereNotNull('due_offset_days')->exists());

        $rows = app(OrderBoard::class)->rows($manager)->keyBy('pi_number');
        $this->assertSame(['in_production', 'pi_sent'], [$rows[$late->pi_number]->stage, $rows[$issued->pi_number]->stage]);
        $this->assertSame(OrderBoard::ACTION, $rows[$late->pi_number]->tone);
        $this->assertSame(OrderBoard::PROGRESS, $rows[$issued->pi_number]->tone);
        $this->assertSame([10, 4, 0], [$rows[$late->pi_number]->ordered, $rows[$late->pi_number]->received, $rows[$late->pi_number]->loaded]);
        $this->assertArrayNotHasKey($draft->pi_number, $rows->all());

        $page = $this->actingAs($manager)->get(route('orders.board'))->assertOk();
        $page->assertSee('Order board')->assertSee($late->pi_number)->assertSee($issued->pi_number)->assertSee('Needs action');
        $this->actingAs($manager)->get(route('orders.board', ['stage' => 'pi_sent']))->assertOk()
            ->assertSee($issued->pi_number)->assertDontSee($late->pi_number);
        $this->actingAs($manager)->get(route('orders.board', ['tone' => 'action']))->assertOk()
            ->assertSee($late->pi_number)->assertDontSee($issued->pi_number);
        $this->actingAs($manager)->get(route('orders.board', ['search' => 'Other']))->assertOk()
            ->assertSee($issued->pi_number)->assertDontSee($late->pi_number);

        // A salesperson limited to own clients sees only theirs, on the page and in the file.
        $this->actingAs($sales)->get(route('orders.board'))->assertOk()->assertSee($late->pi_number)->assertDontSee($issued->pi_number);
        $file = $this->sheet($this->actingAs($sales)->get(route('orders.board', ['export' => 'xlsx'])));
        $this->assertCount(1, $file);
        $this->assertSame($late->pi_number, $file[0]['PI number']);
        $this->assertSame('10', (string) $file[0]['Cartons ordered']);
    }

    public function test_the_order_contract_and_container_boards_export_what_they_show(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        $sales = $this->userWithRole(Roles::SALES);
        [, $order, [$line]] = $this->orderFor(null, [['name' => 'Kettle']]);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment, ['container_no' => 'MSKU1234565']);
        $this->book($shipment, $order, $manager);

        $orders = $this->sheet($this->actingAs($manager)->get(route('supplier-orders.index', ['export' => 'xlsx'])));
        $this->assertSame([SupplierOrder::query()->sole()->number], array_column($orders, 'Order contract'));
        $this->assertArrayHasKey('Factory', $orders[0]);
        $this->assertArrayHasKey(OrderStepDefinition::query()->where('active', true)->orderBy('sort')->first()->name, $orders[0]);

        $containers = $this->sheet($this->actingAs($manager)->get(route('containers.index', ['export' => 'xlsx'])));
        $this->assertSame(['MSKU1234565'], array_column($containers, 'Container'));

        // A salesperson without clients in them gets an empty file.
        $this->assertSame([], $this->sheet($this->actingAs($sales)->get(route('containers.index', ['export' => 'xlsx']))));
    }
}
