<?php

namespace Tests\Feature\Reports;

use App\Models\BusinessSetting;
use App\Models\MoneyAccount;
use App\Models\Party;
use App\Models\Product;
use App\Models\ServiceRequest;
use App\Models\SupplierOrder;
use App\Security\Roles;
use App\Services\Accounting\PostingQueue;
use App\Services\Compliance\CertificateQueries;
use App\Services\Notices\NoticeService;
use App\Services\Operations\OperationExpenseService;
use App\Services\Reports\ExceptionsReport;
use App\Support\Text;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsReference;
use Tests\Feature\Accounting\InteractsWithLedger;
use Tests\Feature\Shipping\ShippingFixtures;
use Tests\TestCase;

/**
 * S7 section 6 (spec §5.10): an exceptions report — late order contracts, orders stuck in a stage,
 * containers past their ETA, certificates expired or missing, expenses without their proof and
 * supplier balances that differ from the books — and each person's day on the home page.
 */
class ExceptionsReportTest extends TestCase
{
    use InteractsWithLedger, RefreshDatabase, SeedsReference, ShippingFixtures {
        ShippingFixtures::userWithRole insteadof InteractsWithLedger;
    }

    public function test_orders_stuck_past_the_set_days_and_late_order_contracts_are_listed(): void
    {
        $manager = $this->userWith(Roles::MANAGER);
        $client = Party::factory()->client()->create(['name' => 'Slow Trading']);

        $this->travelTo(Carbon::now()->subDays(20));
        [$stuck] = $this->orderFor($client, [['name' => 'Kettle']]);
        $this->travelBack();
        [$fresh, $order] = $this->orderFor($client, [['name' => 'Lamp']]);
        $order->forceFill(['delivery_date' => Carbon::today()->subDays(3)])->save();

        $report = app(ExceptionsReport::class);
        $this->assertSame([$stuck->pi_number], $report->stuckOrders($manager)->pluck('pi_number')->all());

        // The days are a setting: raised above the wait, the order is no longer stuck.
        $setting = BusinessSetting::current();
        $setting->stuck_days = 30;
        $setting->save();
        $this->assertCount(0, $report->stuckOrders($manager));

        $late = $report->lateOrders()->keyBy('order_id');
        $this->assertTrue($late->has($order->id));
        $this->assertGreaterThan(0, $late[$order->id]->steps);
        $order->forceFill(['delivery_date' => Carbon::today()->addMonths(6)])->save();
        $this->assertFalse($report->lateOrders()->contains('order_id', $order->id));
        $order->forceFill(['delivery_date' => Carbon::today()->subDays(3)])->save();

        $this->actingAs($manager)->get(route('exceptions.index'))->assertOk()
            ->assertSee('Order contracts with late steps')->assertSee($order->number)->assertSee('Orders stuck in a stage');
    }

    public function test_items_on_open_orders_without_a_valid_certificate_are_listed(): void
    {
        $client = Party::factory()->client()->create();
        [, $order] = $this->orderFor($client, [['name' => 'Heater', 'pi' => ['needs_pc' => true]], ['name' => 'Cup']]);
        $heater = Product::query()->where('name', 'Heater')->firstOrFail();

        $gaps = app(ExceptionsReport::class)->certificateGaps();
        $this->assertSame([[$heater->id, CertificateQueries::MISSING]], $gaps->map(fn ($g) => [$g->product_id, $g->state])->all());
        $this->assertSame([$order->number], $gaps->first()->orders);

        DB::table('product_certificates')->insert([
            'product_id' => $heater->id, 'supplier_id' => $order->supplier_id, 'number' => 'PC-OLD', 'issued_on' => Carbon::today()->subYear(),
            'expires_on' => Carbon::today()->subDay(), 'created_by' => $order->created_by, 'created_at' => now(),
        ]);
        $this->assertSame([CertificateQueries::EXPIRED], app(ExceptionsReport::class)->certificateGaps()->pluck('state')->all());

        DB::table('product_certificates')->insert([
            'product_id' => $heater->id, 'supplier_id' => $order->supplier_id, 'number' => 'PC-NEW', 'issued_on' => Carbon::today(),
            'expires_on' => Carbon::today()->addYear(), 'created_by' => $order->created_by, 'created_at' => now(),
        ]);
        $this->assertCount(0, app(ExceptionsReport::class)->certificateGaps());
    }

