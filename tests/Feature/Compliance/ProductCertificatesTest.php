<?php

namespace Tests\Feature\Compliance;

use App\Models\ErpNotification;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\PiLine;
use App\Models\Product;
use App\Models\ProductCertificate;
use App\Models\ProformaInvoice;
use App\Models\User;
use App\Security\Roles;
use App\Services\Compliance\CertificateQueries;
use App\Services\Compliance\CertificateService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 (spec §5.10, 2.2): what an item needs, its SABER product certificate (PC) — number, issuer,
 * dates, the factory — kept and never changed, its archive, and the expiry told to the staff and
 * to each client with the item on an open order.
 */
class ProductCertificatesTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Storage::fake('local');
        $this->manager = User::factory()->create(['locale' => 'en'])->assignRole(Roles::MANAGER);
    }

    private function record(Product $product, array $data = []): ProductCertificate
    {
        return app(CertificateService::class)->record($product, $data + ['number' => 'PC-'.fake()->unique()->numerify('######'), 'expires_on' => today()->addYear()->toDateString()], $this->manager);
    }

    public function test_the_item_keeps_what_it_needs(): void
    {
        $product = Product::factory()->create();
        $this->actingAs($this->manager)->put(route('products.update', $product), [
            'name' => $product->name, 'unit' => $product->unit, 'active' => 1,
            'needs_pc' => 1, 'sample_before' => 1, 'sample_after' => 0, 'needs_design' => 1, 'needs_marks' => 1,
        ])->assertRedirect(route('products.show', $product));

        $product->refresh();
        $this->assertTrue($product->needs_pc);
        $this->assertTrue($product->sample_before);
        $this->assertFalse($product->sample_after);
        $this->assertTrue($product->needs_design);
        $this->assertTrue($product->needs_marks);
        $this->actingAs($this->manager)->get(route('products.show', $product))
            ->assertOk()->assertSee(__('Needs a SABER product certificate (PC)'))->assertSee(__('This item needs a PC and none is recorded yet.'));
    }

    public function test_a_certificate_is_recorded_with_its_scan_and_shown_with_where_it_stands(): void
    {
        $factory = Party::factory()->supplier()->create();
        $product = Product::factory()->create(['needs_pc' => true]);

        $this->actingAs($this->manager)->post(route('products.certificates.store', $product), [
            'number' => 'SB-2026-001', 'issuer' => 'Intertek', 'supplier_id' => $factory->id,
            'issued_on' => today()->subMonth()->toDateString(), 'expires_on' => today()->addDays(10)->toDateString(),
            'scan' => UploadedFile::fake()->create('pc.pdf', 40, 'application/pdf'),
        ])->assertRedirect(route('products.show', $product).'#certificates');

        $certificate = ProductCertificate::query()->sole();
        $this->assertSame($factory->id, $certificate->supplier_id);
        $this->assertSame('certificate', $certificate->attachments()->sole()->kind);
        $this->assertSame(CertificateQueries::EXPIRING, app(CertificateQueries::class)->stateFor($product->id, $factory->id)['state'], 'within the 30 warning days');

        $this->actingAs($this->manager)->get(route('products.show', $product))
            ->assertOk()->assertSee('SB-2026-001')->assertSee($factory->name)->assertSee(__('Expiring soon'));

        $this->actingAs($this->manager)->post(route('products.certificates.store', $product), ['number' => 'X', 'issued_on' => '2030-01-02', 'expires_on' => '2030-01-01'])
            ->assertSessionHasErrors(['issued_on', 'expires_on'], null, 'certificate');
    }

    public function test_a_certificate_never_changes_and_is_voided_once_with_a_reason(): void
    {
        $certificate = $this->record(Product::factory()->create());

        $this->expectsDatabaseRefusal(fn () => DB::table('product_certificates')->where('id', $certificate->id)->update(['expires_on' => '2099-01-01']));
        $this->expectsDatabaseRefusal(fn () => DB::table('product_certificates')->where('id', $certificate->id)->delete());

        $this->actingAs($this->manager)->post(route('products.certificates.void', $certificate), ['reason' => 'Typed on the wrong item'])->assertRedirect();
        $this->assertNotNull($certificate->fresh()->voided_at);
        $this->expectsDatabaseRefusal(fn () => DB::table('product_certificates')->where('id', $certificate->id)->update(['void_reason' => 'changed']));
    }

    public function test_the_current_certificate_is_the_factorys_newest_then_one_for_any_factory(): void
    {
        $product = Product::factory()->create(['needs_pc' => true]);
        $factory = Party::factory()->supplier()->create();
        $other = Party::factory()->supplier()->create();
        $queries = app(CertificateQueries::class);

        $this->assertSame(CertificateQueries::MISSING, $queries->stateFor($product->id, $factory->id)['state']);
        $any = $this->record($product, ['expires_on' => today()->subDay()->toDateString()]);
        $this->assertSame(CertificateQueries::EXPIRED, $queries->stateFor($product->id, $other->id)['state']);
        $this->assertTrue($queries->current($product->id, $other->id)->is($any));

        $old = $this->record($product, ['supplier_id' => $factory->id]);
        $new = $this->record($product, ['supplier_id' => $factory->id]);
        $this->assertTrue($queries->current($product->id, $factory->id)->is($new));
        $this->assertSame(CertificateQueries::VALID, $queries->stateFor($product->id, $factory->id)['state']);

        app(CertificateService::class)->void($new, 'wrong number', $this->manager);
        $this->assertTrue($queries->current($product->id, $factory->id)->is($old));
    }

    public function test_an_expiring_certificate_tells_the_staff_and_each_client_with_an_open_order_once(): void
    {
        $product = Product::factory()->create(['needs_pc' => true, 'name' => 'Ceramic mug']);
        $client = Party::factory()->client()->create();
        $pi = ProformaInvoice::factory()->create(['client_id' => $client->id]);
        PiLine::factory()->create(['proforma_invoice_id' => $pi->id, 'product_id' => $product->id]);
        $certificate = $this->record($product, ['expires_on' => today()->addDays(5)->toDateString()]);
        $this->record(Product::factory()->create(['needs_pc' => true]), ['expires_on' => today()->addDays(90)->toDateString()]);

        $expiring = app(CertificateQueries::class)->expiring();
        $this->assertSame([$certificate->id], $expiring->pluck('id')->all());
        $this->assertSame([$client->id], $expiring->first()->client_ids);

        $this->artisan('masdar:daily-alerts')->assertSuccessful();
        $this->artisan('masdar:daily-alerts')->assertSuccessful();

        $notice = PartyNotice::query()->sole();
        $this->assertSame([$client->id, 'pc_expiring', 'ar'], [$notice->party_id, $notice->event, $notice->locale]);
        $this->assertStringContainsString('Ceramic mug', $notice->words());
        $this->assertStringContainsString($certificate->expires_on->toDateString(), $notice->words());

        $summary = ErpNotification::query()->where('user_id', $this->manager->id)->latest('id')->first();
        $this->assertStringContainsString('One product certificate (PC) expires soon.', $summary->displayMessage('en'));
    }

    public function test_the_items_archive_keeps_designs_and_documents_by_kind(): void
    {
        $product = Product::factory()->create();
        $this->actingAs($this->manager)->post(route('attachments.store', ['type' => 'products', 'id' => $product->id]), [
            'files' => [UploadedFile::fake()->create('box.pdf', 10, 'application/pdf')], 'kind' => 'design',
        ])->assertRedirect();
        $this->assertSame('design', $product->attachments()->sole()->kind);

        $this->actingAs($this->manager)->post(route('attachments.store', ['type' => 'products', 'id' => $product->id]), [
            'files' => [UploadedFile::fake()->create('box.pdf', 10, 'application/pdf')], 'kind' => 'shipping_marks',
        ])->assertSessionHasErrors('kind');
    }

    private function expectsDatabaseRefusal(callable $write): void
    {
        try {
            DB::transaction($write);
            $this->fail('PostgreSQL must refuse this change.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('never', $e->getMessage());
        }
    }
}
