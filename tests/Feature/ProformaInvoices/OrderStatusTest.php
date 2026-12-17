<?php

namespace Tests\Feature\ProformaInvoices;

use App\Models\Container;
use App\Models\ProformaInvoice;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Services\Orders\OrderStatus;
use Database\Seeders\DemoUsersSeeder;
use Database\Seeders\MasdarDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S5 1.10 and the meeting's order follow-up table: a PI's page shows its whole path — the stage, its
 * order contracts and their steps, cartons per line, and the containers holding its goods — to each
 * reader as far as they may see.
 */
class OrderStatusTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    private ProformaInvoice $pi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoUsersSeeder::class);
        $this->seed(MasdarDemoSeeder::class);
        app()->setLocale('en');
        User::query()->update(['locale' => 'en']);
        $this->pi = ProformaInvoice::query()->current()->whereHas('client', fn ($q) => $q->where('name', 'Gulf Home Trading LLC'))->sole();
    }

    public function test_the_pi_page_shows_the_orders_path(): void
    {
        $manager = User::where('email', 'manager@example.test')->sole();
        $status = app(OrderStatus::class)->for($this->pi, $manager);
        $order = SupplierOrder::query()->whereHas('supplier', fn ($q) => $q->where('name', 'Yiwu Bright Housewares Factory'))->sole();
        $container = Container::query()->whereNotNull('container_no')->first();

        $this->assertContains($status['stage'], ['in_production', 'shipped', 'delivered'], 'ordered from a factory, so at least in production');
        $this->assertSame(['pi_sent', 'confirmed', 'in_production', 'shipped', 'delivered'], OrderStatus::STAGES);
        $this->assertContains($order->id, array_map(fn ($o) => $o['order']->id, $status['orders']));
        $this->assertNotEmpty($status['lines']);
        $line = $status['lines'][0];
        $this->assertGreaterThan(0, (float) $line->on_order, 'its lines are on an order contract');

        $page = $this->actingAs($manager)->get(route('proforma-invoices.show', $this->pi))->assertOk()
            ->assertSee('Order status')->assertSee($order->number)->assertSee('Yiwu Bright Housewares Factory')->assertSee('Cartons per line');
        if ($status['containers'] !== []) {
            $page->assertSee($status['containers'][0]->container->container_no);
            $this->assertNotNull($container);
        }
    }

    public function test_each_reader_sees_only_what_they_may(): void
    {
        // Sales may not see factories: the order contracts show without the supplier's name.
        $sales = User::where('email', 'sales@example.test')->sole();
        DB::table('parties')->where('id', $this->pi->client_id)->update(['account_manager_id' => $sales->id]);
        $order = SupplierOrder::query()->whereHas('supplier', fn ($q) => $q->where('name', 'Yiwu Bright Housewares Factory'))->sole();
        $this->actingAs($sales)->get(route('proforma-invoices.show', $this->pi))->assertOk()
            ->assertSee('Order status')->assertSee($order->number)->assertDontSee('Yiwu Bright Housewares Factory');
        // Someone who sees PIs but not order contracts or containers sees the stage and the cartons only.
        $staff = User::where('email', 'staff@example.test')->sole();
        $staff->givePermissionTo('proforma_invoices.view');
        $status = app(OrderStatus::class)->for($this->pi, $staff->fresh());
        $this->assertSame([], $status['orders']);
        $this->assertSame([], $status['containers']);
        $this->assertNotEmpty($status['lines']);

        // A draft has no order status yet.
        $draft = ProformaInvoice::factory()->create(['client_id' => $this->pi->client_id, 'created_by' => $staff->id]);
        $this->actingAs(User::where('email', 'manager@example.test')->sole())->get(route('proforma-invoices.show', $draft))->assertOk()->assertDontSee('id="order-status"', false);
    }
}
