<?php

namespace Tests\Feature\SupplierOrders;

use App\Models\Attachment;
use App\Models\MoneyAccount;
use App\Models\OperationExpense;
use App\Models\Payment;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Security\Roles;
use App\Services\Finance\PaymentService;
use App\Services\Operations\OperationExpenseService;
use Illuminate\Auth\Access\AuthorizationException;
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
 * S7 2.6 (spec §5.10): expenses at receipt — delivery, packing, labels, labour — with who paid.
 * Paid by the supplier, they are owed to the supplier and posted to their account from the
 * accounting queue, apart from the supply value; paid by the office, they are a payment out with
 * its statement and proof. Never changed; voided with a reason once what posted them is reversed.
 */
class OperationExpensesTest extends TestCase
{
    use InteractsWithLedger, RefreshDatabase, SeedsReference;

    private User $manager;

    private SupplierOrder $order;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->manager = $this->manager();
        $this->order = SupplierOrder::factory()->create();
        $this->fxRate('CNY', now()->subMonth()->toDateString(), '0.140000');
    }

    private function supplierPaid(array $more = []): OperationExpense
    {
        return app(OperationExpenseService::class)->record($more + [
            'supplier_order_id' => $this->order->id, 'kind' => 'delivery', 'amount' => '150', 'currency' => 'CNY', 'paid_by' => 'supplier',
        ], $this->manager);
    }

    public function test_an_expense_the_supplier_paid_is_owed_to_them_and_posted_from_the_queue(): void
    {
        $this->actingAs($this->manager)->post(route('operation-expenses.store'), [
            '_form' => 'expense', 'supplier_order_id' => $this->order->id, 'kind' => 'packing', 'incurred_on' => today()->toDateString(),
            'amount' => '80.50', 'currency' => 'CNY', 'paid_by' => 'supplier',
        ])->assertSessionHasNoErrors();
        $expense = OperationExpense::query()->sole();
        $this->assertSame($this->order->supplier_id, $expense->supplier_id);

        $this->actingAs($this->manager)->get(route('accounting.to-post.index'))->assertOk()->assertSee('Expenses paid by suppliers to post')->assertSee($this->order->number);
        $this->actingAs($this->manager)->post(route('accounting.to-post.expense', $expense))->assertSessionHasNoErrors();
        // Dr 5203 / Cr 2201 at 0.14: 80.50 CNY is 11.27 in the book currency, the supplier owed it.
        $this->assertSame('11.2700', $this->rawBalance('5203'));
        $this->assertSame('-11.2700', $this->rawBalance('2201'));
        $line = DB::table('journal_lines')->where('account_id', $this->account('2201')->id)->sole();
        $this->assertSame($this->order->supplier_id, (int) $line->party_id);

        // Posted: voiding waits for the entry's reversal, said plainly, and held by the database.
        $this->actingAs($this->manager)->post(route('operation-expenses.void', $expense), ['reason' => 'Wrong order'])->assertSessionHasErrors('reason');
        $this->expectException(QueryException::class);
        DB::table('operation_expenses')->where('id', $expense->id)->update(['voided_at' => now(), 'voided_by' => $this->manager->id, 'void_reason' => 'x']);
    }

    public function test_an_expense_the_office_paid_is_its_payment_with_the_proof(): void
    {
        $cash = MoneyAccount::factory()->rmb()->create(['name' => 'Yiwu cash']);
        $base = ['_form' => 'expense', 'supplier_order_id' => $this->order->id, 'kind' => 'delivery', 'incurred_on' => today()->toDateString(), 'amount' => '200', 'paid_by' => 'office'];

        // The payment statement and the proof are required.
        $this->actingAs($this->manager)->post(route('operation-expenses.store'), $base)->assertSessionHasErrors(['money_account_id', 'reference', 'proof']);
        $this->assertSame(0, OperationExpense::count());

        $this->actingAs($this->manager)->post(route('operation-expenses.store'), $base + [
            'money_account_id' => $cash->id, 'reference' => 'Cash to the driver', 'proof' => UploadedFile::fake()->image('receipt.jpg'),
        ])->assertSessionHasNoErrors();
        $expense = OperationExpense::query()->sole();
        $payment = Payment::query()->findOrFail($expense->payment_id);
        $this->assertSame(['expense', 'out', 'CNY', '200.0000'], [$payment->kind, $payment->direction, $payment->currency, (string) $payment->amount]);
        $this->assertSame($this->account('5203')->id, (int) $payment->counter_account_id);
        $this->assertSame(1, Attachment::query()->where('attachable_type', $payment->getMorphClass())->where('attachable_id', $payment->id)->count());
        // Not in the supplier queue: the payment posts as a payment.
        $this->assertStringNotContainsString($this->order->number, $this->actingAs($this->manager)->get(route('accounting.to-post.index'))->getContent() ?: '');

        // Voided only once its payment is reversed, said plainly.
        $this->actingAs($this->manager)->post(route('operation-expenses.void', $expense), ['reason' => 'Entered twice'])->assertSessionHasErrors('reason');
        $this->assertNull($expense->fresh()->voided_at);
    }

    public function test_someone_who_does_not_record_payments_enters_only_what_the_supplier_paid(): void
    {
        $warehouse = $this->userWith(Roles::WAREHOUSE_QC);
        $this->actingAs($warehouse)->get(route('goods-receipts.index'))->assertOk()->assertSee('Record an expense');
        try {
            app(OperationExpenseService::class)->record(['supplier_order_id' => $this->order->id, 'kind' => 'labour', 'amount' => '50', 'paid_by' => 'office'], $warehouse);
            $this->fail('An office-paid expense went in without someone who records payments.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('paid_by', $e->errors());
        }
        $this->assertNotNull(app(OperationExpenseService::class)->record([
            'supplier_order_id' => $this->order->id, 'kind' => 'labour', 'amount' => '50', 'currency' => 'CNY', 'paid_by' => 'supplier',
        ], $warehouse)->id);

        // Someone who can neither receive nor follow orders records nothing.
        $this->expectException(AuthorizationException::class);
        app(OperationExpenseService::class)->record(['supplier_order_id' => $this->order->id, 'kind' => 'labour', 'amount' => '50', 'currency' => 'CNY', 'paid_by' => 'supplier'], $this->userWith(Roles::STAFF));
    }

    public function test_an_expense_never_changes_and_is_voided_with_a_reason(): void
    {
        $expense = $this->supplierPaid();
        try {
            app(OperationExpenseService::class)->void($expense, ' ', $this->manager);
            $this->fail('A void without a reason went through.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
        $this->actingAs($this->manager)->post(route('operation-expenses.void', $expense), ['reason' => 'Wrong order'])->assertSessionHasNoErrors();
        $this->assertSame('Wrong order', $expense->fresh()->void_reason);
        $this->actingAs($this->manager)->get(route('supplier-orders.show', $this->order))->assertOk()->assertSee('Voided')->assertSee('Wrong order');

        foreach ([
            fn () => DB::table('operation_expenses')->where('id', $expense->id)->update(['void_reason' => 'Other']),
            fn () => DB::table('operation_expenses')->where('id', $this->supplierPaid()->id)->update(['amount' => '1']),
            fn () => DB::table('operation_expenses')->where('id', $expense->id)->delete(),
        ] as $change) {
            try {
                $change();
                $this->fail('An expense changed.');
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_the_amount_is_to_the_cent_and_the_kind_comes_from_the_list(): void
    {
        $this->actingAs($this->manager)->post(route('operation-expenses.store'), [
            '_form' => 'expense', 'supplier_order_id' => $this->order->id, 'kind' => 'bribes', 'incurred_on' => today()->toDateString(),
            'amount' => '1.234', 'currency' => 'CNY', 'paid_by' => 'supplier',
        ])->assertSessionHasErrors(['amount']);
        $this->actingAs($this->manager)->post(route('operation-expenses.store'), [
            '_form' => 'expense', 'supplier_order_id' => $this->order->id, 'kind' => 'bribes', 'incurred_on' => today()->toDateString(),
            'amount' => '1.23', 'currency' => 'CNY', 'paid_by' => 'supplier',
        ])->assertSessionHasErrors(['kind']);
        $this->assertSame(0, OperationExpense::count());
    }

    public function test_an_office_paid_expense_matches_its_payment(): void
    {
        $payment = app(PaymentService::class)->record([
            'kind' => 'expense', 'paid_on' => today()->toDateString(), 'money_account_id' => MoneyAccount::factory()->rmb()->create()->id,
            'amount' => '99', 'counter_account_id' => $this->account('5203')->id,
        ], $this->manager);
        $this->expectException(QueryException::class);
        OperationExpense::create([
            'stage' => 'receipt', 'supplier_order_id' => $this->order->id, 'kind' => 'delivery', 'incurred_on' => today()->toDateString(),
            'amount' => '100', 'currency' => 'CNY', 'paid_by' => 'office', 'payment_id' => $payment->id, 'created_by' => $this->manager->id,
        ]);
    }
}
