<?php

namespace Tests\Feature\Shipping;

use App\Models\Container;
use App\Models\ContainerEvent;
use App\Models\FxRate;
use App\Models\MoneyAccount;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\Payment;
use App\Models\ShipmentCertificate;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Security\Roles;
use App\Services\Compliance\CertificateService;
use App\Services\Shipping\ShippedGates;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 2.11–2.12 (spec §5.10): a container holding an item that needs a PC takes one SC; it is asked
 * for only once the invoice matches the packing list (priced, with HS codes and valid PCs); the
 * container is not "On board" before its SC and the proofs of the loading expenses.
 */
class ShipmentCertificateTest extends TestCase
{
    use RefreshDatabase, SeedsReference, ShippingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function recordStatus(Container $container, string $status, $by, array $extra = [])
    {
        return $this->actingAs($by)->post(route('containers.events.store', $container), [
            'status' => $status, 'happened_at' => now()->subMinutes(5)->format('Y-m-d\TH:i'),
        ] + $extra);
    }

    /** @return array{0: Container, 1: SupplierOrder, 2: SupplierOrderLine} */
    private function loadedContainer($manager, bool $needsPc = true): array
    {
        [, $order, [$line]] = $this->orderFor(null, [['name' => 'Kettle', 'pi' => ['needs_pc' => $needsPc], 'product' => ['hs_code' => null]]]);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment);
        $this->book($shipment, $order, $manager);
        $this->receive($line, 5);
        $this->actingAs($manager)->post(route('containers.loads.store', $container), [
            'supplier_order_line_id' => $line->id, 'cartons' => 5, 'loaded_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        return [$container, $order, $line];
    }

    public function test_the_sc_is_asked_for_once_the_goods_match_and_on_board_waits_for_it(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        [$container, $order, $line] = $this->loadedContainer($manager);
        $agent = Party::factory()->supplier()->create(['name' => 'Saber Agent', 'is_certificate_agent' => true]);
        $this->recordStatus($container, 'loaded_sealed', $manager)->assertSessionHasNoErrors();
        $this->assertTrue(app(ShippedGates::class)->needsSc($container));

        // Not on board without the SC: said on the page, refused by the writer and by the database.
        $this->actingAs($manager)->get(route('containers.show', $container))->assertOk()
            ->assertSee('Shipment certificate (SC)')->assertSee('record its SC first')
            ->assertSee('The invoice has no HS code for')->assertSee('has no PC for');
        $this->recordStatus($container, 'on_board', $manager, ['warnings_seen' => 1])->assertSessionHasErrors('gate');
        $this->assertRefused(fn () => ContainerEvent::create(['container_id' => $container->id, 'status' => 'on_board', 'happened_at' => now(), 'user_id' => $manager->id]));

        // Asking for the SC waits for the HS code and a valid PC for the factory.
        $this->actingAs($manager)->post(route('containers.sc.request', $container), ['agent_id' => $agent->id])->assertSessionHasErrors('gate');
        $product = $line->piLine->product;
        $product->forceFill(['hs_code' => '851610'])->save();
        app(CertificateService::class)->record($product, ['supplier_id' => $order->supplier_id, 'number' => 'PC-1', 'expires_on' => now()->addYear()->toDateString()], $manager);
        $this->actingAs($manager)->post(route('containers.sc.request', $container), ['agent_id' => $agent->id])->assertSessionHasNoErrors();
        $notice = PartyNotice::query()->where('event', 'sc_request')->sole();
        $this->assertSame('zh_CN', $notice->locale);
        $this->assertSame($agent->id, $notice->party_id);

        // Recording the SC needs its scan and a date not ahead of today.
        $base = ['number' => 'SC-2026-77', 'issued_on' => now()->toDateString(), 'agent_id' => $agent->id];
        $this->actingAs($manager)->post(route('containers.sc.store', $container), $base)->assertSessionHasErrors('scan');
        $this->actingAs($manager)->post(route('containers.sc.store', $container), ['issued_on' => now()->addDay()->toDateString(), 'scan' => UploadedFile::fake()->create('sc.pdf', 20)] + $base)
            ->assertSessionHasErrors('issued_on');
        $this->actingAs($manager)->post(route('containers.sc.store', $container), $base + ['scan' => UploadedFile::fake()->create('sc.pdf', 20)])->assertSessionHasNoErrors();
        $sc = ShipmentCertificate::query()->sole();
        $this->assertSame(['sc'], $sc->attachments()->pluck('kind')->all());
        $this->assertNotNull($notice->fresh()->cancelled_at, 'the request not sent yet is cancelled');

        // On board now: no loading expense is a warning, passed once read.
        $this->recordStatus($container, 'on_board', $manager)->assertSessionHasErrors('gate');
        $this->recordStatus($container, 'on_board', $manager, ['warnings_seen' => 1])->assertSessionHasNoErrors();

        // The SC never changes; it is voided once with a reason. A container past "On board" keeps moving.
        $this->assertRefused(fn () => DB::table('shipment_certificates')->where('id', $sc->id)->update(['number' => 'X']));
        $this->assertRefused(fn () => DB::table('shipment_certificates')->where('id', $sc->id)->delete());
        $this->actingAs($manager)->post(route('containers.sc.void', $sc), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($manager)->post(route('containers.sc.void', $sc), ['reason' => 'Wrong number'])->assertSessionHasNoErrors();
        $this->assertNotNull($sc->fresh()->voided_at);
        $this->recordStatus($container, 'in_transit', $manager)->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('containers.sc.store', $container), ['number' => 'SC-2026-78'] + $base + ['scan' => UploadedFile::fake()->create('sc.pdf', 20)])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, ShipmentCertificate::query()->whereNull('voided_at')->count());
    }

