<?php

namespace Tests\Feature\Shipping;

use App\Models\Container;
use App\Models\ContainerLoad;
use App\Models\ContainerPermission;
use App\Models\FxRate;
use App\Models\Lookup;
use App\Models\MoneyAccount;
use App\Models\OperationExpense;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\Payment;
use App\Security\Roles;
use App\Services\Attachments\AttachmentService;
use App\Services\Shipping\ContainerTrackingService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 2.10 (spec §5.10): a container is for a client; another client's goods go in only with
 * management's permission and that client's agreement, both kept; a tax-refund order is loaded
 * only once its tax-inclusive invoice is filed; loading expenses say who paid; the client is told
 * what was loaded and what was not.
 */
class LoadingGatesTest extends TestCase
{
    use RefreshDatabase, SeedsReference, ShippingFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function load(Container $container, $line, int $cartons, $by)
    {
        return $this->actingAs($by)->post(route('containers.loads.store', $container), [
            'supplier_order_line_id' => $line->id, 'cartons' => $cartons, 'loaded_on' => now()->toDateString(),
        ]);
    }

    public function test_another_clients_goods_need_managements_permission_and_the_clients_agreement(): void
    {
        $logistics = $this->userWithRole(Roles::LOGISTICS);
        $manager = $this->userWithRole(Roles::MANAGER);
        $owner = Party::factory()->client()->create(['name' => 'Riyadh Home']);
        $other = Party::factory()->client()->create(['name' => 'Jeddah Kitchen']);
        [, $ownOrder, [$ownLine]] = $this->orderFor($owner);
        [, $otherOrder, [$otherLine]] = $this->orderFor($other);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment);
        foreach ([$ownOrder, $otherOrder] as $order) {
            $this->book($shipment, $order, $manager);
        }
        $this->receive($ownLine, 5);
        $this->receive($otherLine, 5);

        // The container is chosen for Riyadh Home before loading.
        $this->actingAs($logistics)->put(route('containers.update', $container), ['client_id' => $owner->id])->assertSessionHasNoErrors();
        $container->refresh();
        $this->assertSame($owner->id, $container->client_id);

        $this->load($container, $ownLine, 3, $logistics)->assertSessionHasNoErrors();
        $this->load($container, $otherLine, 2, $logistics)->assertSessionHasErrors('supplier_order_line_id');

        // The page says what is missing, with both permissions to give.
        $this->actingAs($logistics)->get(route('containers.show', $container))->assertOk()
            ->assertSee('Sharing the container')->assertSee('Jeddah Kitchen')->assertSee('only with management');

