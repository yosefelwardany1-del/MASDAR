<?php

namespace Tests\Feature\SupplierOrders;

use App\Models\GoodsReceipt;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\PiLine;
use App\Models\ProformaInvoice;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\User;
use App\Security\Roles;
use App\Services\Attachments\AttachmentService;
use App\Services\Notices\NoticeService;
use App\Services\SupplierOrders\GoodsReceiptService;
use App\Services\SupplierOrders\ReceiptGates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S7 2.6–2.7 (spec §5.10): goods whose item needs them are received only once the factory's
 * packing photos and shipping marks are filed; the payment term is set at the latest at receipt;
 * the client is told what came in, with its actual volume and weight and all their goods in the
 * warehouses, in one notice per day.
 */
class ReceiptGatesTest extends TestCase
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

    /** An open order with one line of $cartons cartons (0.1 CBM, 5 kg each) for $client. */
    private function lineFor(?Party $client = null, array $piLine = [], array $order = []): SupplierOrderLine
    {
        $client ??= Party::factory()->client()->create();
        $pi = ProformaInvoice::factory()->create(['client_id' => $client->id]);
        $line = PiLine::factory()->create(['proforma_invoice_id' => $pi->id, 'cbm_per_carton' => '0.1000', 'kg_per_carton' => '5.0000'] + $piLine);

        return SupplierOrderLine::factory()->create([
            'supplier_order_id' => SupplierOrder::factory()->create($order)->id, 'pi_line_id' => $line->id, 'cartons' => 10,
        ]);
    }

    private function receive(SupplierOrderLine $line, string|int $cartons, array $more = []): GoodsReceipt
    {
        return app(GoodsReceiptService::class)->receive($line, ['cartons' => $cartons, 'inspection_result' => 'pass'] + $more, $this->manager);
    }

    public function test_an_item_needing_marks_is_received_only_once_the_factory_sent_them(): void
    {
        $line = $this->lineFor(piLine: ['needs_marks' => true]);
        $order = $line->supplierOrder;

        $this->actingAs($this->manager)->get(route('goods-receipts.index'))->assertOk()
            ->assertSee('The factory has not sent the packing photos of')->assertSee('The factory has not sent the shipping marks of');
        $this->actingAs($this->manager)->post(route('goods-receipts.store'), [
            'supplier_order_line_id' => $line->id, 'received_on' => today()->toDateString(), 'cartons' => 4, 'inspection_result' => 'pass',
        ])->assertSessionHasErrors('gate');
        $this->assertSame(0, GoodsReceipt::count());

        // The order page says what is missing and asks the factory for it, in Chinese.
        $this->actingAs($this->manager)->get(route('supplier-orders.show', $order))->assertOk()->assertSee('Packing photos and shipping marks');
        $this->actingAs($this->manager)->post(route('supplier-orders.marks.request', $order))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('supplier-orders.marks.request', $order))->assertSessionHasNoErrors();
        $notice = PartyNotice::query()->where('party_id', $order->supplier_id)->where('event', 'marks_request')->sole();
        $this->assertSame('zh_CN', $notice->locale);
        $this->assertStringContainsString($order->number, $notice->words());

        $files = app(AttachmentService::class);
        $files->store($order, UploadedFile::fake()->image('photos.jpg'), $this->manager->id, null, 'packing_photos');
        $this->assertSame(['shipping_marks'], app(ReceiptGates::class)->missingMarks($order));
        $files->store($order, UploadedFile::fake()->image('marks.jpg'), $this->manager->id, null, 'shipping_marks');
        $this->assertTrue(app(ReceiptGates::class)->receive($line)->isClear());

        $this->actingAs($this->manager)->post(route('goods-receipts.store'), [
            'supplier_order_line_id' => $line->id, 'received_on' => today()->toDateString(), 'cartons' => 4, 'inspection_result' => 'pass',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, GoodsReceipt::count());

        // Nothing is missing now: asking again is refused with a plain word.
        $this->actingAs($this->manager)->post(route('supplier-orders.marks.request', $order))->assertSessionHasErrors('marks');
    }

    public function test_the_payment_term_is_set_at_receipt_and_stays_once_goods_are_in(): void
    {
        $line = $this->lineFor(order: ['payment_days' => null]);
        $order = $line->supplierOrder;

        try {
            $this->receive($line, 4);
            $this->fail('A receipt went through without a payment term.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment_days', $e->errors());
        }
        $this->actingAs($this->manager)->get(route('goods-receipts.index'))->assertOk()->assertSee('Paid in (days after receipt)');

        $this->receive($line, 4, ['payment_days' => 45]);
        $this->assertSame(45, $order->fresh()->payment_days);
        $this->assertSame(today()->addDays(45)->toDateString(), $order->fresh()->paymentDueOn(today())->toDateString());
        $this->actingAs($this->manager)->get(route('supplier-orders.show', $order))->assertOk()->assertSee('45 days after receipt');

        // A later receipt keeps it; clearing it on the order is refused.
        $this->receive($line, 2, ['payment_days' => 10]);
        $this->assertSame(45, $order->fresh()->payment_days);
        $this->actingAs($this->manager)->put(route('supplier-orders.update', $order), ['currency' => $order->currency, 'payment_days' => ''])
            ->assertSessionHasErrors('payment_days');
    }

    public function test_the_client_is_told_what_came_in_once_a_day(): void
    {
        $client = Party::factory()->client()->create(['language' => 'en']);
        $first = $this->lineFor($client);
        $second = $this->lineFor($client);

        $this->receive($first, 4, ['measured_cbm' => '0.5', 'measured_kg' => '22']);
        $notice = PartyNotice::query()->where('party_id', $client->id)->where('event', 'goods_received')->sole();
        $words = $notice->words();
        $this->assertStringContainsString('4 cartons, 0.5 CBM, 22 kg', $words);
        $this->assertStringContainsString('All your goods in our warehouses now: 4 cartons, 0.4 CBM, 20 kg.', $words);

        // A second receipt that day replaces the notice not yet sent, covering both.
        $this->receive($second, 6);
        $open = PartyNotice::query()->where('party_id', $client->id)->where('event', 'goods_received')->whereNull('cancelled_at')->sole();
        $this->assertNotNull($notice->fresh()->cancelled_at);
        $this->assertStringContainsString('4 cartons', $open->words());
        $this->assertStringContainsString('6 cartons, 0.6 CBM, 30 kg', $open->words());
        $this->assertStringContainsString('now: 10 cartons, 1 CBM, 50 kg.', $open->words());

        // Once sent, the next receipt that day is told on its own.
        app(NoticeService::class)->markSent($open, 'whatsapp', $this->manager);
        $this->receive($second, 1);
        $last = PartyNotice::query()->where('party_id', $client->id)->where('event', 'goods_received')->whereNull('sent_at')->whereNull('cancelled_at')->sole();
        $this->assertStringContainsString('1 cartons', $last->words());
        $this->assertStringNotContainsString('4 cartons', $last->words());

        // A client is written to in Arabic unless their file says otherwise.
        $arabic = $this->lineFor();
        $this->receive($arabic, 2);
        $this->assertSame('ar', PartyNotice::query()->where('party_id', $arabic->piLine->proformaInvoice->client_id)->sole()->locale);
    }
}
