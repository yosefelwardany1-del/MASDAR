<?php

namespace Tests\Feature\SupplierOrders;

use App\Models\Attachment;
use App\Models\BusinessSetting;
use App\Models\MoneyAccount;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\Payment;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\User;
use App\Security\Roles;
use App\Services\Accounting\Decimal;
use App\Services\Finance\PaymentService;
use App\Services\Operations\OperationExpenseService;
use App\Services\SupplierOrders\GoodsReceiptService;
use App\Services\SupplierOrders\SupplierDues;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsReference;
use Tests\Feature\Accounting\InteractsWithLedger;
use Tests\TestCase;

/**
 * S7 2.7 (spec §5.10): what is owed to factories falls due its payment term after each receipt;
 * the due list is ready for the accountant, several orders are paid at once, and the factory is
 * told what was paid.
 */
class SupplierPaymentsDueTest extends TestCase
{
    use InteractsWithLedger, RefreshDatabase, SeedsReference;

    private User $manager;

    private Party $supplier;

    private SupplierOrder $first;

    private SupplierOrder $second;

    private MoneyAccount $cny;

    private int $noticesBefore = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->manager = $this->manager();
        $this->paymentsOutNeedNoApproval();
        $this->fxRate('CNY', now()->subDays(90)->toDateString(), '0.140000');
        $this->supplier = Party::factory()->supplier()->create(['name' => 'Ningbo Housewares']);
        $this->cny = MoneyAccount::factory()->rmb()->create(['name' => 'ICBC Yiwu']);

        // The first order: 10 cartons, 6 received 40 days ago and 4 ten days ago, paid 30 days after
        // receipt; a deposit of 1,000 paid before; the factory paid 100 delivery at the first receipt.
        $this->first = $this->order(10);
        $this->receive($this->first, 6, 40);
        $this->receive($this->first, 4, 10);
        app(PaymentService::class)->record(['kind' => 'supplier_payment', 'paid_on' => now()->subDays(50)->toDateString(), 'money_account_id' => $this->cny->id,
            'amount' => '1000', 'party_id' => $this->supplier->id, 'supplier_order_id' => $this->first->id], $this->manager);
        app(OperationExpenseService::class)->record(['supplier_order_id' => $this->first->id, 'kind' => 'delivery', 'amount' => '100', 'currency' => 'CNY',
            'paid_by' => 'supplier', 'incurred_on' => now()->subDays(40)->toDateString()], $this->manager);

