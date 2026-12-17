<?php

namespace App\Http\Controllers;

use App\Security\Roles;
use App\Services\Compliance\CertificateQueries;
use App\Services\Dashboard\AttentionQueries;
use App\Services\Dashboard\PerformanceQueries;
use App\Services\SupplierOrders\SupplierDues;
use App\Support\Access\Visibility;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    /**
     * The home page: what needs attention today, limited to what the user may see. Needs
     * sign-in only, so a user with no roles still lands here.
     */
    public function __invoke(Request $request, AttentionQueries $attention): View
    {
        $user = $request->user();
        $seesOrders = $user->can('supplier_orders.view');
        $seesContainers = $user->can('containers.view');
        $onlyMine = $user->hasRole(Roles::MERCHANDISER) && ! $user->hasRole(Roles::MANAGER);

        $counts = ($seesOrders || $seesContainers || $user->can('proforma_invoices.view')) ? $attention->counts() : null;
        // S7 (spec §5.10 row 2.7): supplier payments due, for those who see suppliers' prices and payments.
        if ($user->can('payments.view') && Visibility::canSeeSupplierPrices($user)) {
            $counts = ($counts ?? []) + ['supplier_dues' => app(SupplierDues::class)->dueCount()];
        }

        return view('dashboard', [
            'counts' => $counts,
            'steps' => $seesOrders ? $attention->steps($onlyMine ? $user->id : null, 15) : collect(),
            'containers' => $seesContainers ? $attention->containers(Visibility::ownClientsOnly($user) ? $user->id : null, 15) : collect(),
            // S7 2.12, 2.13: release documents to prepare before arrival, freight bills still to come.
            'releaseDocuments' => $user->can('containers.edit') ? $attention->releaseDocuments(Visibility::ownClientsOnly($user) ? $user->id : null, 10) : collect(),
            'freightBillsMissing' => $user->can('containers.edit') && ! Visibility::ownClientsOnly($user) ? $attention->freightBillsMissing(10) : collect(),
            'tasks' => $user->can('crm.view') ? $attention->tasks($user->id) : collect(),
            // HR (spec §5.7): documents for those who keep the employee file, leave for those who decide it.
            'documents' => $user->can('employees.edit') ? $attention->expiringDocuments(10) : collect(),
            'pendingLeave' => $user->can('leave.approve') ? $attention->pendingLeave(10)->reject(fn ($r) => $r->employee?->user_id === $user->id)->values() : collect(),
            // S5 section 0: business performance, for those who see the analysis.
            'performance' => $user->can('analytics.view') ? app(PerformanceQueries::class)->for($user) : null,
            // S7 (spec §5.10): SABER certificates expired or expiring, for those who see products.
            'certificates' => $user->can('products.view') ? app(CertificateQueries::class)->expiring(10) : collect(),
            'seesOrders' => $seesOrders,
            'seesContainers' => $seesContainers,
        ]);
    }
}
