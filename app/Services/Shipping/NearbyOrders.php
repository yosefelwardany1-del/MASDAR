<?php

namespace App\Services\Shipping;

use App\Models\BusinessSetting;
use App\Models\Container;
use App\Models\Lookup;
use App\Services\Accounting\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * S7 2.9 (spec §5.10): FOB orders are loaded at their factories, and one client's goods may not
 * fill the container. For a container, the places it loads at (the factories of its FOB orders,
 * the warehouses of the others) are its anchors; open FOB orders not booked on any shipment, of
 * factories within `fob_nearby_km` of an anchor (or in the same city when a place has no map
 * position), are suggested with what they still have to ship and whether it fits what the
 * container has left. Read-only: the person books the order on the shipment.
 */
final class NearbyOrders
{
    public function __construct(private ShippingQueries $shipping, private ContainerPlanQueries $plans) {}

    /**
     * @param  list<int>|null  $clientIds  null: every client
     * @return array{anchors: list<array{name: string, city: ?string, lat: ?float, lng: ?float}>, left_cbm: ?string, left_kg: ?string, km: int, rows: Collection<int, object>}
     */
    public function for(Container $container, ?array $clientIds): array
    {
        $km = (int) BusinessSetting::current()->fob_nearby_km;
        $anchors = $this->anchors($container);
        [$leftCbm, $leftKg] = $this->left($container);
        if ($anchors === []) {
            return ['anchors' => [], 'left_cbm' => $leftCbm, 'left_kg' => $leftKg, 'km' => $km, 'rows' => collect()];
        }

        $candidates = DB::table('supplier_orders as so')
            ->join('parties as s', 's.id', '=', 'so.supplier_id')
            ->join('supplier_order_lines as sol', 'sol.supplier_order_id', '=', 'so.id')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')
            ->join('parties as c', 'c.id', '=', 'pi.client_id')
            ->where('so.status', 'open')
            ->where('so.load_from', 'factory')
            ->whereNull('sol.released_at')
            ->whereNotExists(fn ($q) => $q->from('shipment_orders as sb')->whereColumn('sb.supplier_order_id', 'so.id'))
            ->when($clientIds !== null, fn ($q) => $q->whereIn('pi.client_id', $clientIds))
            ->groupBy('so.id', 'so.number', 'so.delivery_date', 's.id', 's.name', 's.city', 's.latitude', 's.longitude')
            ->select(['so.id', 'so.number', 'so.delivery_date', 's.id as supplier_id', 's.name as supplier', 's.city', 's.latitude', 's.longitude'])
            ->selectRaw("STRING_AGG(DISTINCT c.name, ', ') AS clients")
            ->selectRaw('SUM(sol.cartons - COALESCE((SELECT SUM(cl.cartons) FROM container_loads cl WHERE cl.supplier_order_line_id = sol.id), 0)) AS cartons')
            ->selectRaw('SUM((sol.cartons - COALESCE((SELECT SUM(cl.cartons) FROM container_loads cl WHERE cl.supplier_order_line_id = sol.id), 0)) * COALESCE(pl.cbm_per_carton, 0)) AS cbm')
            ->selectRaw('SUM((sol.cartons - COALESCE((SELECT SUM(cl.cartons) FROM container_loads cl WHERE cl.supplier_order_line_id = sol.id), 0)) * COALESCE(pl.kg_per_carton, 0)) AS kg')
            ->selectRaw('BOOL_AND(COALESCE((SELECT SUM(g.cartons) FROM goods_receipts g WHERE g.supplier_order_line_id = sol.id), 0) >= sol.cartons) AS all_received')
            ->get();

        $rows = $candidates->map(function ($o) use ($anchors, $leftCbm, $leftKg) {
            [$distance, $sameCity] = $this->nearest($o, $anchors);
            $o->distance_km = $distance;
            $o->same_city = $sameCity;
            $o->cbm = Decimal::round((string) $o->cbm);
            $o->kg = Decimal::round((string) $o->kg);
            $o->fits = ($leftCbm === null || Decimal::cmp($o->cbm, $leftCbm) <= 0) && ($leftKg === null || Decimal::cmp($o->kg, $leftKg) <= 0);

            return $o;
        })->filter(fn ($o) => Decimal::isPositive((string) $o->cartons)
            && (($o->distance_km !== null && $o->distance_km <= $km) || ($o->distance_km === null && $o->same_city)))
            ->sortBy(fn ($o) => [$o->fits ? 0 : 1, $o->distance_km ?? PHP_INT_MAX, (string) $o->delivery_date, $o->number])
            ->values();

        return ['anchors' => $anchors, 'left_cbm' => $leftCbm, 'left_kg' => $leftKg, 'km' => $km, 'rows' => $rows];
    }

