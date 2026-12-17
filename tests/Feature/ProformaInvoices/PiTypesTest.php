<?php

namespace Tests\Feature\ProformaInvoices;

use App\Models\Lookup;
use App\Models\Party;
use App\Models\Product;
use App\Models\ProformaInvoice;
use App\Models\User;
use App\Security\Roles;
use App\Services\ProformaInvoices\ProformaInvoiceService;
use App\Services\Quotations\QuotationService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S5 1.3 and the 2026-11-23 meeting: a PI is EXW, FOB or CIF (an editable list), with the place the
 * term names; it is issued with one, and its type never changes once issued.
 */
class PiTypesTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->manager = User::factory()->create(['locale' => 'en'])->assignRole(Roles::MANAGER);
    }

    private function service(): ProformaInvoiceService
    {
        return app(ProformaInvoiceService::class);
    }

    private function draft(array $header = []): ProformaInvoice
    {
        $pi = $this->service()->createDraft(['client_id' => Party::factory()->client()->create()->id] + $header, $this->manager);
        $this->service()->addLine($pi, ['product_id' => Product::factory()->create()->id, 'cartons' => '10', 'unit_price' => '1.25'], $this->manager);

        return $pi->fresh();
    }

    public function test_the_types_are_a_list_and_a_draft_starts_with_the_default_term(): void
    {
        $this->assertSame(['EXW', 'FOB', 'CIF'], array_keys(Lookup::options('pi_type')));
        $this->assertSame('FOB', $this->draft()->pi_type, 'the business default term (Lists & options)');
    }

    public function test_a_pi_shows_and_prints_its_type_and_place(): void
    {
        $client = Party::factory()->client()->create();
        $this->actingAs($this->manager)->post(route('proforma-invoices.store'), ['client_id' => $client->id, 'pi_type' => 'CIF', 'pi_type_place' => 'Jebel Ali'])
            ->assertRedirect();
        $pi = ProformaInvoice::sole();
        $this->assertSame(['CIF', 'Jebel Ali'], [$pi->pi_type, $pi->pi_type_place]);
        $this->actingAs($this->manager)->get(route('proforma-invoices.show', $pi))->assertOk()->assertSee('CIF')->assertSee('Jebel Ali');
        $this->actingAs($this->manager)->get(route('proforma-invoices.print', $pi))->assertOk()->assertSee('<b>TERMS:</b> CIF Jebel Ali', false);
        $this->actingAs($this->manager)->get(route('proforma-invoices.index'))->assertOk()->assertSee('CIF');

        // A type that is not on the list is refused next to its field.
        $this->actingAs($this->manager)->from(route('proforma-invoices.edit', $pi))->put(route('proforma-invoices.update', $pi), ['client_id' => $client->id, 'pi_type' => 'DDP'])
            ->assertSessionHasErrors('pi_type');
    }

    public function test_a_pi_is_issued_with_its_type_and_keeps_it(): void
    {
        $pi = $this->draft();
        $this->service()->updateDraft($pi, ['pi_type' => ''], $this->manager);
        $this->assertNull($pi->fresh()->pi_type);
        $this->assertThrows(fn () => $this->service()->issue($pi->fresh(), $this->manager), ValidationException::class,
            'Choose the PI\'s type (EXW, FOB, CIF …) before issuing it.');
        $this->actingAs($this->manager)->get(route('proforma-invoices.show', $pi))->assertSee('Not chosen yet');

        $this->service()->updateDraft($pi->fresh(), ['pi_type' => 'exw', 'pi_type_place' => ' Yiwu '], $this->manager);
        $issued = $this->service()->issue($pi->fresh(), $this->manager);
        $this->assertSame(['EXW', 'Yiwu', 'issued'], [$issued->pi_type, $issued->pi_type_place, $issued->status]);

        // The database holds both rules: no type change once issued, no issue without a type.
        $this->assertRefused(fn () => DB::table('proforma_invoices')->where('id', $issued->id)->update(['pi_type' => 'CIF']));
        $other = $this->draft();
        DB::table('proforma_invoices')->where('id', $other->id)->update(['pi_type' => null]);
        $this->assertRefused(fn () => DB::table('proforma_invoices')->where('id', $other->id)->update(['status' => 'issued', 'issued_at' => now(), 'issued_by' => $this->manager->id]));

        // A revision starts with the same type; it may change there.
        $revision = $this->service()->createRevision($issued->fresh(), $this->manager);
        $this->assertSame(['EXW', 'Yiwu'], [$revision->pi_type, $revision->pi_type_place]);
    }

    public function test_a_quotation_gives_its_terms_to_the_pi(): void
    {
        $quotations = app(QuotationService::class);
        $q = $quotations->create(['client_id' => Party::factory()->client()->create()->id, 'currency' => 'USD', 'quoted_on' => now()->toDateString(),
            'valid_until' => now()->addDays(30)->toDateString(), 'incoterm' => 'CIF Jebel Ali'], $this->manager);
        $quotations->addLine($q, ['description' => 'Jar', 'unit' => 'pcs', 'qty_per_carton' => '24', 'cartons' => '10', 'unit_price' => '1.20'], $this->manager);
        $quotations->send($q->fresh(), $this->manager);
        $quotations->accept($q->fresh(), $this->manager);
        $pi = $quotations->convert($q->fresh(), $this->manager);
        $this->assertSame(['CIF', 'Jebel Ali'], [$pi->pi_type, $pi->pi_type_place]);
    }

    private function assertRefused(callable $write): void
    {
        DB::beginTransaction();
        try {
            $write();
            $this->fail('the database accepted a write it must refuse');
        } catch (QueryException) {
            $this->assertTrue(true);
        } finally {
            DB::rollBack();
        }
    }
}
