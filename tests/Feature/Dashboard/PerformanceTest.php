<?php

namespace Tests\Feature\Dashboard;

use App\Models\MoneyAccount;
use App\Models\Party;
use App\Models\Payment;
use App\Models\ProformaInvoice;
use App\Models\User;
use App\Security\Roles;
use App\Services\Configuration\BusinessSettingsService;
use App\Services\Dashboard\PerformanceQueries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * S5 section 0, "business performance": the home page shows what was confirmed this month (against
 * the same days of last month), this financial year, and what clients paid this month.
 */
class PerformanceTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('en');
        $this->travelTo('2026-11-20 10:00:00');
        $this->manager = User::factory()->create(['locale' => 'en'])->assignRole(Roles::MANAGER);
    }

    /** A USD PI worth $amount, confirmed on $on. */
    private function confirmed(string $amount, string $on, ?Party $client = null): ProformaInvoice
    {
        $pi = ProformaInvoice::factory()->worth($amount)->confirmed()->create(['client_id' => ($client ?? Party::factory()->client()->create())->id, 'created_by' => $this->manager->id]);
        $pi->getConnection()->table('proforma_invoices')->where('id', $pi->id)->update(['confirmed_at' => $on.' 12:00:00']);

        return $pi->fresh();
    }

    public function test_the_home_page_shows_this_months_and_this_years_sales(): void
    {
        $this->confirmed('1000', '2026-11-05');
        $this->confirmed('500', '2026-11-18');
        $this->confirmed('1200', '2026-10-10');   // within the same days of last month (1–20 October)
        $this->confirmed('9000', '2026-10-25');   // last month, but after the 20th: not compared
        $this->confirmed('300', '2026-02-01');    // this calendar year, before an April financial year

        $p = app(PerformanceQueries::class)->for($this->manager);
        $this->assertSame(['USD', '1500.0000', 2, '1200.0000', 25], [$p['book'], $p['month'], $p['month_count'], $p['last_month'], $p['change']]);
        $this->assertSame(['2026-01-01', '12000.0000'], [$p['year_from'], $p['year']]);

        app(BusinessSettingsService::class)->update(['financial_year_start_month' => 4]);
        $p = app(PerformanceQueries::class)->for($this->manager);
        $this->assertSame(['2026-04-01', '11700.0000'], [$p['year_from'], $p['year']]);

        $this->actingAs($this->manager)->get(route('dashboard'))->assertOk()
            ->assertSee('Confirmed this month: 2 PIs')->assertSee('1,500 USD')->assertSee('25% more than the same days of last month')
            ->assertSee('Confirmed this financial year')->assertSee('11,700 USD')->assertSee('Since 2026-04-01');
    }

    public function test_money_received_this_month_counts_reversals_and_respects_who_sees_what(): void
    {
        $usd = MoneyAccount::factory()->create();
        $client = Party::factory()->client()->create();
        $receipt = fn (string $amount, string $on) => Payment::create(['number' => 'PAY-'.uniqid(), 'paid_on' => $on, 'kind' => 'client_receipt', 'direction' => 'in',
            'money_account_id' => $usd->id, 'currency' => 'USD', 'amount' => $amount, 'rate' => '1', 'user_id' => $this->manager->id, 'party_id' => $client->id]);
        $receipt('800', '2026-11-03');
        $wrong = $receipt('200', '2026-11-04');
        $receipt('999', '2026-10-30');
        Payment::create(['number' => 'PAY-R', 'paid_on' => '2026-11-06', 'kind' => 'client_receipt', 'direction' => 'in', 'money_account_id' => $usd->id,
            'currency' => 'USD', 'amount' => '200', 'rate' => '1', 'user_id' => $this->manager->id, 'party_id' => $client->id, 'reverses_payment_id' => $wrong->id]);

        $this->assertSame('800.0000', app(PerformanceQueries::class)->for($this->manager)['received'], '800 + 200 − 200 reversed; October is not this month');
        $this->actingAs($this->manager)->get(route('dashboard'))->assertSee('Received from clients this month')->assertSee('800 USD');

        // No analysis screen, no performance row.
        $staff = User::factory()->create(['locale' => 'en'])->assignRole(Roles::STAFF);
        $this->actingAs($staff)->get(route('dashboard'))->assertOk()->assertDontSee('Confirmed this financial year');
    }
}
