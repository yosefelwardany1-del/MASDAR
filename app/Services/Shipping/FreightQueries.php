<?php

namespace App\Services\Shipping;

use App\Models\FreightQuote;
use App\Models\FreightRequest;
use App\Models\Lookup;
use App\Models\User;
use App\Services\Accounting\Decimal;
use App\Services\Finance\FxRateService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The read side of freight requests (S7 2.8): what a client's goods still need shipping and when
 * they are all expected in, how many containers of a type hold them (68 CBM / 28 t for a 40HQ), and
 * the agents' quotes compared in the book currency with the cheapest valid one suggested.
 */
final class FreightQueries
{
    public function __construct(private FxRateService $rates, private ShippingQueries $shipping) {}

    /** @return array{cbm: ?string, kg: ?string} the container type's volume and weight limits, from the container_type list */
    public function capacity(string $type): array
    {
        $meta = (array) (Lookup::query()->ofList('container_type')->where('code', $type)->value('meta') ?? []);

        return [
            'cbm' => isset($meta['cbm']) && is_numeric($meta['cbm']) ? (string) $meta['cbm'] : null,
            'kg' => isset($meta['max_kg']) && is_numeric($meta['max_kg']) ? (string) $meta['max_kg'] : null,
        ];
    }

    /** How many containers of $type hold $cbm and $kg; null when the type has no limits to count by. */
    public function containersNeeded(string $type, ?string $cbm, ?string $kg): ?int
    {
        $cap = $this->capacity($type);
        $needs = [];
        foreach (['cbm' => $cbm, 'kg' => $kg] as $key => $value) {
            if ($cap[$key] !== null && Decimal::isPositive($cap[$key]) && $value !== null && Decimal::isPositive($value)) {
                $needs[] = (int) ceil((float) bcdiv($value, $cap[$key], 6));
            }
        }

        return $needs === [] ? ($cap['cbm'] === null && $cap['kg'] === null ? null : 1) : max(1, ...$needs);
    }

    /**
     * What of $clientId's ordered goods is still to ship: CBM, KG and cartons ordered and not
     * loaded on live order contracts (released lines left out), of which in the warehouse; and
     * when all of it is expected in — the latest delivery date of the orders not fully received
     * (today when all is in), with the order contracts that have no delivery date yet.
     *
     * @return array{cbm: string, kg: string, cartons: string, in_warehouse_cbm: string, orders: int, ready_on: ?string, undated: list<string>}
     */
    public function clientGoods(int $clientId): array
    {
        $lines = DB::table('supplier_order_lines as sol')
            ->join('supplier_orders as so', 'so.id', '=', 'sol.supplier_order_id')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')
            ->where('pi.client_id', $clientId)
            ->where('so.status', '<>', 'cancelled')
            ->whereNull('sol.released_at')
            ->selectRaw('sol.cartons, pl.cbm_per_carton, pl.kg_per_carton, so.number, so.delivery_date')
            ->selectRaw('COALESCE((SELECT SUM(g.cartons) FROM goods_receipts g WHERE g.supplier_order_line_id = sol.id), 0) AS received')
            ->selectRaw('COALESCE((SELECT SUM(c.cartons) FROM container_loads c WHERE c.supplier_order_line_id = sol.id), 0) AS loaded')
            ->get();

        $cbm = $kg = $cartons = $inWarehouse = '0';
        $latest = null;
        $undated = [];
        $orders = [];
        foreach ($lines as $l) {
            $left = bcsub((string) $l->cartons, (string) $l->loaded, 4);
            if (Decimal::cmp($left, '0') <= 0) {
                continue;
            }
            $orders[$l->number] = true;
            $cartons = bcadd($cartons, $left, 4);
            $cbm = bcadd($cbm, bcmul($left, (string) ($l->cbm_per_carton ?? 0), 4), 4);
            $kg = bcadd($kg, bcmul($left, (string) ($l->kg_per_carton ?? 0), 4), 4);
            $stock = bcsub((string) $l->received, (string) $l->loaded, 4);
            if (Decimal::isPositive($stock)) {
                $inWarehouse = bcadd($inWarehouse, bcmul($stock, (string) ($l->cbm_per_carton ?? 0), 4), 4);
            }
            if (Decimal::cmp((string) $l->received, (string) $l->cartons) < 0) {
                if ($l->delivery_date === null) {
                    $undated[$l->number] = $l->number;
                } elseif ($latest === null || $l->delivery_date > $latest) {
                    $latest = (string) $l->delivery_date;
                }
            }
        }

        $readyOn = $latest ?? ($orders !== [] && $undated === [] ? today()->toDateString() : null);
        if ($readyOn !== null && $readyOn < today()->toDateString()) {
            $readyOn = today()->toDateString();
        }

        return [
            'cbm' => $cbm, 'kg' => $kg, 'cartons' => $cartons, 'in_warehouse_cbm' => $inWarehouse,
            'orders' => count($orders), 'ready_on' => $readyOn, 'undated' => array_values($undated),
        ];
    }

