<?php

namespace Tests\Feature\Shipping;

use App\Models\BusinessSetting;
use App\Models\Container;
use App\Models\ContainerFreightBill;
use App\Models\ErpNotification;
use App\Models\FxRate;
use App\Models\JournalEntry;
use App\Models\Party;
use App\Models\SupplierOrder;
use App\Security\Roles;
use App\Services\Reports\ProfitQueries;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 2.12 (spec §5.10): the container is not invoiced before the shipping agent's freight bill is in;
 * inland and sea freight, each in its currency, go to the agent's statement as payable; the people who
 * invoice are told; the container is invoiced by selling price or by a commission.
 */
class FreightBillTest extends TestCase
{
    use RefreshDatabase, SeedsReference, ShippingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** @return array{0: Container, 1: Party, 2: SupplierOrder} */
    private function loadedContainer($manager): array
    {
        $client = Party::factory()->client()->create(['name' => 'Riyadh Home']);
        [, $order, [$line]] = $this->orderFor($client, [['name' => 'Kettle', 'cartons' => 10, 'price' => '20.0000']]);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment, ['container_no' => 'MSCU1234566']);
        $this->book($shipment, $order, $manager);
        $this->receive($line, 10);
        $this->actingAs($manager)->post(route('containers.loads.store', $container), [
            'supplier_order_line_id' => $line->id, 'cartons' => 10, 'loaded_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        return [$container, $client, $order];
    }

    public function test_the_freight_bill_completes_the_costs_goes_to_the_agent_and_opens_the_invoice(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        $accountant = $this->userWithRole(Roles::ACCOUNTANT);
        $owner = $this->userWithRole(Roles::SALES);
        [$container, $client] = $this->loadedContainer($manager);
        $client->forceFill(['account_manager_id' => $owner->id])->save();
        $agent = Party::factory()->shippingCompany()->create(['name' => 'Ningbo Line']);
        $notAgent = Party::factory()->supplier()->create();
        FxRate::create(['currency' => 'CNY', 'rate_date' => now()->subMonth()->toDateString(), 'rate' => '0.140000', 'created_by' => $manager->id]);

        // Not invoiced before the freight bill: the page says so, the invoice refuses.
        $this->actingAs($manager)->get(route('containers.show', $container))->assertOk()
            ->assertSee('Freight bill')->assertSee('Record the shipping agent');
        $this->actingAs($manager)->get(route('containers.invoice', [$container, 'client' => $client->id]))->assertOk()
            ->assertSee('Record the shipping agent')->assertDontSee('Total due');

        // The bill needs the agent, an amount and its document.
        $base = ['agent_id' => $agent->id, 'bill_no' => 'NL-778', 'bill_date' => now()->toDateString(),
            'inland_amount' => '1200', 'inland_currency' => 'CNY', 'sea_amount' => '2500.50', 'sea_currency' => 'USD'];
        $doc = fn () => UploadedFile::fake()->create('bill.pdf', 30);
        $store = fn (array $data) => $this->actingAs($manager)->post(route('containers.freight-bills.store', $container), $data);
        $store($base)->assertSessionHasErrors('document');
        $store(['agent_id' => $notAgent->id, 'document' => $doc()] + $base)->assertSessionHasErrors('agent_id');
        $store(['inland_amount' => '', 'sea_amount' => '', 'document' => $doc()] + $base)->assertSessionHasErrors('sea_amount');
        $store(['sea_amount' => '10.005', 'document' => $doc()] + $base)->assertSessionHasErrors('sea_amount');
        $store($base + ['document' => $doc()])->assertSessionHasNoErrors();
        $bill = ContainerFreightBill::query()->sole();
        $this->assertSame(['freight_bill'], $bill->attachments()->pluck('kind')->all());
        $store($base + ['document' => $doc()])->assertSessionHasErrors('agent_id');

        // The client's account manager is told the container can be invoiced.
        $this->assertTrue(ErpNotification::query()->where('user_id', $owner->id)->where('title', 'like', '%MSCU1234566 is ready to invoice%')->exists());

        // The invoice opens, at the selling price; the bill not posted yet is a warning.
        $this->actingAs($manager)->get(route('containers.show', $container))->assertSee('not posted to the shipping agent');
        $this->actingAs($manager)->get(route('containers.invoice', [$container, 'client' => $client->id]))->assertOk()
            ->assertSee('<h1>INVOICE</h1>', false)->assertSee('Riyadh Home')->assertSee('2,400.00');

        // Accounting posts it to the agent's statement: inland in RMB, sea in USD.
        $this->actingAs($accountant)->post(route('accounting.to-post.freight-bill', $bill))->assertSessionHas('success');
        $entry = JournalEntry::query()->where('source_type', 'container_freight_bill')->sole();
        $credits = $entry->lines()->with('account')->where('credit', '>', 0)->orderBy('id')->get();
        $this->assertSame([['2301', 'CNY', '1200.0000', $agent->id], ['2301', 'USD', '2500.5000', $agent->id]],
            $credits->map(fn ($l) => [$l->account->code, $l->currency, (string) $l->amount_currency, $l->party_id])->all());
        $this->assertSame('2668.5000', app(ProfitQueries::class)->containerCosts([$container->id])[$container->id]);
        $this->actingAs($manager)->get(route('containers.show', $container))->assertDontSee('not posted to the shipping agent')->assertSee('On the agent');

        // The bill never changes, and is voided only once its entry is reversed.
        $this->assertRefused(fn () => DB::table('container_freight_bills')->where('id', $bill->id)->update(['sea_amount' => 1]));
        $this->assertRefused(fn () => DB::table('container_freight_bills')->where('id', $bill->id)->delete());
        $this->actingAs($manager)->post(route('containers.freight-bills.void', $bill), ['reason' => 'Wrong amount'])
            ->assertSessionHasErrors(['reason' => __('This document is posted. Reverse its journal entry on the Accounting screen first.')]);
    }

    public function test_a_container_is_invoiced_by_commission_once_its_base_is_decided(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        [$container, $client, $order] = $this->loadedContainer($manager);
        $agent = Party::factory()->shippingCompany()->create();
        $this->actingAs($manager)->post(route('containers.freight-bills.store', $container), [
            'agent_id' => $agent->id, 'bill_date' => now()->toDateString(), 'sea_amount' => '1800', 'sea_currency' => 'USD',
            'document' => UploadedFile::fake()->create('bill.pdf', 30),
        ])->assertSessionHasNoErrors();

        $this->actingAs($manager)->put(route('containers.invoice-basis', $container), ['invoice_basis' => 'commission'])->assertSessionHasErrors('commission_rate');
        $this->actingAs($manager)->put(route('containers.invoice-basis', $container), ['invoice_basis' => 'commission', 'commission_rate' => '5'])->assertSessionHasNoErrors();
        $this->assertSame(['commission', '5.0000'], [$container->fresh()->invoice_basis, (string) $container->fresh()->commission_rate]);

        // What the commission is a percentage of is MASDAR's to say (Q-T7): until then it waits.
        $this->actingAs($manager)->get(route('containers.invoice', [$container, 'client' => $client->id]))->assertSee('Choose on Lists &amp; options what the commission', false);

        // Of the goods' value: the PI prices, then 5%.
        BusinessSetting::current()->fill(['commission_base' => 'value'])->save();
        $this->actingAs($manager)->get(route('containers.invoice', [$container, 'client' => $client->id]))->assertOk()
            ->assertSee("Commission 5% of the goods' value", false)->assertSee('2,400.00')->assertSee('120.00')->assertSee('2,520.00');

        // Of the goods' cost: the order contract's prices, in the PI currency.
        // 70 RMB a piece at 0.14 is 9.80 USD; 120 pieces 1,176.00; 5% is 58.80. Without a rate it says so.
        DB::table('supplier_orders')->where('id', $order->id)->update(['currency' => 'CNY']);
        DB::table('supplier_order_lines')->where('supplier_order_id', $order->id)->update(['unit_price' => '70.0000']);
        BusinessSetting::current()->fill(['commission_base' => 'cost'])->save();
        $this->actingAs($manager)->get(route('containers.invoice', [$container, 'client' => $client->id]))->assertSessionHasErrors('invoice');
        FxRate::create(['currency' => 'CNY', 'rate_date' => now()->subMonth()->toDateString(), 'rate' => '0.140000', 'created_by' => $manager->id]);
        $this->actingAs($manager)->get(route('containers.invoice', [$container, 'client' => $client->id]))->assertOk()
            ->assertSee("of the goods' cost", false)->assertSee('1,176.00')->assertSee('58.80')->assertSee('1,234.80');
    }

    private function assertRefused(callable $write): void
    {
        DB::beginTransaction();
        try {
            $write();
            $this->fail('The database accepted a write it must refuse.');
        } catch (QueryException) {
            $this->assertTrue(true);
        } finally {
            DB::rollBack();
        }
    }
}