    /**
     * Where the container loads: the factories of the FOB orders booked on its shipment and the
     * warehouses of the others, each with its city and map position when known.
     *
     * @return list<array{name: string, city: ?string, lat: ?float, lng: ?float}>
     */
    public function anchors(Container $container): array
    {
        $orders = DB::table('shipment_orders as sb')
            ->join('supplier_orders as so', 'so.id', '=', 'sb.supplier_order_id')
            ->join('parties as s', 's.id', '=', 'so.supplier_id')
            ->where('sb.shipment_id', $container->shipment_id)
            ->where('so.status', '<>', 'cancelled')
            ->whereNotNull('so.load_from')
            ->get(['so.load_from', 's.id', 's.name', 's.city', 's.latitude', 's.longitude']);

        $anchors = [];
        foreach ($orders as $o) {
            if ($o->load_from === 'factory') {
                $anchors['s'.$o->id] = ['name' => $o->name, 'city' => $o->city, 'lat' => $this->coord($o->latitude), 'lng' => $this->coord($o->longitude)];
            } elseif (! isset($anchors['w'.$o->load_from])) {
                $w = Lookup::query()->ofList('warehouse')->where('code', $o->load_from)->first();
                $meta = (array) ($w?->meta ?? []);
                $anchors['w'.$o->load_from] = [
                    'name' => $w?->displayName() ?? $o->load_from, 'city' => null,
                    'lat' => $this->coord($meta['latitude'] ?? null), 'lng' => $this->coord($meta['longitude'] ?? null),
                ];
            }
        }

        return array_values($anchors);
    }

    /** @return array{0: ?string, 1: ?string} the CBM and KG the container has left: its capacity less the larger of its plan and what is loaded */
    private function left(Container $container): array
    {
        $row = $this->shipping->boardRow($container);
        $plan = $this->plans->totals($this->plans->lines($container, null), $row);
        $used = fn (string $planned, $loaded) => Decimal::cmp($planned, (string) ($loaded ?? 0)) >= 0 ? $planned : (string) $loaded;
        $left = fn (?string $cap, string $used) => $cap === null ? null : (Decimal::cmp($cap, $used) > 0 ? Decimal::sub($cap, $used) : '0.0000');

        return [
            $left($plan['capacity_cbm'], $used($plan['cbm'], $row?->loaded_cbm ?? 0)),
            $left($plan['capacity_kg'], $used($plan['kg'], $row?->loaded_kg ?? 0)),
        ];
    }

    /** @return array{0: ?int, 1: bool} the distance in km to the nearest anchor with a position (null when either has none), and whether one is in the same city */
    private function nearest(object $order, array $anchors): array
    {
        $lat = $this->coord($order->latitude);
        $lng = $this->coord($order->longitude);
        $best = null;
        $sameCity = false;
        foreach ($anchors as $a) {
            if ($lat !== null && $a['lat'] !== null) {
                $d = $this->km($lat, $lng, $a['lat'], $a['lng']);
                $best = $best === null ? $d : min($best, $d);
            }
            if ($order->city && $a['city'] && mb_strtolower(trim($order->city)) === mb_strtolower(trim((string) $a['city']))) {
                $sameCity = true;
            }
        }

        return [$best, $sameCity];
    }

    /** The great-circle distance between two points, rounded to the km (a guide, not a road distance). */
    private function km(float $lat1, float $lng1, float $lat2, float $lng2): int
    {
        $rad = M_PI / 180;
        $a = sin(($lat2 - $lat1) * $rad / 2) ** 2 + cos($lat1 * $rad) * cos($lat2 * $rad) * sin(($lng2 - $lng1) * $rad / 2) ** 2;

        return (int) round(6371 * 2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    private function coord(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