    /**
     * The request's quotes compared: each with inland, sea and total in the book currency at the
     * latest rates (null when a rate is missing), whether it is still valid, and the cheapest
     * valid one not withdrawn marked best.
     *
     * @return Collection<int, array{quote: FreightQuote, inland: ?string, sea: ?string, total: ?string, valid: bool, best: bool, missing: ?string}>
     */
    public function compare(FreightRequest $request): Collection
    {
        $today = today()->toDateString();
        $rows = $request->quotes()->with(['agent', 'creator'])->get()->map(function (FreightQuote $q) use ($today) {
            $inland = $this->inBook((string) $q->inland_amount, $q->inland_currency);
            $sea = $this->inBook((string) $q->sea_amount, $q->sea_currency);
            $missing = $inland === null ? $q->inland_currency : ($sea === null ? $q->sea_currency : null);

            return [
                'quote' => $q,
                'inland' => $inland,
                'sea' => $sea,
                'total' => $missing === null ? Decimal::add($inland, $sea) : null,
                'valid' => $q->valid_until === null || $q->valid_until->toDateString() >= $today,
                'best' => false,
                'missing' => $missing,
            ];
        });

        $best = $rows->filter(fn ($r) => $r['valid'] && $r['total'] !== null && ! $r['quote']->isWithdrawn())
            ->sortBy(fn ($r) => [(float) $r['total'], $r['quote']->id])->first();

        return $rows->map(fn ($r) => ['best' => $best !== null && $r['quote']->id === $best['quote']->id] + $r)
            ->sortBy(fn ($r) => [$r['quote']->isWithdrawn() ? 1 : 0, $r['total'] === null ? 1 : 0, (float) ($r['total'] ?? 0), $r['quote']->id])
            ->values();
    }

    public function latestRound(FreightRequest $request): int
    {
        return (int) $request->offers()->max('round');
    }

    /** The offers of the latest round sent, A first. */
    public function latestOffers(FreightRequest $request): Collection
    {
        $round = $this->latestRound($request);

        return $round === 0 ? collect() : $request->offers()->where('round', $round)->with('quote.agent')->get();
    }

    /** The freight requests $user may see: sales limited to their own clients see theirs. */
    public function visible(User $user): Builder
    {
        $clientIds = $this->shipping->visibleClientIds($user);

        return FreightRequest::query()->when($clientIds !== null, fn (Builder $q) => $q->whereIn('client_id', $clientIds));
    }

    public function canSee(User $user, FreightRequest $request): bool
    {
        return $this->visible($user)->whereKey($request->id)->exists();
    }

    /** $amount of $currency in the book currency at the latest rate; null when there is none. */
    public function inBook(string $amount, string $currency): ?string
    {
        if (Decimal::isZero($amount)) {
            return '0.0000';
        }
        $rate = $this->rates->rateFor($currency, today());

        return $rate === null ? null : Decimal::round(bcmul($amount, $rate, 8));
    }
}