    public function test_without_a_pc_item_no_sc_is_needed_and_a_lost_proof_holds_the_container(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        [$container, $order] = $this->loadedContainer($manager, needsPc: false);
        $this->assertFalse(app(ShippedGates::class)->needsSc($container));
        $this->recordStatus($container, 'loaded_sealed', $manager)->assertSessionHasNoErrors();

        // The office paid the loaders: the payment carries its proof.
        $cash = MoneyAccount::factory()->rmb()->create();
        FxRate::create(['currency' => 'CNY', 'rate_date' => now()->subMonth()->toDateString(), 'rate' => '0.140000', 'created_by' => $manager->id]);
        $this->actingAs($manager)->post(route('operation-expenses.store'), [
            '_form' => 'expense', 'stage' => 'loading', 'container_id' => $container->id, 'kind' => 'labour', 'incurred_on' => now()->toDateString(),
            'amount' => '300', 'currency' => 'CNY', 'paid_by' => 'office', 'money_account_id' => $cash->id, 'reference' => 'Loaders',
            'proof' => UploadedFile::fake()->image('receipt.jpg'),
        ])->assertSessionHasNoErrors();
        $payment = Payment::query()->where('kind', 'expense')->sole();

        // The proof deleted later holds the container until it is put back.
        DB::table('attachments')->where('attachable_type', $payment->getMorphClass())->where('attachable_id', $payment->id)->delete();
        $this->recordStatus($container, 'on_board', $manager, ['warnings_seen' => 1])->assertSessionHasErrors('gate');
        $this->actingAs($manager)->get(route('containers.show', $container))->assertSee('has lost its proof of payment');

        DB::table('attachments')->insert([
            'attachable_type' => $payment->getMorphClass(), 'attachable_id' => $payment->id, 'disk' => 'local', 'path' => 'x/receipt.jpg',
            'file_name' => 'receipt.jpg', 'mime' => 'image/jpeg', 'size' => 10, 'uploaded_by' => $manager->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->recordStatus($container, 'on_board', $manager)->assertSessionHasNoErrors();

        // The SC is only for those who change containers.
        $sales = $this->userWithRole(Roles::SALES);
        $this->actingAs($sales)->post(route('containers.sc.store', $container), ['number' => 'SC-1', 'issued_on' => now()->toDateString()])->assertForbidden();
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
