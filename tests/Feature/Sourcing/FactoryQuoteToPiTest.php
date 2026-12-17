<?php

namespace Tests\Feature\Sourcing;

use App\Models\Party;
use App\Models\PiLine;
use App\Models\ProformaInvoice;
use App\Models\SourcingRequest;
use App\Models\User;
use App\Security\Roles;
use App\Services\Configuration\BusinessSettingsService;
use App\Services\Finance\FxRateService;
use App\Services\Sourcing\PiPricing;
use App\Services\Sourcing\SourcingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * The 2026-11-23 meeting: a PI is the factory quote transformed — the factory's price in the PI's
 * currency, plus MASDAR's margin, plus any other cost — and the factory stays off the printout.
 */
class FactoryQuoteToPiTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->travelTo('2026-11-29 10:00:00');
        $this->manager = User::factory()->create(['locale' => 'en'])->assignRole(Roles::MANAGER);
        app(FxRateService::class)->set('CNY', '2026-11-20', '0.140000', $this->manager);
    }

    /** A request for 1,000 jars, with a factory's quote of 3.50 CNY a jar, 24 a carton, chosen. */
    private function chosen(?Party $client = null): SourcingRequest
    {
        $service = app(SourcingService::class);
        $request = $service->create(['description' => 'Glass jar 500ml', 'client_id' => $client?->id, 'unit' => 'pcs', 'quantity' => '1000'], $this->manager);
        $quote = $service->addQuote($request, ['supplier_id' => Party::factory()->supplier()->create(['name' => 'Yiwu Glass Factory'])->id,
            'unit_price' => '3.50', 'currency' => 'CNY', 'qty_per_carton' => '24', 'cbm_per_carton' => '0.05', 'kg_per_carton' => '9'], $this->manager);
        $service->choose($quote, $this->manager);

        return $request->fresh();
    }

    public function test_the_price_is_the_factory_price_plus_margin_plus_costs(): void
    {
        // 3.50 CNY × 0.14 = 0.49 USD; + 20 % = 0.098; + 0.05 other costs = 0.638.
        $this->assertSame(['rate' => '0.140000', 'cost' => '0.4900', 'margin' => '0.0980', 'extra' => '0.0500', 'price' => '0.6380'],
            app(PiPricing::class)->price('3.50', 'CNY', 'USD', '20', '0.05'));
        // No rate, no price: said, not guessed.
        $this->assertThrows(fn () => app(PiPricing::class)->price('3.50', 'EUR', 'USD', '20', '0'), ValidationException::class);
    }

    public function test_a_chosen_quote_becomes_a_line_of_a_new_pi(): void
    {
        $client = Party::factory()->client()->create();
        $request = $this->chosen($client);
        $page = $this->actingAs($this->manager)->get(route('sourcing.show', $request))->assertOk()->assertSee('Make the PI');
        $this->assertStringContainsString('value="42"', $page->getContent(), '1,000 pieces at 24 a carton is 42 cartons');

        $this->actingAs($this->manager)->post(route('sourcing.to-pi', $request), ['_form' => 'to-pi', 'pi_type' => 'CIF', 'cartons' => '42', 'margin_percent' => '20', 'extra_per_unit' => '0.05'])
            ->assertRedirect();
        $pi = ProformaInvoice::sole();
        $line = PiLine::sole();
        $this->assertSame([$client->id, 'draft', 'CIF', 'USD'], [$pi->client_id, $pi->status, $pi->pi_type, $pi->currency]);
        $this->assertSame(['0.6380', '42.0000', '24.0000', '3.5000', 'CNY'], [(string) $line->unit_price, (string) $line->cartons, (string) $line->qty_per_carton, (string) $line->supplier_price, $line->supplier_currency]);
        $this->assertSame($line->id, $request->fresh()->pi_line_id);
        $this->actingAs($this->manager)->get(route('sourcing.show', $request))->assertOk()->assertSee('On PI')->assertDontSee('Make the PI');

        // The printout shows MASDAR's price, never the factory.
        $this->actingAs($this->manager)->get(route('proforma-invoices.print', $pi))->assertOk()->assertSee('$0.638')->assertDontSee('Yiwu Glass Factory')->assertDontSee('3.50');

        // Once on a PI, not again; a request goes to a quotation or a PI, not both.
        $this->assertThrows(fn () => app(SourcingService::class)->toPi($request->fresh(), ['cartons' => '1', 'margin_percent' => '10'], $this->manager), ValidationException::class);
        DB::beginTransaction();
        try {
            DB::table('sourcing_requests')->where('id', $request->id)->update(['quotation_line_id' => DB::table('quotation_lines')->insertGetId([
                'quotation_id' => DB::table('quotations')->insertGetId(['number' => null, 'client_id' => $client->id, 'currency' => 'USD', 'quoted_on' => '2026-11-29', 'valid_until' => '2026-12-29', 'status' => 'draft', 'created_by' => $this->manager->id]),
                'line_no' => 1, 'description' => 'x', 'unit' => 'pcs', 'unit_price' => 1])]);
            $this->fail('a request on both a PI and a quotation');
        } catch (QueryException) {
            $this->assertTrue(true);
        } finally {
            DB::rollBack();
        }
    }

    public function test_it_goes_on_a_draft_pi_of_the_client_and_the_margin_starts_from_the_setting(): void
    {
        $client = Party::factory()->client()->create();
        $draft = ProformaInvoice::factory()->create(['client_id' => $client->id, 'created_by' => $this->manager->id]);
        app(BusinessSettingsService::class)->update(['default_margin_percent' => '15']);
        $request = $this->chosen($client);
        $this->actingAs($this->manager)->get(route('sourcing.show', $request))->assertOk()->assertSee('value="15"', false)->assertSee($draft->reference());

        $line = app(SourcingService::class)->toPi($request, ['proforma_invoice_id' => $draft->id, 'cartons' => '10', 'margin_percent' => '15'], $this->manager);
        $this->assertSame([$draft->id, '0.5635'], [$line->proforma_invoice_id, (string) $line->unit_price], '0.49 + 15 %');

        // Each wrong field is said next to it.
        $other = $this->chosen(null);
        $this->actingAs($this->manager)->from(route('sourcing.show', $other))->post(route('sourcing.to-pi', $other), ['_form' => 'to-pi', 'cartons' => '0', 'margin_percent' => 'abc'])
            ->assertSessionHasErrors(['cartons', 'margin_percent', 'client_id']);
    }
}
