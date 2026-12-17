<?php

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Security\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsReference;
use Tests\TestCase;

/**
 * The menu follows the structure MASDAR sent (spec §5.9, S5): its five sections in its order,
 * then HR and Administration; each screen under the section that holds it.
 */
class MenuStructureTest extends TestCase
{
    use RefreshDatabase, SeedsReference;

    private const SECTIONS = [
        'dashboard' => ['home', 'notices', 'analytics'],
        'operations' => ['sourcing', 'quotations', 'proforma_invoices', 'supplier_orders', 'goods_receipts', 'containers', 'service_invoices', 'claims'],
        'parties' => ['clients', 'suppliers', 'shipping_companies'],
        'accounting' => ['payments', 'bank_reconciliation', 'accounting', 'finance_reports', 'expense_claims', 'budgets', 'fixed_assets', 'profit'],
        'marketing' => ['crm', 'products', 'samples'],
        'hr' => ['employees', 'leave', 'payroll'],
        'admin' => ['configuration', 'users', 'roles', 'settings', 'audit_log', 'import_export'],
    ];

    public function test_the_registry_is_in_masdars_order(): void
    {
        $registry = [];
        foreach (config('screens') as $key => $screen) {
            $registry[$screen['group']][] = $key;
        }
        $this->assertSame(self::SECTIONS, $registry);
    }

    public function test_the_sidebar_shows_the_sections_in_that_order(): void
    {
        $manager = User::factory()->create(['locale' => 'en'])->assignRole(Roles::MANAGER);
        $html = $this->actingAs($manager)->get(route('dashboard'))->assertOk()->getContent();
        preg_match_all('/<div class="app-nav__group">([^<]+)<\/div>/', $html, $m);
        $this->assertSame(['Dashboard', 'Operations', 'Customers, suppliers &amp; shipping agents', 'Accounting', 'Marketing &amp; development', 'HR', 'Administration'],
            array_map('trim', $m[1]), 'a manager sees every section, in S5\'s order');

        // A page names its section above its title.
        $this->actingAs($manager)->get(route('sourcing.index'))->assertOk()->assertSee('app-topbar__crumb', false)->assertSeeInOrder(['Operations', 'Factory quotes']);
    }
}
