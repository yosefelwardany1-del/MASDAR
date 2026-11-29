<?php

namespace App\Services\Shipping;

use App\Models\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The container loading plan read side (S5 1.6): every line of the order contracts booked on the
 * container's shipment, with what is ordered, received, loaded here and elsewhere, and planned here;
 * and the plan's CBM and KG against the container's capacity. Read-only.
 */
class ContainerPlanQueries
{
    /**
     * @param  list<int>|null  $clientIds  null: every client
     * @return Collection<int, object>
     */
    public function lines(Container $container, ?array $clientIds): Collection
    {
        $received = '(SELECT COALESCE(SUM(gr.cartons), 0) FROM goods_receipts gr WHERE gr.supplier_order_line_id = sol.id)';
        $loadedHere = '(SELECT COALESCE(SUM(cl.cartons), 0) FROM container_loads cl WHERE cl.supplier_order_line_id = sol.id AND cl.container_id = ?)';
        $loadedAll = '(SELECT COALESCE(SUM(cl.cartons), 0) FROM container_loads cl WHERE cl.supplier_order_line_id = sol.id)';

        return DB::table('shipment_orders as so_b')
            ->join('supplier_orders as so', 'so.id', '=', 'so_b.supplier_order_id')
            ->join('supplier_order_lines as sol', 'sol.supplier_order_id', '=', 'so.id')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')
            ->join('parties as cp', 'cp.id', '=', 'pi.client_id')
            ->leftJoin('container_plan_lines as cpl', fn ($j) => $j->on('cpl.supplier_order_line_id', '=', 'sol.id')->where('cpl.container_id', '=', $container->id))
            ->where('so_b.shipment_id', $container->shipment_id)
            ->where('so.status', '<>', 'cancelled')
            ->whereNull('sol.released_at')
            ->when($clientIds !== null, fn ($q) => $q->whereIn('pi.client_id', $clientIds))
            ->orderBy('so.number')->orderBy('pl.line_no')
            ->select([
                'sol.id as supplier_order_line_id', 'so.number as supplier_order_number', 'so.load_from', 'pi.pi_number', 'cp.name as client_name',
                'pl.line_no', 'pl.description', 'pl.unit', 'sol.qty_per_carton', 'pl.cbm_per_carton', 'pl.kg_per_carton', 'sol.cartons as ordered',
            ])
            ->selectRaw("$received AS received")
            ->selectRaw("$loadedHere AS loaded_here", [$container->id])
            ->selectRaw("$loadedAll - $loadedHere AS loaded_elsewhere", [$container->id])
            ->selectRaw('COALESCE(cpl.cartons, 0) AS planned')
            ->get();
    }

    /**
     * The plan's totals and the container's capacity (Lists & options, container types).
     *
     * @return array{cartons: string, cbm: string, kg: string, capacity_cbm: ?string, capacity_kg: ?string, fill_cbm: ?int, fill_kg: ?int}
     */
    public function totals(Collection $lines, ?object $boardRow): array
    {
        $cartons = '0';
        $cbm = '0';
        $kg = '0';
        foreach ($lines as $l) {
            $cartons = bcadd($cartons, (string) $l->planned, 4);
            $cbm = bcadd($cbm, bcmul((string) $l->planned, (string) ($l->cbm_per_carton ?? 0), 6), 6);
            $kg = bcadd($kg, bcmul((string) $l->planned, (string) ($l->kg_per_carton ?? 0), 6), 6);
        }
        $capCbm = $boardRow?->capacity_cbm !== null ? (string) $boardRow->capacity_cbm : null;
        $capKg = $boardRow?->capacity_kg !== null ? (string) $boardRow->capacity_kg : null;
        $fill = fn (string $part, ?string $cap) => $cap !== null && bccomp($cap, '0', 4) > 0 ? (int) round((float) bcdiv(bcmul($part, '100', 6), $cap, 6)) : null;

        return ['cartons' => $cartons, 'cbm' => $cbm, 'kg' => $kg, 'capacity_cbm' => $capCbm, 'capacity_kg' => $capKg,
            'fill_cbm' => $fill($cbm, $capCbm), 'fill_kg' => $fill($kg, $capKg)];
    }
}
