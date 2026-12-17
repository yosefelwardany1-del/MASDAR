<?php

namespace Tests\Feature\Shipping;

use App\Models\BusinessSetting;
use App\Models\FreightOffer;
use App\Models\FreightQuote;
use App\Models\FreightRequest;
use App\Models\FxRate;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\Shipment;
use App\Models\User;
use App\Security\Roles;
use App\Services\Shipping\FreightQueries;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 2.8 (spec §5.10): shipping agents are asked for the inland transport and the sea freight,
 * their quotes are compared in the book currency with the cheapest valid one marked, the client is
 * sent the chosen options (without the agents' names) with the day all their goods are in, and the
 * client's choice is recorded and booked as a shipment with that agent. 68 CBM / 28 t are watched.
 */
class FreightRequestsTest extends TestCase
{
    use RefreshDatabase, SeedsReference, ShippingFixtures;

    private User $logistics;

    private Party $client;

    private Party $ningbo;

    private Party $yiwu;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logistics = $this->userWithRole(Roles::LOGISTICS);
        $this->client = Party::factory()->client()->create(['name' => 'Riyadh Home', 'language' => 'en']);
        $this->ningbo = Party::factory()->shippingCompany()->create(['name' => 'Ningbo Fast Forwarding']);
        $this->yiwu = Party::factory()->shippingCompany()->create(['name' => 'Yiwu Ocean Line']);
        FxRate::create(['currency' => 'CNY', 'rate_date' => now()->subMonth()->toDateString(), 'rate' => '0.140000', 'created_by' => $this->logistics->id]);
    }

    private function open(array $more = []): FreightRequest
    {
        $this->actingAs($this->logistics)->post(route('freight-requests.store'), $more + [
            'client_id' => $this->client->id, 'container_type' => '40HQ', 'containers' => 1, 'port_of_loading' => 'NGB',
            'port_of_discharge' => 'JED', 'ready_on' => today()->addDays(10)->toDateString(), 'cbm' => '60', 'kg' => '9000',
            'agent_ids' => [$this->ningbo->id, $this->yiwu->id],
        ])->assertSessionHasNoErrors();

        return FreightRequest::query()->latest('id')->firstOrFail();
    }

    private function quote(FreightRequest $request, Party $agent, array $more = []): FreightQuote
    {
        $this->actingAs($this->logistics)->post(route('freight-requests.quotes.store', $request), $more + [
            'agent_id' => $agent->id, 'inland_amount' => '3000', 'inland_currency' => 'CNY', 'sea_amount' => '2500', 'sea_currency' => 'USD',
            'valid_until' => today()->addDays(14)->toDateString(), 'transit_days' => 18, 'sailing_on' => today()->addDays(12)->toDateString(),
        ])->assertSessionHasNoErrors();

        return FreightQuote::query()->latest('id')->firstOrFail();
    }

    public function test_the_clients_goods_fill_the_request_and_too_few_containers_is_a_warning(): void
    {
        [, $order] = $this->orderFor($this->client, [['cartons' => 100, 'cbm' => '0.8000', 'kg' => '120.0000']]);
        $order->update(['delivery_date' => today()->addDays(9)->toDateString()]);

        $goods = app(FreightQueries::class)->clientGoods($this->client->id);
        $this->assertSame(0, bccomp('80', $goods['cbm'], 4));
        $this->assertSame(today()->addDays(9)->toDateString(), $goods['ready_on']);
        $this->assertSame(2, app(FreightQueries::class)->containersNeeded('40HQ', $goods['cbm'], $goods['kg']));

        // The form comes filled: two 40HQ for 80 CBM, all in on the order's delivery date.
        $this->actingAs($this->logistics)->get(route('freight-requests.create', ['client_id' => $this->client->id]))->assertOk()
            ->assertSee('Still to ship')->assertSee('value="2"', false)->assertSee(today()->addDays(9)->toDateString());

        // One container for 80 CBM: a warning, passed once read.
        $base = ['client_id' => $this->client->id, 'container_type' => '40HQ', 'containers' => 1, 'port_of_discharge' => 'JED', 'ready_on' => today()->addDays(9)->toDateString(), 'cbm' => '80', 'kg' => '12000'];
        $this->actingAs($this->logistics)->post(route('freight-requests.store'), $base)->assertSessionHasErrors('containers');
        $this->assertSame(0, FreightRequest::query()->count());
        $this->actingAs($this->logistics)->post(route('freight-requests.store'), $base + ['warnings_seen' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(1, FreightRequest::query()->count());
    }

    public function test_agents_are_asked_their_quotes_compared_and_the_client_offered_without_their_names(): void
    {
        $request = $this->open();
        $this->assertStringStartsWith('FRQ', $request->number);

        // Each agent is asked once, in their language (Chinese by default).
        $asked = PartyNotice::query()->where('event', 'freight_request')->get();
        $this->assertEqualsCanonicalizing([$this->ningbo->id, $this->yiwu->id], $asked->pluck('party_id')->all());
        $this->assertSame('zh_CN', $asked->first()->locale);
        $this->assertStringContainsString($request->number, $asked->first()->words());
        $this->actingAs($this->logistics)->post(route('freight-requests.ask', $request), ['agent_ids' => [$this->ningbo->id]]);
        $this->assertSame(2, PartyNotice::query()->where('event', 'freight_request')->count());

        // Quotes: the inland part, the sea part or both; validity on or after the quote.
        $this->actingAs($this->logistics)->post(route('freight-requests.quotes.store', $request), ['agent_id' => $this->ningbo->id, 'inland_currency' => 'CNY', 'sea_currency' => 'USD'])
            ->assertSessionHasErrors('sea_amount');
        $this->actingAs($this->logistics)->post(route('freight-requests.quotes.store', $request), [
            'agent_id' => $this->ningbo->id, 'sea_amount' => '100', 'inland_currency' => 'CNY', 'sea_currency' => 'USD', 'received_on' => today()->toDateString(), 'valid_until' => today()->subDay()->toDateString(),
        ])->assertSessionHasErrors('valid_until');
        $this->actingAs($this->logistics)->post(route('freight-requests.quotes.store', $request), ['agent_id' => $this->client->id, 'sea_amount' => '100', 'inland_currency' => 'CNY', 'sea_currency' => 'USD'])
            ->assertSessionHasErrors('agent_id');

        $ningbo = $this->quote($request, $this->ningbo);                                       // 3000 CNY × 0.14 + 2500 = 2920 USD
        $yiwu = $this->quote($request, $this->yiwu, ['inland_amount' => '0', 'sea_amount' => '3200']); // 3200 USD

        $rows = app(FreightQueries::class)->compare($request);
        $this->assertSame($ningbo->id, $rows->firstWhere('best', true)['quote']->id);
        $this->assertSame(0, bccomp('2920', $rows->firstWhere('best', true)['total'], 4));

        $this->actingAs($this->logistics)->get(route('freight-requests.show', $request))->assertOk()
            ->assertSee('Best price')->assertSee('Ningbo Fast Forwarding')->assertSee('2,920.00');

        // Offers go cheapest first as A, B, without the agents' names, with the day the goods are all in.
        $this->actingAs($this->logistics)->post(route('freight-requests.offer', $request), ['offers' => [
            $yiwu->id => ['send' => '1', 'price' => '3500', 'currency' => 'USD'],
            $ningbo->id => ['send' => '1', 'price' => '3300', 'currency' => 'USD'],
        ]])->assertSessionHasNoErrors();
        $request->refresh();
        $this->assertSame('offered', $request->status);
        $offers = FreightOffer::query()->where('round', 1)->orderBy('label')->get();
        $this->assertSame([['A', $ningbo->id], ['B', $yiwu->id]], $offers->map(fn ($o) => [$o->label, $o->freight_quote_id])->all());

        $notice = PartyNotice::query()->where('event', 'freight_offers')->sole();
        $this->assertSame($this->client->id, $notice->party_id);
        $words = $notice->words();
        $this->assertStringContainsString('Option A: 3,300.00 USD.', $words);
        $this->assertStringContainsString('About 18 days at sea.', $words);
        $this->assertStringContainsString('All your goods are expected in our warehouse by '.today()->addDays(10)->toDateString(), $words);
        $this->assertStringContainsString('Jeddah', $words);
        $this->assertStringNotContainsString('Ningbo Fast', $words);
        $this->assertStringNotContainsString('Yiwu Ocean', $words);

        // What was offered stays: the request is not changed, in the form or the database.
        $this->actingAs($this->logistics)->put(route('freight-requests.update', $request), ['client_id' => $this->client->id, 'container_type' => '40HQ', 'containers' => 2, 'port_of_discharge' => 'JED', 'ready_on' => today()->toDateString()])
            ->assertSessionHasErrors('request');
        $this->assertRefused(fn () => DB::table('freight_requests')->where('id', $request->id)->update(['port_of_discharge' => 'DMM']));
        $this->assertRefused(fn () => DB::table('freight_offers')->where('id', $offers->first()->id)->update(['price' => '1']));

        // A second round replaces the notice not sent yet; the client chooses from the latest round only.
        $this->actingAs($this->logistics)->post(route('freight-requests.offer', $request), ['offers' => [$yiwu->id => ['send' => '1', 'price' => '3400', 'currency' => 'USD']]])->assertSessionHasNoErrors();
        $this->assertNotNull($notice->fresh()->cancelled_at);
        $this->assertSame(1, PartyNotice::query()->where('event', 'freight_offers')->whereNull('cancelled_at')->count());
        $this->actingAs($this->logistics)->post(route('freight-requests.confirm', $request), ['offer_id' => $offers->first()->id, 'contact' => 'Mr Saleh, WhatsApp'])
            ->assertSessionHasErrors('offer_id');

        $latest = FreightOffer::query()->where('round', 2)->sole();
        $this->actingAs($this->logistics)->post(route('freight-requests.confirm', $request), ['offer_id' => $latest->id])->assertSessionHasErrors('contact');
        $this->actingAs($this->logistics)->post(route('freight-requests.confirm', $request), ['offer_id' => $latest->id, 'contact' => 'Mr Saleh, WhatsApp', 'book' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $request->refresh();
        $this->assertSame(['confirmed', $latest->id], [$request->status, $request->chosen_offer_id]);
        $shipment = Shipment::query()->findOrFail($request->shipment_id);
        $this->assertSame([$this->yiwu->id, 'NGB', 'JED', 'sea_fcl'], [$shipment->shipping_company_id, $shipment->port_of_loading, $shipment->port_of_discharge, $shipment->mode]);

        // Decided: no more quotes, and nothing changes underneath.
        $this->actingAs($this->logistics)->post(route('freight-requests.quotes.store', $request), ['agent_id' => $this->ningbo->id, 'sea_amount' => '1', 'inland_currency' => 'CNY', 'sea_currency' => 'USD'])
            ->assertSessionHasErrors('agent_id');
        $this->assertRefused(fn () => DB::table('freight_requests')->where('id', $request->id)->update(['status' => 'cancelled', 'cancel_reason' => 'x']));
        $this->assertRefused(fn () => DB::table('freight_quotes')->where('id', $ningbo->id)->update(['sea_amount' => '1']));
        $this->assertRefused(fn () => DB::table('freight_requests')->where('id', $request->id)->delete());
    }

    public function test_a_withdrawn_quote_is_not_offered_and_a_cancelled_request_takes_its_notices_with_it(): void
    {
        $request = $this->open();
        $quote = $this->quote($request, $this->ningbo);

        $this->actingAs($this->logistics)->post(route('freight-quotes.withdraw', $quote), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->logistics)->post(route('freight-quotes.withdraw', $quote), ['reason' => 'Wrong port'])->assertSessionHasNoErrors();
        $this->assertNotNull($quote->fresh()->withdrawn_at);
        $this->actingAs($this->logistics)->post(route('freight-requests.offer', $request), ['offers' => [$quote->id => ['send' => '1', 'price' => '3000', 'currency' => 'USD']]])
            ->assertSessionHasErrors('offers');
        $this->assertSame(0, FreightOffer::query()->count());

        $this->actingAs($this->logistics)->post(route('freight-requests.cancel', $request), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->logistics)->post(route('freight-requests.cancel', $request), ['reason' => 'The client ships with their own agent'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $request->fresh()->status);
        $this->assertSame(0, PartyNotice::query()->where('event', 'freight_request')->whereNull('cancelled_at')->count());
    }

    public function test_only_those_who_load_containers_ask_and_sales_see_their_own_clients(): void
    {
        $request = $this->open();
        $sales = $this->userWithRole(Roles::SALES);
        BusinessSetting::current()->fill(['sales_own_clients_only' => true])->save();

        $this->actingAs($sales)->post(route('freight-requests.quotes.store', $request), ['agent_id' => $this->ningbo->id, 'sea_amount' => '1'])->assertForbidden();
        $this->actingAs($sales)->get(route('freight-requests.index'))->assertOk()->assertDontSee($request->number);
        $this->actingAs($sales)->get(route('freight-requests.show', $request))->assertNotFound();
        $this->client->update(['account_manager_id' => $sales->id]);
        $this->actingAs($sales)->get(route('freight-requests.show', $request))->assertOk()->assertDontSee('Record a quote');
        $this->actingAs($this->userWithRole(Roles::HR))->get(route('freight-requests.index'))->assertForbidden();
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
