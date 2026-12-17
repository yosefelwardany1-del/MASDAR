<?php

namespace App\Services\Shipping;

use App\Models\BusinessSetting;
use App\Models\Container;
use App\Models\ContainerFreightBill;
use App\Models\Lookup;
use App\Models\OperationExpense;
use App\Models\Payment;
use App\Models\ShipmentCertificate;
use App\Services\Accounting\PostingService;
use App\Services\Compliance\CertificateQueries;
use App\Services\Workflow\GateResult;
use App\Support\Text;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a container waits for between loading and sailing (S7 2.11–2.12, spec §5.10). Read-only;
 * ShipmentCertificateService and ContainerTrackingService assert it, and PostgreSQL holds the
 * SC rule (container_events_sc_guard).
 *
 * - A container holding an item that needs a PC takes one SC for all its goods. Before it is asked
 *   for, the invoice is matched with the packing list: every item priced, with its HS code, and a
 *   valid PC for its factory.
 * - It is not "On board" before its SC (when needed) and with the proofs of the expenses paid at
 *   loading.
 */
final class ShippedGates
{
    public function __construct(private ShippingQueries $queries, private CertificateQueries $certificates) {}

    public function needsSc(Container $container): bool
    {
        return (bool) DB::selectOne('SELECT container_needs_sc(?) AS needs', [$container->id])->needs;
    }

    public function currentSc(Container $container): ?ShipmentCertificate
    {
        return ShipmentCertificate::query()->where('container_id', $container->id)->whereNull('voided_at')->first();
    }

    /** Whether recording $status first takes the container to "On board" or past it. */
    public function crossesBoard(Container $container, string $status): bool
    {
        $sorts = Lookup::query()->where('list', 'container_status')->pluck('sort', 'code');
        if (! isset($sorts['on_board'], $sorts[$status]) || (int) $sorts[$status] < (int) $sorts['on_board']) {
            return false;
        }
        $last = $this->queries->boardRow($container)?->status_sort;

        return $last === null || (int) $last < (int) $sorts['on_board'];
    }

    /**
     * Before the SC is asked for: the goods are matched — the invoice and the packing list come from
     * the same loads, so what can differ is an item without a price or an HS code — and every item
     * that needs a PC has a valid one for its factory.
     */
    public function scRequest(Container $container): GateResult
    {
        $gate = GateResult::for(Text::of('Before asking for the SC'));
        $fixLoad = route('containers.show', $container).'#contents';

        $lines = $this->lines($container);
        $gate->blockIf($lines->isEmpty(), Text::of('Nothing is loaded in this container yet.'), $fixLoad);
        $gate->warnIf($lines->isNotEmpty() && ! $this->needsSc($container), Text::of('No item in this container needs a PC: it needs no SC.'));
        $sealed = Lookup::query()->where('list', 'container_status')->where('code', 'loaded_sealed')->value('sort');
        $sort = $this->queries->boardRow($container)?->status_sort;
        $gate->warnIf($lines->isNotEmpty() && $sealed !== null && ($sort === null || (int) $sort < (int) $sealed),
            Text::of('Loading is not finished: the packing list may still change.'), route('containers.show', $container).'#journey');

        foreach ($lines as $line) {
            $item = $line->product_code ? $line->product_code.' '.$line->description : $line->description;
            $fixPi = route('proforma-invoices.show', $line->proforma_invoice_id);
            $gate->blockIf(bccomp((string) $line->unit_price, '0', 4) <= 0, Text::of('The invoice has no price for :item (:pi).', ['item' => $item, 'pi' => $line->pi_number]), $fixPi);
            $gate->blockIf(blank($line->hs_code), Text::of('The invoice has no HS code for :item.', ['item' => $item]),
                $line->product_id ? route('products.edit', $line->product_id) : $fixPi);
            if ($line->needs_pc && $line->product_id) {
                ['state' => $state] = $this->certificates->stateFor((int) $line->product_id, $line->supplier_id ? (int) $line->supplier_id : null);
                $fixPc = route('products.show', $line->product_id).'#certificates';
                $gate->blockIf($state === CertificateQueries::MISSING, Text::of(':item has no PC for :factory.', ['item' => $item, 'factory' => (string) $line->supplier_name]), $fixPc);
                $gate->blockIf($state === CertificateQueries::EXPIRED, Text::of('The PC of :item for :factory has expired.', ['item' => $item, 'factory' => (string) $line->supplier_name]), $fixPc);
            }
        }

        return $gate;
    }