    public function test_a_supplier_whose_documents_differ_from_the_books_is_listed_until_posted(): void
    {
        $accountant = $this->accountant();
        $this->fxRate('CNY', Carbon::today()->subMonth()->toDateString(), '0.140000');
        [, $order, $lines] = $this->orderFor(null, [['cartons' => 10, 'price' => '5.0000']]);
        $order = SupplierOrder::query()->findOrFail($order->id);
        $this->receive($lines[0], 10);

        $report = app(ExceptionsReport::class);
        $rows = $report->supplierBalances();
        $this->assertCount(1, $rows);
        $this->assertSame([$order->supplier_id, 'CNY'], [$rows->first()->supplier_id, $rows->first()->currency]);
        $this->assertSame('0.0000', $rows->first()->books);
        $this->assertSame(0, bccomp($rows->first()->documents, (string) DB::table('supplier_order_lines')->where('supplier_order_id', $order->id)->sum('amount'), 4));

        // Once the bill is posted the books say the same as the documents.
        $this->posting()->postSupplierBill($order, $accountant);
        $this->assertCount(0, $report->supplierBalances());

        // Who sees what: suppliers' balances need the books and the suppliers' prices.
        $this->assertNotNull($report->for($this->manager())['supplier_balances']);
        $this->assertNull($report->for($this->userWith(Roles::SALES))['supplier_balances']);
    }

    public function test_an_office_expense_whose_proof_is_gone_is_listed(): void
    {
        $this->paymentsOutNeedNoApproval();
        $this->fxRate('CNY', today()->toDateString(), '0.140000');
        $manager = $this->manager();
        [, $order] = $this->orderFor(null, [['cartons' => 4]]);
        $cash = MoneyAccount::factory()->rmb()->create();
        $expense = app(OperationExpenseService::class)->record([
            'supplier_order_id' => $order->id, 'kind' => 'delivery', 'amount' => '200', 'paid_by' => 'office',
            'money_account_id' => $cash->id, 'reference' => 'Cash to the driver', 'incurred_on' => today()->toDateString(),
        ], $manager, UploadedFile::fake()->image('receipt.jpg'));

        $report = app(ExceptionsReport::class);
        $this->assertCount(0, $report->expensesWithoutProof());
        DB::table('attachments')->where('attachable_id', $expense->payment_id)->delete();
        $this->assertSame([$expense->id], $report->expensesWithoutProof()->pluck('id')->all());
    }

    public function test_the_home_page_shows_each_persons_day(): void
    {
        $manager = $this->manager();
        $designer = $this->userWith(Roles::STAFF);
        $client = Party::factory()->client()->create();
        app(NoticeService::class)->notify($client, 'goods_loaded', Text::of('Goods loaded'));
        $product = Product::factory()->create(['name' => 'Fan']);
        ServiceRequest::query()->insert([
            'kind' => 'design', 'product_id' => $product->id, 'assigned_to' => $designer->id, 'created_by' => $manager->id, 'created_at' => now(),
        ]);

        $this->actingAs($manager)->get(route('dashboard'))->assertOk()
            ->assertSee('Your day')->assertSee('One message to send')->assertSee('Exceptions report');
        $this->actingAs($designer)->get(route('dashboard'))->assertOk()
            ->assertSee('Requested of you: Design for')->assertDontSee('message to send');

        $this->assertIsInt(app(PostingQueue::class)->waitingCount());
        $this->actingAs($designer)->get(route('exceptions.index'))->assertOk()->assertSee('No exceptions for you to see.');
    }
}