        // The second order: 5 cartons, all received 35 days ago, nothing paid.
        $this->second = $this->order(5);
        $this->receive($this->second, 5, 35);
        $this->noticesBefore = (int) PartyNotice::query()->max('id');
    }

    /** The payment notices written by the test itself (setup's deposit was told too). */
    private function notices()
    {
        return PartyNotice::query()->where('event', 'payment')->where('id', '>', $this->noticesBefore);
    }

    private function order(int $cartons): SupplierOrder
    {
        $order = SupplierOrder::factory()->create(['supplier_id' => $this->supplier->id, 'payment_days' => 30]);
        SupplierOrderLine::factory()->create(['supplier_order_id' => $order->id, 'cartons' => $cartons]);

        return $order;
    }

    private function receive(SupplierOrder $order, int $cartons, int $daysAgo): void
    {
        app(GoodsReceiptService::class)->receive($order->lines()->sole(), [
            'cartons' => $cartons, 'inspection_result' => 'pass', 'received_on' => now()->subDays($daysAgo)->toDateString(),
        ], $this->manager);
    }

    private function amount(SupplierOrder $order): string
    {
        return Decimal::normalize((string) DB::table('supplier_order_lines')->where('supplier_order_id', $order->id)->sum('amount'));
    }

    private function row(SupplierOrder $order, array $filters = []): ?object
    {
        return app(SupplierDues::class)->rows($filters)->first(fn ($r) => $r->order->id === $order->id);
    }

    public function test_goods_fall_due_their_term_after_each_receipt_and_payments_settle_the_oldest_first(): void
    {
        $total = $this->amount($this->first);
        $firstReceipt = Decimal::round(bcmul($total, '0.6', 8), 2);
        $secondReceipt = Decimal::sub($total, $firstReceipt);

        $row = $this->row($this->first);
        // The deposit covers the delivery the factory paid, then part of the first receipt.
        $this->assertSame(Decimal::sub(Decimal::add($firstReceipt, '100'), '1000'), $row->due);
        $this->assertSame($secondReceipt, $row->later);
        $this->assertSame(10, $row->days_late);
        $this->assertSame(now()->subDays(10)->toDateString(), $row->first_due_on);
        $this->assertSame(0, Decimal::cmp($row->expenses, '100'));

        $this->assertSame($this->amount($this->second), $this->row($this->second)->due);

        // Twenty-five days on, the second receipt is due too.
        $later = $this->row($this->first, ['by' => now()->addDays(25)->toDateString()]);
        $this->assertSame(Decimal::sub(Decimal::add($total, '100'), '1000'), $later->due);

        // An order received today is not due yet: listed only with "also what falls due later".
        $third = $this->order(2);
        $this->receive($third, 2, 0);
        $this->assertNull($this->row($third));
        $this->assertSame(now()->addDays(30)->toDateString(), $this->row($third, ['all' => true])->first_due_on);

        $this->actingAs($this->accountant())->get(route('payments.due'))->assertOk()
            ->assertSee($this->first->number)->assertSee($this->second->number)->assertDontSee($third->number)
            ->assertSee('Ningbo Housewares');
        $this->actingAs($this->accountant())->get(route('dashboard'))->assertOk()->assertSee('Supplier payments due');
    }

    public function test_several_orders_are_paid_at_once_and_the_factory_is_told_once(): void
    {
        $firstDue = $this->row($this->first)->due;
        $secondDue = $this->row($this->second)->due;

        $this->actingAs($this->manager)->post(route('payments.due.pay'), [
            'paid_on' => today()->toDateString(), 'money_account_id' => $this->cny->id, 'reference' => 'TT 0417',
            'orders' => [$this->first->id, $this->second->id],
            'amounts' => [$this->first->id => $firstDue, $this->second->id => $secondDue],
            'files' => [UploadedFile::fake()->create('slip.pdf', 20, 'application/pdf')],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $paid = Payment::query()->where('reference', 'TT 0417')->orderBy('id')->get();
        $this->assertCount(2, $paid);
        $this->assertSame([$this->first->id, $this->second->id], $paid->pluck('supplier_order_id')->all());
        $this->assertTrue($paid->every(fn (Payment $p) => $p->kind === 'supplier_payment' && $p->party_id === $this->supplier->id));
        $this->assertSame(2, Attachment::query()->where('attachable_type', (new Payment)->getMorphClass())->count());

        // Nothing is due now; the first order's second receipt still falls due later.
        $this->assertNull($this->row($this->first));
        $this->assertNull($this->row($this->second));
        $this->assertTrue(Decimal::isPositive($this->row($this->first, ['all' => true])->later));

        // One notice to the factory, in Chinese, with both orders and what is left on each.
        $notice = $this->notices()->where('party_id', $this->supplier->id)->sole();
        $words = $notice->words();
        $this->assertStringContainsString($this->first->number, $words);
        $this->assertStringContainsString($this->second->number, $words);
        $this->assertStringContainsString('TT 0417', $words);
        $this->assertStringContainsString('已付清', $words);
        $this->assertStringContainsString('CNY '.number_format((float) $this->row($this->first, ['all' => true])->later, 2), $words);
    }

    public function test_an_order_is_paid_what_it_owes_with_the_expenses_its_supplier_paid_and_no_more(): void
    {
        $left = Decimal::sub(Decimal::add($this->amount($this->first), '100'), '1000');

        // More than is left: refused next to that order's amount, and nothing is paid at all.
        $this->actingAs($this->manager)->post(route('payments.due.pay'), [
            'paid_on' => today()->toDateString(), 'money_account_id' => $this->cny->id,
            'orders' => [$this->second->id, $this->first->id],
            'amounts' => [$this->second->id => '10', $this->first->id => Decimal::add($left, '0.01')],
        ])->assertSessionHasErrors('amounts.'.$this->first->id);
        $this->assertSame(1, Payment::query()->count());

        // Exactly what is left, the factory's delivery included, is accepted.
        app(PaymentService::class)->payOrders(['paid_on' => today()->toDateString(), 'money_account_id' => $this->cny->id], [$this->first->id => $left], $this->manager);
        $this->assertNull($this->row($this->first, ['all' => true]));

        // An order in another currency than the account's is refused with its own message.
        $usd = MoneyAccount::factory()->create();
        $this->actingAs($this->manager)->post(route('payments.due.pay'), [
            'paid_on' => today()->toDateString(), 'money_account_id' => $usd->id,
            'orders' => [$this->second->id], 'amounts' => [$this->second->id => '10'],
        ])->assertSessionHasErrors('amounts.'.$this->second->id);

        // A ticked order needs its amount.
        $this->actingAs($this->manager)->post(route('payments.due.pay'), [
            'paid_on' => today()->toDateString(), 'money_account_id' => $this->cny->id,
            'orders' => [$this->second->id], 'amounts' => [$this->second->id => ''],
        ])->assertSessionHasErrors('amounts.'.$this->second->id);
    }

    public function test_the_factory_is_told_once_the_payments_count(): void
    {
        $setting = BusinessSetting::current();
        $setting->payments_out_require_approval = true;
        $setting->save();
        $accountant = $this->accountant();
        $paid = app(PaymentService::class)->payOrders(['paid_on' => today()->toDateString(), 'money_account_id' => $this->cny->id, 'reference' => 'TT 0500'],
            [$this->first->id => '50', $this->second->id => '60'], $accountant);
        $this->assertSame(0, $this->notices()->count());

        app(PaymentService::class)->approve($paid[0], $this->manager);
        $notice = $this->notices()->sole();
        $this->assertStringContainsString($this->first->number, $notice->words());
        $this->assertStringNotContainsString($this->second->number, $notice->words());

        // The second approval replaces the notice not sent yet with one listing both.
        app(PaymentService::class)->approve($paid[1], $this->manager);
        $this->assertNotNull($notice->fresh()->cancelled_at);
        $open = $this->notices()->whereNull('cancelled_at')->sole();
        $this->assertStringContainsString($this->first->number, $open->words());
        $this->assertStringContainsString($this->second->number, $open->words());
    }

    public function test_only_those_who_see_supplier_prices_see_what_is_due(): void
    {
        $clerk = User::factory()->create();
        $clerk->assignRole(Roles::STAFF);
        $clerk->givePermissionTo('payments.view');

        $this->actingAs($clerk)->get(route('payments.due'))->assertForbidden();
        $this->actingAs($clerk)->get(route('dashboard'))->assertOk()->assertDontSee('Supplier payments due');
        $this->actingAs($clerk)->post(route('payments.due.pay'), [])->assertForbidden();
    }
}
