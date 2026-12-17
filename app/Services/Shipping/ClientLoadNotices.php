<?php

namespace App\Services\Shipping;

use App\Models\Container;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\User;
use App\Services\Notices\NoticeService;
use App\Services\SupplierOrders\Quantity;
use App\Support\Text;
use Illuminate\Support\Facades\DB;

/**
 * Tell a client what went into a container and what did not (S7 2.10, spec §5.10): their goods in
 * the container, and of the order contracts in it, what is still in the warehouse and what the
 * factory has not delivered yet. One notice per container, client and day: a later load or unload
 * the same day replaces the notice not sent yet.
 */
final class ClientLoadNotices
{
    public function __construct(private NoticeService $notices) {}

    public function tell(Container $container, int $clientId, string $on, User $by): ?PartyNotice
    {
        $client = Party::query()->find($clientId);
        if (! $client) {
            return null;
        }
        $lines = DB::table('supplier_order_lines as sol')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')
            ->leftJoin('products as pr', 'pr.id', '=', 'pl.product_id')
            ->where('pi.client_id', $clientId)->whereNull('sol.released_at')
            ->whereIn('sol.supplier_order_id', DB::table('container_loads as cl')->join('supplier_order_lines as l', 'l.id', '=', 'cl.supplier_order_line_id')
                ->where('cl.container_id', $container->id)->select('l.supplier_order_id'))
            ->orderBy('pi.pi_number')->orderBy('pl.line_no')
            ->select(['sol.id', 'sol.cartons as ordered', 'pl.description', 'pr.name as product_name', 'pi.pi_number', 'pi.revision'])
            ->selectRaw('(SELECT COALESCE(SUM(g.cartons), 0) FROM goods_receipts g WHERE g.supplier_order_line_id = sol.id) AS received')
            ->selectRaw('(SELECT COALESCE(SUM(c.cartons), 0) FROM container_loads c WHERE c.supplier_order_line_id = sol.id) AS loaded')
            ->selectRaw('(SELECT COALESCE(SUM(c.cartons), 0) FROM container_loads c WHERE c.supplier_order_line_id = sol.id AND c.container_id = ?) AS here', [$container->id])
            ->get();

        $item = fn ($l) => trim(($l->product_name ?? '') ?: (string) $l->description);
        $pi = fn ($l) => (int) $l->revision > 1 ? $l->pi_number.' rev '.$l->revision : $l->pi_number;
        $name = $container->container_no ?: '#'.$container->id;
        $parts = [Text::of('Loaded in container :container on :date:', ['container' => $name, 'date' => $on])];
        $loaded = $lines->filter(fn ($l) => bccomp((string) $l->here, '0', 4) > 0);
        foreach ($loaded as $l) {
            $parts[] = Text::of('- :item (:pi): :cartons cartons.', ['item' => $item($l), 'pi' => $pi($l), 'cartons' => Quantity::trim((string) $l->here)]);
        }
        if ($loaded->isEmpty()) {
            $parts[] = Text::of('Nothing of yours is in it now.');
        }
        $rest = [];
        foreach ($lines as $l) {
            $inWarehouse = bcsub((string) $l->received, (string) $l->loaded, 4);
            $notReceived = bcsub((string) $l->ordered, (string) $l->received, 4);
            if (bccomp($inWarehouse, '0', 4) > 0) {
                $rest[] = Text::of('- :item (:pi): :cartons cartons are still in our warehouse.', ['item' => $item($l), 'pi' => $pi($l), 'cartons' => Quantity::trim($inWarehouse)]);
            }
            if (bccomp($notReceived, '0', 4) > 0) {
                $rest[] = Text::of('- :item (:pi): :cartons cartons are not delivered by the factory yet.', ['item' => $item($l), 'pi' => $pi($l), 'cartons' => Quantity::trim($notReceived)]);
            }
        }
        if ($rest !== []) {
            $parts[] = Text::of('Not in this container:');
            array_push($parts, ...$rest);
        }

        $prefix = 'goods_loaded:'.$container->id.':'.$clientId.':'.$on.':';
        $last = (int) DB::table('container_loads')->where('container_id', $container->id)->max('id');
        PartyNotice::query()->where('party_id', $clientId)->where('event', 'goods_loaded')->where('dedupe_key', 'like', $prefix.'%')
            ->where('dedupe_key', '<>', $prefix.$last)->get()
            ->filter(fn (PartyNotice $n) => $n->isOpen())->each(fn (PartyNotice $n) => $this->notices->cancel($n, $by));

        return $this->notices->notify($client, 'goods_loaded', Text::join($parts, "\n"), $container, $prefix.$last, $by);
    }
}