    /** Before the container is first recorded "On board" (or past it). */
    public function onBoard(Container $container): GateResult
    {
        $gate = GateResult::for(Text::of('Before the container is on board'));
        $gate->blockIf($this->needsSc($container) && ! $this->currentSc($container),
            Text::of('The container holds an item that needs a PC: record its SC first.'), route('containers.show', $container).'#sc');

        $expenses = OperationExpense::query()->where('container_id', $container->id)->where('stage', 'loading')->whereNull('voided_at')->get();
        $gate->warnIf($expenses->isEmpty(), Text::of('No loading expenses are recorded. If labour or other costs were paid at loading, record them first.'),
            route('containers.show', $container).'#expenses');
        foreach ($expenses->where('paid_by', 'office') as $expense) {
            $hasProof = $expense->payment_id && DB::table('attachments')
                ->where('attachable_type', (new Payment)->getMorphClass())->where('attachable_id', $expense->payment_id)->exists();
            $gate->blockIf(! $hasProof, Text::of('The loading expense of :date (:amount :currency) has lost its proof of payment.', [
                'date' => $expense->incurred_on->toDateString(), 'amount' => number_format((float) $expense->amount, 2), 'currency' => $expense->currency,
            ]), $expense->payment_id ? route('payments.show', $expense->payment_id) : null);
        }

        return $gate;
    }

    /**
     * Before the container is invoiced to the client (S7 2.12): its costs are complete — the shipping
     * agent's freight bill recorded with its document (not needed when every PI in it is EXW: the
     * client carries the goods from the factory), and posted to the agent's statement (a warning
     * while accounting has not posted it). A commission invoice waits until MASDAR says what the
     * commission is a percentage of (Q-T7).
     */
    public function invoice(Container $container): GateResult
    {
        $gate = GateResult::for(Text::of('Before the container is invoiced'));
        $bill = ContainerFreightBill::query()->where('container_id', $container->id)->whereNull('voided_at')->first();
        $types = DB::table('container_loads as cl')
            ->join('supplier_order_lines as sol', 'sol.id', '=', 'cl.supplier_order_line_id')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')
            ->where('cl.container_id', $container->id)->distinct()->pluck('pi.pi_type');
        $exWorks = $types->isNotEmpty() && $types->every(fn ($t) => $t === 'EXW');
        $fix = route('containers.show', $container).'#freight';
        $gate->blockIf(! $bill && ! $exWorks, Text::of('Record the shipping agent\'s freight bill first: the container is invoiced once its costs are complete.'), $fix);
        if ($bill) {
            $posted = DB::table('journal_entries')->where('source_type', PostingService::SOURCE_FREIGHT_BILL)->where('source_id', $bill->id)->whereNull('reverses_entry_id')->exists();
            $gate->warnIf(! $posted, Text::of('The freight bill is not posted to the shipping agent\'s statement yet.'),
                auth()->user()?->can('accounting.edit') ? route('accounting.to-post.index').'#freight-bills' : null);
        }
        $gate->blockIf($container->invoice_basis === 'commission' && blank(BusinessSetting::current()->commission_base),
            Text::of('Choose on Lists & options what the commission is a percentage of.'),
            auth()->user()?->can('configuration.edit') ? route('configuration.index').'#commission_base' : null);

        return $gate;
    }

    /**
     * S7 2.13: the PCs that cover the container's goods — one row per item that needs a PC and the
     * factory that made it, with its current certificate (scans loaded) and its state today.
     */
    public function certificates(Container $container): Collection
    {
        return $this->lines($container)->filter(fn ($line) => $line->needs_pc && $line->product_id)
            ->unique(fn ($line) => $line->product_id.':'.$line->supplier_id)
            ->map(function ($line) {
                ['state' => $state, 'certificate' => $certificate] = $this->certificates->stateFor((int) $line->product_id, $line->supplier_id ? (int) $line->supplier_id : null);

                return (object) [
                    'product_id' => (int) $line->product_id, 'item' => trim($line->product_code.' '.$line->description),
                    'supplier_name' => $line->supplier_name, 'state' => $state, 'certificate' => $certificate?->load('attachments'),
                ];
            })->values();
    }

    /**
     * The container's goods per PI line (all clients): price, HS code, whether it needs a PC and
     * the factory, for the SC check.
     */
    public function lines(Container $container): Collection
    {
        return DB::table('container_loads as cl')
            ->join('supplier_order_lines as sol', 'sol.id', '=', 'cl.supplier_order_line_id')
            ->join('supplier_orders as so', 'so.id', '=', 'sol.supplier_order_id')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')
            ->leftJoin('products as pr', 'pr.id', '=', 'pl.product_id')
            ->leftJoin('parties as s', 's.id', '=', 'so.supplier_id')
            ->where('cl.container_id', $container->id)
            ->groupBy('pl.id', 'pi.id', 'pr.id', 'so.supplier_id', 's.name')
            ->havingRaw('SUM(cl.cartons) > 0')
            ->orderBy('pi.pi_number')->orderBy('pl.line_no')
            ->get(['pl.id', 'pl.description', 'pl.unit_price', 'pl.needs_pc', 'pl.product_id', 'pi.id as proforma_invoice_id', 'pi.pi_number',
                'pr.code as product_code', 'pr.hs_code', 'so.supplier_id', 's.name as supplier_name']);
    }
}
