<?php

namespace App\Services\Orders;

use App\Models\Container;
use App\Models\Lookup;
use App\Models\ProformaInvoice;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Services\Crm\CrmQueries;
use App\Services\Shipping\ShippingQueries;
use App\Services\SupplierOrders\OrderStepService;
use App\Support\Access\Visibility;
use Illuminate\Support\Facades\DB;

/**
 * S5 1.10 ("Orders: the customer manager and other managers check each order's status") and the
 * meeting's "order status follow-up table": one PI's whole path in one place — the stage it has
 * reached, each order contract with its steps, the cartons ordered, received and loaded per line,
 * and the containers holding its goods. Read-only; every figure counts all revisions of the PI
 * number, as the documents do (orders made from an earlier revision still belong to the order).
 */
class OrderStatus
{
    /** The stages a PI goes through in the documents, in order (CrmQueries::stagesOfPis). */
    public const STAGES = ['pi_sent', 'confirmed', 'in_production', 'shipped', 'delivered'];

    public function __construct(private CrmQueries $crm, private OrderStepService $steps, private ShippingQueries $shipping) {}

    /**
     * @return array{stage: ?string, since: ?string, stages: list<array<string, mixed>>, orders: list<array<string, mixed>>,
     *               lines: list<object>, containers: list<object>, late: int}
     */
    public function for(ProformaInvoice $pi, User $viewer): array
    {
        [$stage, $since] = $this->crm->stagesOfPis([(object) $pi->only(['pi_number', 'status', 'issued_at', 'accepted_at', 'confirmed_at'])])[$pi->pi_number] ?? [null, null];
        $reached = $stage === null ? -1 : array_search($stage, self::STAGES, true);
        $names = Lookup::options('client_stage');
        $stages = [];
        foreach (self::STAGES as $i => $code) {
            $stages[] = ['label' => $names[$code] ?? $code, 'state' => $i < $reached ? 'done' : ($i === $reached ? 'current' : 'todo'),
                'date' => $i === $reached ? $since?->toDateString() : null];
        }

        $orders = [];
        $late = 0;
        if ($viewer->can('supplier_orders.view')) {
            $seeSuppliers = Visibility::canSeeSupplierPrices($viewer);
            $stepList = $this->steps->activeSteps();
            $list = SupplierOrder::query()
                ->whereIn('id', DB::table('supplier_order_lines as sol')->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
                    ->join('proforma_invoices as p', 'p.id', '=', 'pl.proforma_invoice_id')->where('p.pi_number', $pi->pi_number)->select('sol.supplier_order_id'))
                ->with('supplier:id,name')->orderBy('id')->get();
            $states = $this->steps->boardStates($list, $stepList);
            foreach ($list as $order) {
                $own = $states[$order->id] ?? [];
                $next = $stepList->first(fn ($s) => isset($own[$s->id]) && ! $own[$s->id]->isSettled());
                $lateHere = collect($own)->filter(fn ($s) => $s->state === 'late')->count();
                $late += $order->status === 'open' ? $lateHere : 0;
                $orders[] = [
                    'order' => $order,
                    'supplier' => $seeSuppliers ? $order->supplier?->name : null,
                    'settled' => collect($own)->filter->isSettled()->count(),
                    'total' => $stepList->count(),
                    'late' => $lateHere,
                    'next' => $next ? ['label' => $next->displayName(), 'state' => $own[$next->id]->state, 'date' => $own[$next->id]->date()?->toDateString()] : null,
                ];
            }
        }

        // Per line of the current revision: ordered, on live order contracts, received, loaded.
        $lines = DB::select(<<<'SQL'
            SELECT pl.line_no, pl.description, pl.unit, pl.cartons AS ordered,
                   COALESCE(o.on_order, 0) AS on_order, COALESCE(o.received, 0) AS received, COALESCE(o.loaded, 0) AS loaded
            FROM pi_lines pl
            LEFT JOIN LATERAL (
                SELECT SUM(sol.cartons) AS on_order,
                       SUM((SELECT COALESCE(SUM(g.cartons), 0) FROM goods_receipts g WHERE g.supplier_order_line_id = sol.id)) AS received,
                       SUM((SELECT COALESCE(SUM(c.cartons), 0) FROM container_loads c WHERE c.supplier_order_line_id = sol.id)) AS loaded
                FROM supplier_order_lines sol
                JOIN supplier_orders so ON so.id = sol.supplier_order_id AND so.status <> 'cancelled'
                JOIN pi_lines x ON x.id = sol.pi_line_id
                JOIN proforma_invoices xp ON xp.id = x.proforma_invoice_id
                WHERE sol.released_at IS NULL AND xp.pi_number = ? AND x.line_no = pl.line_no
            ) o ON true
            WHERE pl.proforma_invoice_id = ?
            ORDER BY pl.line_no
        SQL, [$pi->pi_number, $pi->id]);

        $containers = [];
        if ($viewer->can('containers.view')) {
            $statusNames = Lookup::options('container_status');
            $rows = DB::select(<<<'SQL'
                SELECT cl.container_id, SUM(cl.cartons) AS cartons
                FROM container_loads cl
                JOIN supplier_order_lines sol ON sol.id = cl.supplier_order_line_id
                JOIN pi_lines pl ON pl.id = sol.pi_line_id
                JOIN proforma_invoices p ON p.id = pl.proforma_invoice_id
                WHERE p.pi_number = ?
                GROUP BY cl.container_id HAVING SUM(cl.cartons) > 0
            SQL, [$pi->pi_number]);
            $models = Container::query()->whereIn('id', array_column($rows, 'container_id'))->with(['shipment', 'latestEvent'])->get()->keyBy('id');
            foreach ($rows as $row) {
                $c = $models->get($row->container_id);
                if (! $c || ! $this->shipping->canSeeContainer($viewer, $c)) {
                    continue;
                }
                $status = $c->latestEvent?->status;
                $containers[] = (object) ['container' => $c, 'cartons' => $row->cartons, 'status' => $status ? ($statusNames[$status] ?? $status) : null,
                    'eta' => $c->shipment?->eta?->toDateString()];
            }
        }

        return ['stage' => $stage, 'since' => $since?->toDateString(), 'stages' => $stages, 'orders' => $orders, 'lines' => $lines, 'containers' => $containers, 'late' => $late];
    }
}