        // Logistics records the client's agreement but cannot give management's permission.
        $this->actingAs($logistics)->post(route('containers.permissions.store', $container), ['client_id' => $other->id, 'kind' => 'management'])->assertForbidden();
        $this->actingAs($logistics)->post(route('containers.permissions.store', $container), ['client_id' => $other->id, 'kind' => 'client'])->assertSessionHasErrors('contact');
        $this->actingAs($logistics)->post(route('containers.permissions.store', $container), [
            'client_id' => $other->id, 'kind' => 'client', 'contact' => 'Mr Saleh, WhatsApp', 'given_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->load($container, $otherLine, 2, $logistics)->assertSessionHasErrors('supplier_order_line_id');

        $this->actingAs($manager)->post(route('containers.permissions.store', $container), ['client_id' => $other->id, 'kind' => 'management'])->assertSessionHasNoErrors();
        $this->load($container, $otherLine, 2, $logistics)->assertSessionHasNoErrors();
        $this->assertSame(2, ContainerPermission::query()->count());

        // The client stays once goods are in, said plainly and held by the database.
        $this->actingAs($logistics)->put(route('containers.update', $container), ['client_id' => $other->id])->assertSessionHasErrors('client_id');
        $this->assertRefused(fn () => DB::table('containers')->where('id', $container->id)->update(['client_id' => $other->id]));
    }

    public function test_the_database_holds_the_sharing_rule_and_keeps_the_permissions(): void
    {
        $owner = Party::factory()->client()->create();
        $other = Party::factory()->client()->create();
        [, $order, [$line]] = $this->orderFor($other);
        $container = $this->containerOn($this->shipmentWith(), ['client_id' => $owner->id]);
        $this->receive($line, 5);
        $user = $this->userWithRole(Roles::MANAGER);

        $this->assertRefused(fn () => ContainerLoad::create(['container_id' => $container->id, 'supplier_order_line_id' => $line->id, 'cartons' => 1, 'loaded_on' => now()->toDateString(), 'user_id' => $user->id]));

        $permission = ContainerPermission::create(['container_id' => $container->id, 'client_id' => $other->id, 'kind' => 'management', 'given_on' => now()->toDateString(), 'given_by' => $user->id]);
        $this->assertRefused(fn () => $permission->update(['note' => 'changed']));
        $this->assertRefused(fn () => $permission->delete());
        // Management's permission alone is not enough.
        $this->assertRefused(fn () => ContainerLoad::create(['container_id' => $container->id, 'supplier_order_line_id' => $line->id, 'cartons' => 1, 'loaded_on' => now()->toDateString(), 'user_id' => $user->id]));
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

    public function test_a_tax_refund_order_is_loaded_once_its_tax_invoice_is_filed(): void
    {
        $logistics = $this->userWithRole(Roles::LOGISTICS);
        [$pi, $order, [$line]] = $this->orderFor();
        $pi->update(['tax_refund' => true]);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment);
        $this->book($shipment, $order, $logistics);
        $this->receive($line, 4);

        $this->load($container, $line, 4, $logistics)->assertSessionHasErrors('supplier_order_line_id');
        $this->actingAs($logistics)->get(route('containers.show', $container))->assertOk()->assertSee('tax-inclusive invoice');

        app(AttachmentService::class)->store($order, UploadedFile::fake()->create('fapiao.pdf', 10, 'application/pdf'), $logistics->id, null, 'tax_invoice');
        $this->load($container, $line, 4, $logistics)->assertSessionHasNoErrors();
    }

    public function test_the_client_is_told_what_was_loaded_and_what_was_not(): void
    {
        $logistics = $this->userWithRole(Roles::LOGISTICS);
        $client = Party::factory()->client()->create(['language' => 'en']);
        [, $order, [$first, $second]] = $this->orderFor($client, [['name' => 'Kettle', 'cartons' => 10], ['name' => 'Toaster', 'cartons' => 6]]);
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment, ['container_no' => 'MSKU7712342']);
        $this->book($shipment, $order, $logistics);
        $this->receive($first, 8);
        $this->receive($second, 6);

        app(ContainerTrackingService::class)->load($container, $first, '5', now()->toDateString(), $logistics);
        $notice = PartyNotice::query()->where('event', 'goods_loaded')->sole();
        $words = $notice->words();
        $this->assertStringContainsString('MSKU7712342', $words);
        $this->assertStringContainsString('Kettle', $words);
        $this->assertStringContainsString('5 cartons', $words);
        $this->assertStringContainsString('3 cartons are still in our warehouse', $words);
        $this->assertStringContainsString('2 cartons are not delivered by the factory yet', $words);
        $this->assertStringContainsString('Toaster', $words);

        // A second load the same day replaces the notice not sent yet.
        app(ContainerTrackingService::class)->load($container, $second, '6', now()->toDateString(), $logistics);
        $this->assertNotNull($notice->fresh()->cancelled_at);
        $latest = PartyNotice::query()->where('event', 'goods_loaded')->whereNull('cancelled_at')->sole();
        $this->assertStringContainsString('Toaster (', $latest->words());
        $this->assertStringContainsString('6 cartons.', $latest->words());
    }

    public function test_loading_expenses_say_who_paid(): void
    {
        $logistics = $this->userWithRole(Roles::LOGISTICS);
        $manager = $this->userWithRole(Roles::MANAGER);
        [, $order] = $this->orderFor();
        $shipment = $this->shipmentWith();
        $container = $this->containerOn($shipment);
        $this->book($shipment, $order, $manager);
        $base = ['_form' => 'expense', 'stage' => 'loading', 'container_id' => $container->id, 'kind' => 'labour', 'incurred_on' => now()->toDateString(), 'amount' => '300', 'currency' => 'CNY'];

        // The factory paid the loaders: it is owed to it, so its order contract is named.
        $this->actingAs($logistics)->post(route('operation-expenses.store'), $base + ['paid_by' => 'supplier'])->assertSessionHasErrors('supplier_order_id');
        $this->actingAs($logistics)->post(route('operation-expenses.store'), $base + ['paid_by' => 'supplier', 'supplier_order_id' => $order->id])->assertSessionHasNoErrors();
        $expense = OperationExpense::query()->sole();
        $this->assertSame(['loading', $container->id, $order->supplier_id], [$expense->stage, $expense->container_id, $expense->supplier_id]);

        // The office paid: a payment out with its proof, linked to the container.
        $cash = MoneyAccount::factory()->rmb()->create();
        FxRate::create(['currency' => 'CNY', 'rate_date' => now()->subMonth()->toDateString(), 'rate' => '0.140000', 'created_by' => $manager->id]);
        $this->actingAs($manager)->post(route('operation-expenses.store'), $base + [
            'paid_by' => 'office', 'money_account_id' => $cash->id, 'reference' => 'Cash to the loaders', 'proof' => UploadedFile::fake()->image('receipt.jpg'),
        ])->assertSessionHasNoErrors();
        $payment = Payment::query()->where('kind', 'expense')->sole();
        $this->assertSame($container->id, $payment->container_id);

        $this->actingAs($logistics)->get(route('containers.show', $container))->assertOk()->assertSee('Expenses at loading')->assertSee($payment->number);
    }

    public function test_a_forty_foot_high_cube_holds_28_tonnes(): void
    {
        $this->assertSame(28000, (int) Lookup::query()->where('list', 'container_type')->where('code', '40HQ')->value('meta')['max_kg']);
    }
}
