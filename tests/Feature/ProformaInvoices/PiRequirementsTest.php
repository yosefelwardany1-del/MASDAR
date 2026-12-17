<?php

namespace Tests\Feature\ProformaInvoices;

use App\Models\ErpNotification;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\PiLine;
use App\Models\Product;
use App\Models\ProformaInvoice;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Security\Roles;
use App\Services\Attachments\AttachmentService;
use App\Services\Compliance\CertificateService;
use App\Services\Compliance\ServiceRequestService;
use App\Services\ProformaInvoices\PiGates;
use App\Services\ProformaInvoices\ProformaInvoiceService;
use App\Support\Access\Visibility;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SeedsReference;
use Tests\Feature\Accounting\InteractsWithLedger;
use Tests\TestCase;

/**
 * S7 2.3–2.4 (spec §5.10): a PI line says what its item needs (PC, samples, design, shipping
 * marks), starting from the item; confirming warns of a PC missing or expired and a design
 * missing, and offers to ask the certificate agent or the designer; the PI is marked when it has
 * an export tax refund, and the mark never changes once confirmed.
 */
class PiRequirementsTest extends TestCase
{
    use InteractsWithLedger, RefreshDatabase, SeedsReference;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Storage::fake('local');
        $this->manager = $this->manager();
    }

    private function draftWith(Product $product, ?Party $factory = null): ProformaInvoice
    {
        $pi = ProformaInvoice::factory()->create(['deposit_percent' => 0]);
        app(ProformaInvoiceService::class)->addLine($pi, [
            'product_id' => $product->id, 'cartons' => 5, 'unit_price' => '2', 'supplier_id' => $factory?->id,
        ], $this->manager);

        return $pi->fresh();
    }

    private function issued(ProformaInvoice $pi): ProformaInvoice
    {
        return app(ProformaInvoiceService::class)->issue($pi, $this->manager);
    }

    public function test_a_line_takes_what_its_item_needs_and_changes_it_only_in_the_draft(): void
    {
        $product = Product::factory()->create(['needs_pc' => true, 'sample_before' => true, 'needs_marks' => true, 'qty_per_carton' => 10]);
        $pi = $this->draftWith($product);
        $line = $pi->lines()->sole();
        $this->assertSame([true, true, false, false, true], [$line->needs_pc, $line->sample_before, $line->sample_after, $line->needs_design, $line->needs_marks]);

        $this->actingAs($this->manager)->put(route('proforma-invoices.lines.update', [$pi, $line]), [
            'form' => 'line-'.$line->id, 'unit' => $line->unit, 'cartons' => 5, 'qty_per_carton' => 10, 'unit_price' => '2',
            'needs_pc' => 1, 'sample_before' => 0, 'sample_after' => 1, 'needs_design' => 1, 'needs_marks' => 0,
        ])->assertSessionHasNoErrors();
        $line->refresh();
        $this->assertSame([true, false, true, true, false], [$line->needs_pc, $line->sample_before, $line->sample_after, $line->needs_design, $line->needs_marks]);

        $this->actingAs($this->manager)->get(route('proforma-invoices.show', $pi))->assertOk()
            ->assertSee('No PC for this factory')->assertSee('Sample after production');

        $this->issued($pi);
        $this->expectException(QueryException::class);
        DB::table('pi_lines')->where('id', $line->id)->update(['needs_pc' => false]);
    }

    public function test_confirming_warns_of_a_missing_pc_and_goes_on_once_the_warning_is_read(): void
    {
        $factory = Party::factory()->supplier()->create();
        $product = Product::factory()->create(['needs_pc' => true, 'qty_per_carton' => 10]);
        $pi = $this->issued($this->draftWith($product, $factory));

        $this->actingAs($this->manager)->get(route('proforma-invoices.show', $pi))->assertOk()
            ->assertSee('Line 1 ('.$product->code.' '.$product->name.') needs a SABER certificate (PC) and has none for its factory.', false)
            ->assertSee('Ask the certificate agent')->assertSee('I have read the warnings; go on anyway');

        $this->actingAs($this->manager)->post(route('proforma-invoices.confirm', $pi))->assertSessionHasErrors('gate');
        $this->assertSame('issued', $pi->fresh()->status);

        $this->actingAs($this->manager)->post(route('proforma-invoices.confirm', $pi), ['warnings_seen' => 1, 'tax_refund_sent' => 1, 'tax_refund' => 1])
            ->assertSessionHasNoErrors();
        $pi->refresh();
        $this->assertSame('confirmed', $pi->status);
        $this->assertTrue($pi->tax_refund);

        // Once confirmed, the tax-refund mark stays.
        $this->expectException(QueryException::class);
        DB::table('proforma_invoices')->where('id', $pi->id)->update(['tax_refund' => false]);
    }

    public function test_a_valid_pc_for_the_lines_factory_leaves_nothing_to_warn(): void
    {
        $factory = Party::factory()->supplier()->create();
        $other = Party::factory()->supplier()->create();
        $product = Product::factory()->create(['needs_pc' => true, 'qty_per_carton' => 10]);
        app(CertificateService::class)->record($product, ['supplier_id' => $other->id, 'number' => 'PC-OTHER', 'expires_on' => today()->addYear()->toDateString()], $this->manager);
        $pi = $this->issued($this->draftWith($product, $factory));

        // Another factory's certificate does not cover this line.
        $this->assertCount(1, app(PiGates::class)->confirm($pi)->items());

        app(CertificateService::class)->record($product, ['supplier_id' => $factory->id, 'number' => 'PC-OWN', 'expires_on' => today()->addYear()->toDateString()], $this->manager);
        $this->assertTrue(app(PiGates::class)->confirm($pi)->isClear());
        $this->actingAs($this->manager)->get(route('proforma-invoices.show', $pi))->assertSee('PC valid until '.today()->addYear()->toDateString());
        $this->actingAs($this->manager)->post(route('proforma-invoices.confirm', $pi))->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $pi->fresh()->status);
        $this->assertFalse($pi->fresh()->tax_refund);
    }

    public function test_an_expired_pc_and_a_missing_design_are_warned_of(): void
    {
        $product = Product::factory()->create(['needs_pc' => true, 'needs_design' => true, 'qty_per_carton' => 10]);
        app(CertificateService::class)->record($product, ['number' => 'PC-OLD', 'issued_on' => today()->subYears(2)->toDateString(), 'expires_on' => today()->subDay()->toDateString()], $this->manager);
        $pi = $this->issued($this->draftWith($product));

        $messages = array_map(fn ($i) => $i->message->render('en'), app(PiGates::class)->confirm($pi)->items());
        $this->assertSame([
            'Line 1 ('.$product->code.' '.$product->name.'): its SABER certificate (PC) expired on '.today()->subDay()->toDateString().'.',
            'Line 1 ('.$product->code.' '.$product->name.') needs a design and the item has none in its archive.',
        ], $messages);

        app(AttachmentService::class)->store($product, UploadedFile::fake()->image('design.png'), $this->manager->id, null, 'design');
        $this->assertCount(1, app(PiGates::class)->confirm($pi)->items());
    }

    public function test_a_certificate_request_goes_to_the_agent_in_chinese_and_is_done_when_the_pc_is_recorded(): void
    {
        $factory = Party::factory()->supplier()->create(['name' => 'Jinhua Lamps', 'name_local' => '金华灯具']);
        $agent = Party::factory()->supplier()->create(['name' => 'Saber Agent', 'is_certificate_agent' => true]);
        $product = Product::factory()->create(['needs_pc' => true, 'qty_per_carton' => 10]);
        $pi = $this->issued($this->draftWith($product, $factory));
        $line = $pi->lines()->sole();

        $this->actingAs($this->manager)->get(route('proforma-invoices.show', ['pi' => $pi, 'request' => 'certificate', 'line' => $line->id]))
            ->assertOk()->assertSee('Make a request')->assertSee('Saber Agent');
        $this->actingAs($this->manager)->post(route('service-requests.store'), [
            'kind' => 'certificate', 'pi_line_id' => $line->id, 'recipient' => 'party:'.$agent->id, 'note' => '加急',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', 'Request made. Its message is waiting on Notices to send.');

        $request = ServiceRequest::query()->sole();
        $this->assertSame([$product->id, $factory->id, $pi->id, $agent->id], [$request->product_id, $request->supplier_id, $request->proforma_invoice_id, $request->party_id]);
        $notice = PartyNotice::query()->where('party_id', $agent->id)->sole();
        $this->assertSame('zh_CN', $notice->locale);
        $this->assertStringContainsString('金华灯具', $notice->words());
        $this->assertStringContainsString('加急', $notice->words());

        // One open request per item, factory and kind.
        $this->actingAs($this->manager)->post(route('service-requests.store'), [
            'kind' => 'certificate', 'pi_line_id' => $line->id, 'recipient' => 'party:'.$agent->id,
        ])->assertSessionHasErrors('recipient', null, 'request');

        // The gate now says a request is open instead of offering another.
        $this->actingAs($this->manager)->get(route('proforma-invoices.show', $pi))->assertSee('A request is open since')->assertDontSee('Ask the certificate agent');

        app(CertificateService::class)->record($product, ['supplier_id' => $factory->id, 'number' => 'PC-778', 'expires_on' => today()->addYear()->toDateString()], $this->manager);
        $request->refresh();
        $this->assertSame(['done', 'PC PC-778'], [$request->outcome, $request->outcome_note]);
    }

    public function test_a_request_to_staff_is_an_in_app_notification_and_a_supplier_not_marked_is_refused(): void
    {
        $designer = $this->userWith(Roles::MERCHANDISER);
        $plain = Party::factory()->supplier()->create();
        $product = Product::factory()->create(['needs_design' => true]);

        $this->actingAs($this->manager)->post(route('service-requests.store'), [
            'kind' => 'design', 'product_id' => $product->id, 'recipient' => 'party:'.$plain->id,
        ])->assertSessionHasErrors('recipient', null, 'request');

        $this->actingAs($this->manager)->post(route('service-requests.store'), [
            'kind' => 'design', 'product_id' => $product->id, 'recipient' => 'user:'.$designer->id, 'note' => 'Blue logo on the lid',
        ])->assertSessionHasNoErrors()->assertRedirect(route('products.show', $product).'#requests');
        $notification = ErpNotification::query()->where('user_id', $designer->id)->latest('id')->first();
        $this->assertStringContainsString('Please prepare the design for '.$product->code, $notification->displayMessage('en'));
        $this->assertStringContainsString('Blue logo on the lid', $notification->displayMessage('en'));

        $this->actingAs($this->manager)->get(route('products.show', $product))->assertSee('Requests to agents and designers')->assertSee($designer->name);
    }

    public function test_a_sales_user_who_does_not_see_suppliers_cannot_pick_an_agent(): void
    {
        $sales = $this->userWith(Roles::SALES);
        $agent = Party::factory()->supplier()->create(['is_certificate_agent' => true]);
        $product = Product::factory()->create();
        if (Visibility::canSeeSupplierPrices($sales)) {
            $this->markTestSkipped('Sales see suppliers under the current business options.');
        }

        $this->actingAs($sales)->post(route('service-requests.store'), [
            'kind' => 'certificate', 'product_id' => $product->id, 'recipient' => 'party:'.$agent->id,
        ])->assertSessionHasErrors('recipient', null, 'request');
        $this->assertSame(0, ServiceRequest::query()->count());
    }

    public function test_a_closed_request_never_changes_and_none_is_deleted(): void
    {
        $product = Product::factory()->create();
        $request = app(ServiceRequestService::class)->open(['kind' => 'certificate', 'product_id' => $product->id, 'assigned_to' => $this->manager->id], $this->manager);

        $this->actingAs($this->manager)->post(route('service-requests.close', $request), ['outcome' => 'cancelled', 'outcome_note' => 'Not needed'])
            ->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $request->fresh()->outcome);

        try {
            app(ServiceRequestService::class)->close($request->fresh(), 'done', null, $this->manager);
            $this->fail('A closed request was closed again.');
        } catch (ValidationException) {
        }
        $this->expectException(QueryException::class);
        DB::table('service_requests')->where('id', $request->id)->delete();
    }

    public function test_a_revision_keeps_the_lines_needs_and_the_tax_refund_mark(): void
    {
        $product = Product::factory()->create(['needs_pc' => true, 'needs_marks' => true, 'qty_per_carton' => 10]);
        $pi = $this->draftWith($product);
        app(ProformaInvoiceService::class)->updateDraft($pi, ['tax_refund' => true], $this->manager);
        $pi = $this->issued($pi->fresh());

        $revision = app(ProformaInvoiceService::class)->createRevision($pi, $this->manager);
        $this->assertTrue($revision->tax_refund);
        $line = PiLine::query()->where('proforma_invoice_id', $revision->id)->sole();
        $this->assertTrue($line->needs_pc);
        $this->assertTrue($line->needs_marks);
    }

    public function test_a_supplier_is_marked_as_an_agent_or_designer_and_given_a_language(): void
    {
        $supplier = Party::factory()->supplier()->create();
        $this->actingAs($this->manager)->put(route('suppliers.update', $supplier), [
            'name' => $supplier->name, 'kinds_sent' => 1, 'active' => 1, 'language' => 'en',
            'is_certificate_agent' => 1, 'is_designer' => 1,
        ])->assertSessionHasNoErrors();
        $supplier->refresh();
        $this->assertSame(['en', true, true], [$supplier->language, $supplier->is_certificate_agent, $supplier->is_designer]);
    }
}
