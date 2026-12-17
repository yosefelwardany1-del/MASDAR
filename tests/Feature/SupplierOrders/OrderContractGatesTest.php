<?php

namespace Tests\Feature\SupplierOrders;

use App\Models\BusinessSetting;
use App\Models\PartyNotice;
use App\Models\PiLine;
use App\Models\Product;
use App\Models\Sample;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\SupplierOrderStepEvent;
use App\Models\User;
use App\Security\Roles;
use App\Services\Compliance\CertificateService;
use App\Services\Samples\SampleService;
use App\Services\SupplierOrders\OrderGates;
use App\Services\SupplierOrders\OrderStepService;
use App\Services\SupplierOrders\StepState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 2.4–2.5 (spec §5.10): an order contract is not sent or stamped while an item on it needs a
 * SABER certificate (PC) and has no valid one for its factory (a warning instead when Lists &
 * options says so); its sample steps wait for the samples the items need, approved, and the last
 * approval completes the step; the factory is asked for the samples, and told when one is rejected.
 */
class OrderContractGatesTest extends TestCase
{
    use BuildsSupplierOrders, RefreshDatabase, SeedsReference;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        Storage::fake('local');
        $this->manager = $this->user(Roles::MANAGER);
    }

    /** An open order contract with one line of an item that needs what $needs says. */
    private function orderNeeding(array $needs, ?Product $product = null): SupplierOrder
    {
        $product ??= Product::factory()->create();
        $order = SupplierOrder::factory()->create();
        $piLine = PiLine::factory()->create(['product_id' => $product->id] + $needs);
        SupplierOrderLine::factory()->create(['supplier_order_id' => $order->id, 'pi_line_id' => $piLine->id]);

        return $order->fresh();
    }

    /** The stamp step asks for the stamped contract. */
    private function stamped(array $more = []): array
    {
        return ['happened_on' => today()->toDateString(), 'files' => [UploadedFile::fake()->create('contract.pdf', 10, 'application/pdf')]] + $more;
    }

    private function setting(string $key, mixed $value): void
    {
        BusinessSetting::current()->save();
        DB::table('business_settings')->where('id', 1)->update([$key => $value]);
    }

    public function test_the_contract_is_not_sent_without_a_valid_pc_for_the_factory(): void
    {
        $order = $this->orderNeeding(['needs_pc' => true]);
        $product = $order->lines()->sole()->piLine->product;

        $this->actingAs($this->manager)->get(route('documents.send.create', ['type' => 'purchase-contract', 'id' => $order->id]))->assertOk()
            ->assertSee($product->code.' '.$product->name.' has no SABER certificate (PC) for this factory.', false);
        $this->actingAs($this->manager)->post(route('documents.send.store', ['type' => 'purchase-contract', 'id' => $order->id]), [
            'channel' => 'email', 'to' => 'factory@example.test',
        ])->assertSessionHasErrors('gate');

        // The order page says it too, and the stamp step is refused.
        $this->actingAs($this->manager)->get(route('supplier-orders.show', $order))->assertOk()->assertSee('Before sending the contract');
        $this->actingAs($this->manager)->post(route('supplier-orders.steps.done', [$order, $this->step('contract_stamped')]), $this->stamped())
            ->assertSessionHasErrors('gate');

        // A certificate for this factory clears it.
        app(CertificateService::class)->record($product, ['supplier_id' => $order->supplier_id, 'number' => 'PC-1', 'expires_on' => today()->addYear()->toDateString()], $this->manager);
        $this->assertTrue(app(OrderGates::class)->send($order)->isClear());
        $this->actingAs($this->manager)->post(route('supplier-orders.steps.done', [$order, $this->step('contract_stamped')]), $this->stamped())
            ->assertSessionHasNoErrors();
    }

    public function test_when_the_setting_is_off_a_missing_pc_is_a_warning_that_goes_on_once_read(): void
    {
        $this->setting('oc_pc_blocks', false);
        $order = $this->orderNeeding(['needs_pc' => true]);
        $gate = app(OrderGates::class)->send($order);
        $this->assertSame([], $gate->blocking());
        $this->assertCount(1, $gate->warnings());

        $done = route('supplier-orders.steps.done', [$order, $this->step('contract_stamped')]);
        $this->actingAs($this->manager)->post($done, $this->stamped())->assertSessionHasErrors('gate');
        $this->actingAs($this->manager)->post($done, $this->stamped(['warnings_seen' => 1]))->assertSessionHasNoErrors();
    }

    public function test_an_expired_pc_blocks_and_one_expiring_soon_warns(): void
    {
        $product = Product::factory()->create();
        $order = $this->orderNeeding(['needs_pc' => true], $product);
        $certificates = app(CertificateService::class);
        $certificates->record($product, ['supplier_id' => $order->supplier_id, 'number' => 'PC-OLD', 'issued_on' => today()->subYears(2)->toDateString(), 'expires_on' => today()->subDay()->toDateString()], $this->manager);
        $gate = app(OrderGates::class)->send($order);
        $this->assertCount(1, $gate->blocking());
        $this->assertStringContainsString('expired on', $gate->blocking()[0]->message->render());

        $certificates->record($product, ['supplier_id' => $order->supplier_id, 'number' => 'PC-NEW', 'expires_on' => today()->addDays(5)->toDateString()], $this->manager);
        $gate = app(OrderGates::class)->send($order);
        $this->assertSame([], $gate->blocking());
        $this->assertCount(1, $gate->warnings());
    }

    public function test_the_sample_step_waits_for_the_samples_and_the_last_approval_completes_it(): void
    {
        $order = $this->orderNeeding(['sample_before' => true]);
        $step = $this->step('initial_sample');
        $steps = app(OrderStepService::class);

        $this->actingAs($this->manager)->post(route('supplier-orders.steps.done', [$order, $step]), ['happened_on' => today()->toDateString()])
            ->assertSessionHasErrors('gate');

        // Asking the factory: one sample per item, and a notice to the factory in Chinese.
        $this->actingAs($this->manager)->post(route('supplier-orders.samples.request', $order), ['stage' => 'before'])->assertSessionHasNoErrors();
        $sample = Sample::query()->where('supplier_order_id', $order->id)->sole();
        $this->assertSame('before', $sample->stage);
        $notice = PartyNotice::query()->where('party_id', $order->supplier_id)->where('event', 'sample_request')->sole();
        $this->assertSame('zh_CN', $notice->locale);
        $this->assertStringContainsString($sample->number, $notice->words());
        $this->assertStringContainsString('请', $notice->words());
        // Asked once: a second ask finds nothing left to ask for.
        $this->actingAs($this->manager)->post(route('supplier-orders.samples.request', $order), ['stage' => 'before'])->assertSessionHasErrors('stage');

        $samples = app(SampleService::class);
        $samples->record($sample, ['status' => 'received', 'happened_on' => today()->toDateString()], $this->manager);
        $samples->record($sample, ['status' => 'approved', 'happened_on' => today()->toDateString()], $this->manager);
        $this->assertSame(StepState::DONE, $steps->statesFor($order->fresh())[$step->id]->state);
        $event = SupplierOrderStepEvent::query()->where('supplier_order_id', $order->id)->where('step_definition_id', $step->id)->latest('id')->first();
        $this->assertSame('All samples approved', $event->note);

        // Reopening the approval reopens the step.
        $samples->record($sample, ['status' => 'requested', 'happened_on' => today()->toDateString(), 'note' => 'Client changed the colour'], $this->manager);
        $this->assertNotSame(StepState::DONE, $steps->statesFor($order->fresh())[$step->id]->state);
    }

    public function test_a_rejected_sample_needs_a_reason_and_the_factory_is_asked_for_another(): void
    {
        $order = $this->orderNeeding(['sample_after' => true]);
        $sample = app(SampleService::class)->requestForOrder($order, 'after', $this->manager)->sole();
        app(SampleService::class)->record($sample, ['status' => 'received', 'happened_on' => today()->toDateString()], $this->manager);

        try {
            app(SampleService::class)->record($sample, ['status' => 'rejected', 'happened_on' => today()->toDateString()], $this->manager);
            $this->fail('A rejection without a reason went through.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }
        $this->assertSame('received', $sample->fresh()->status());

        app(SampleService::class)->record($sample, ['status' => 'rejected', 'happened_on' => today()->toDateString(), 'note' => 'Stitching loose'], $this->manager);
        $notice = PartyNotice::query()->where('party_id', $order->supplier_id)->where('event', 'sample_rejected')->sole();
        $this->assertStringContainsString('Stitching loose', $notice->words());

        // A rejected sample can be asked for again.
        $this->assertCount(1, app(SampleService::class)->requestForOrder($order->fresh(), 'after', $this->manager));
    }

    public function test_items_without_needs_leave_the_steps_as_they_were(): void
    {
        $order = $this->orderNeeding([]);
        foreach (['contract_stamped', 'initial_sample', 'final_sample'] as $code) {
            $this->assertTrue(app(OrderGates::class)->step($order, $this->step($code))->isClear(), $code);
        }
        $this->assertTrue(app(OrderGates::class)->send($order)->isClear());
    }

    public function test_the_settings_save_the_pc_switch_and_warning_days(): void
    {
        $form = BusinessSetting::current()->only(['pi_currency', 'supplier_currency', 'book_currency', 'default_deposit_percent', 'pi_terms_template', 'step_warning_days', 'eta_warning_days']);
        $this->actingAs($this->manager)->put(route('configuration.options.update'), ['oc_pc_blocks' => 0, 'pc_warning_days' => 45] + $form)
            ->assertSessionHasNoErrors();
        $settings = BusinessSetting::current();
        $this->assertFalse($settings->oc_pc_blocks);
        $this->assertSame(45, (int) $settings->pc_warning_days);
    }
}
