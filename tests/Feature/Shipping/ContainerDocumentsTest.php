<?php

namespace Tests\Feature\Shipping;

use App\Models\BusinessSetting;
use App\Models\Container;
use App\Models\ErpNotification;
use App\Security\Roles;
use App\Services\Compliance\CertificateService;
use App\Services\Dashboard\AttentionQueries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 2.13 (spec §5.10): staff are told to prepare the release documents before a container arrives,
 * and a container's PCs, SC, freight bill and papers are kept together and linked to the item and
 * the factory.
 */
class ContainerDocumentsTest extends TestCase
{
    use RefreshDatabase, SeedsReference, ShippingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function recordStatus(Container $container, string $status, $by): void
    {
        $this->actingAs($by)->post(route('containers.events.store', $container), [
            'status' => $status, 'happened_at' => now()->subMinutes(5)->format('Y-m-d\TH:i'), 'warnings_seen' => 1,
        ])->assertSessionHasNoErrors();
    }

    public function test_staff_are_told_to_prepare_the_release_documents_before_arrival(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        $logistics = $this->userWithRole(Roles::LOGISTICS);
        BusinessSetting::current()->fill(['eta_warning_days' => 5])->save();
        [, $order, [$line]] = $this->orderFor(null, [['name' => 'Kettle']]);
        $shipment = $this->shipmentWith(['eta' => now()->addDays(3)->toDateString()]);
        $container = $this->containerOn($shipment);
        $far = $this->containerOn($this->shipmentWith(['eta' => now()->addDays(20)->toDateString()]));
        $this->containerOn($this->shipmentWith(['eta' => now()->addDay()->toDateString()])); // empty: nothing to clear
        $this->book($shipment, $order, $manager);
        $this->receive($line, 5);
        $this->actingAs($manager)->post(route('containers.loads.store', $container), [
            'supplier_order_line_id' => $line->id, 'cartons' => 5, 'loaded_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $attention = app(AttentionQueries::class);
        $this->assertSame([$container->id], $attention->releaseDocuments()->pluck('container_id')->all());
        $this->assertNotContains($far->id, $attention->releaseDocuments()->pluck('container_id')->all());

        // On the home page, in the morning summary, and on the container's documents.
        $this->actingAs($logistics)->get(route('dashboard'))->assertOk()
            ->assertSee('Container documents to prepare')->assertSee('Release documents not filed');
        $this->artisan('masdar:daily-alerts')->assertSuccessful();
        $summary = ErpNotification::query()->where('user_id', $logistics->id)->where('category', 'masdar.daily')->sole();
        $this->actingAs($logistics);
        $this->assertStringContainsString('One container arrives soon without its release documents.', (string) $summary->displayMessage());
        $this->actingAs($manager)->get(route('containers.show', $container))->assertOk()
            ->assertSee('Release documents')->assertSee('Not filed yet');

        // Filed as release documents (a file of another kind does not count): off the list.
        $this->actingAs($manager)->post(route('attachments.store', ['type' => 'containers', 'id' => $container->id]), [
            'files' => [UploadedFile::fake()->create('bl.pdf', 20)], 'kind' => 'bl',
        ])->assertSessionHasNoErrors();
        $this->assertCount(1, $attention->releaseDocuments());
        $this->actingAs($manager)->post(route('attachments.store', ['type' => 'containers', 'id' => $container->id]), [
            'files' => [UploadedFile::fake()->create('release.pdf', 20)], 'kind' => 'release_documents',
        ])->assertSessionHasNoErrors();
        $this->assertCount(0, $attention->releaseDocuments());
        $this->actingAs($manager)->get(route('containers.show', $container))->assertOk()->assertSee('release.pdf');
    }

    public function test_a_container_on_board_waits_for_its_freight_bill_unless_its_goods_are_ex_works(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        [, $order, [$line]] = $this->orderFor(null, [['name' => 'Kettle']]);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment);
        $this->book($shipment, $order, $manager);
        $this->receive($line, 5);
        $this->actingAs($manager)->post(route('containers.loads.store', $container), [
            'supplier_order_line_id' => $line->id, 'cartons' => 5, 'loaded_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $attention = app(AttentionQueries::class);
        $this->recordStatus($container, 'loaded_sealed', $manager);
        $this->assertCount(0, $attention->freightBillsMissing(), 'not before it sails');
        $this->recordStatus($container, 'on_board', $manager);
        $this->assertSame([$container->id], $attention->freightBillsMissing()->pluck('container_id')->all());
        $this->actingAs($manager)->get(route('dashboard'))->assertSee('freight bill is not recorded', false);

        // EXW goods: the client carries them, no freight bill is waited for.
        [, $exwOrder, [$exwLine]] = $this->orderFor(null, [['name' => 'Lamp']], ['pi_type' => 'EXW']);
        $exwShipment = $this->shipmentWith();
        $exw = $this->containerOn($exwShipment);
        $this->book($exwShipment, $exwOrder, $manager);
        $this->receive($exwLine, 5);
        $this->actingAs($manager)->post(route('containers.loads.store', $exw), [
            'supplier_order_line_id' => $exwLine->id, 'cartons' => 5, 'loaded_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->recordStatus($exw, 'loaded_sealed', $manager);
        $this->recordStatus($exw, 'on_board', $manager);
        $this->assertSame([$container->id], $attention->freightBillsMissing()->pluck('container_id')->all());
    }

    public function test_the_pcs_of_a_containers_items_are_kept_with_the_container_and_the_factory(): void
    {
        $manager = $this->userWithRole(Roles::MANAGER);
        [, $order, [$line]] = $this->orderFor(null, [['name' => 'Kettle', 'pi' => ['needs_pc' => true]]]);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment);
        $this->book($shipment, $order, $manager);
        $this->receive($line, 5);
        $this->actingAs($manager)->post(route('containers.loads.store', $container), [
            'supplier_order_line_id' => $line->id, 'cartons' => 5, 'loaded_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->actingAs($manager)->get(route('containers.show', $container))->assertOk()
            ->assertSee('Documents')->assertSee('Missing');
        $product = $line->piLine->product;
        app(CertificateService::class)->record($product, [
            'supplier_id' => $order->supplier_id, 'number' => 'PC-KETTLE-9', 'expires_on' => now()->addYear()->toDateString(),
        ], $manager, UploadedFile::fake()->create('pc.pdf', 20));

        $page = $this->actingAs($manager)->get(route('containers.show', $container))->assertOk();
        $page->assertSee('PC-KETTLE-9')->assertSee(route('products.show', $product).'#certificates', false);
        $scan = DB::table('attachments')->where('file_name', 'pc.pdf')->value('id');
        $page->assertSee(route('attachments.download', $scan), false);

        // The factory's page lists the certificates issued for its items.
        $this->actingAs($manager)->get(route('suppliers.show', $order->supplier_id))->assertOk()
            ->assertSee('SABER product certificates (PC)')->assertSee('PC-KETTLE-9');
    }
}
