<?php

namespace App\Services\Orders;

use App\Models\Lookup;
use App\Models\Party;
use App\Models\ProformaInvoice;
use App\Models\User;
use App\Services\Claims\NoteQueries;
use App\Services\Crm\CrmQueries;
use App\Services\Dashboard\AttentionQueries;
use App\Support\Access\Visibility;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * S7 section 4 (spec §5.10): every client order — the current revision of each PI issued, accepted
 * or confirmed — with the stage it has reached (CrmQueries::stagesOfPis), its cartons ordered,
 * received and loaded, its containers' arrival, what holds it (late order steps, booked to ship and
 * not paid in full) and a tone: done (delivered), needs action, or in progress. Read-only.
 */
class OrderBoard
{
    public const STAGES = ['pi_sent', 'confirmed', 'in_production', 'shipped', 'delivered'];

    public const DONE = 'done';

    public const ACTION = 'action';

    public const PROGRESS = 'progress';

    public function __construct(private CrmQueries $crm, private AttentionQueries $attention) {}

    /**
     * @param  array{search?: ?string, client?: ?int, manager?: ?int, stage?: ?string, tone?: ?string}  $filters
     * @return Collection<int, object>
     */
    public function rows(User $viewer, array $filters = []): Collection
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $pis = ProformaInvoice::query()->current()->withAmounts()
            ->addSelect(['credited_amount' => DB::query()->selectRaw(NoteQueries::creditedSql('proforma_invoices'))])
            ->with('client:id,code,name,account_manager_id', 'client.accountManager:id,name')
            ->whereIn('status', ['issued', 'accepted', 'confirmed'])
            ->when(Visibility::ownClientsOnly($viewer), fn ($q) => $q->whereIn('client_id', Party::query()->select('id')->where('account_manager_id', $viewer->id)))
            ->when(! empty($filters['client']), fn ($q) => $q->where('client_id', (int) $filters['client']))
            ->when(! empty($filters['manager']), fn ($q) => $q->whereIn('client_id', Party::query()->select('id')->where('account_manager_id', (int) $filters['manager'])))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('pi_number', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('po_number', 'ilike', '%'.addcslashes($search, '%_\\').'%')
                ->orWhereIn('client_id', Party::query()->select('id')->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%'))))
            ->orderByDesc('id')
            ->get();
        if ($pis->isEmpty()) {
            return collect();
        }

        $numbers = $pis->pluck('pi_number')->all();
        $stages = $this->crm->stagesOfPis($pis->all());
        $cartons = $this->cartons($numbers);
        $arrival = $this->arrival($numbers);
        $late = $this->lateSteps($numbers);
        $unpaid = $this->attention->unpaidBooked(null, 100000)->pluck('pi_number')->flip();
        $today = Carbon::today()->toDateString();

        $rows = $pis->map(function (ProformaInvoice $pi) use ($stages, $cartons, $arrival, $late, $unpaid, $today) {
            [$stage, $since] = $stages[$pi->pi_number] ?? ['pi_sent', $pi->issued_at];
            $box = $cartons[$pi->pi_number] ?? null;
            $eta = $arrival[$pi->pi_number] ?? null;
            $lateSteps = (int) ($late[$pi->pi_number] ?? 0);
            $holds = [];
            if ($lateSteps > 0) {
                $holds[] = trans_choice('{1} One order step is late|[2,*] :count order steps are late', $lateSteps, ['count' => $lateSteps]);
            }
            if ($unpaid->has($pi->pi_number)) {
                $holds[] = __('Booked to ship, not paid in full');
            }
            if ($eta && $eta->eta < $today && ! $eta->arrived && $stage !== 'delivered') {
                $holds[] = __('Past its ETA');
            }
            $tone = $stage === 'delivered' ? self::DONE : ($holds !== [] ? self::ACTION : self::PROGRESS);

            return (object) [
                'pi' => $pi, 'pi_number' => $pi->pi_number, 'reference' => $pi->reference(), 'client' => $pi->client,
                'stage' => $stage, 'since' => $since ? Carbon::parse($since) : null, 'tone' => $tone, 'holds' => $holds,
                'ordered' => (int) ($box->ordered ?? 0), 'received' => (int) ($box->received ?? 0), 'loaded' => (int) ($box->loaded ?? 0),
                'eta' => $eta?->eta, 'currency' => $pi->currency, 'total' => (string) $pi->total_amount,
                'paid' => bcadd((string) $pi->paid_amount, (string) $pi->credited_amount, 4),
            ];
        });

        return $rows
            ->when(in_array($filters['stage'] ?? null, self::STAGES, true), fn ($r) => $r->where('stage', $filters['stage']))
            ->when(in_array($filters['tone'] ?? null, [self::DONE, self::ACTION, self::PROGRESS], true), fn ($r) => $r->where('tone', $filters['tone']))
            ->values();
    }

    /** Counts per stage of the rows, in the board's order, for the stage strip. */
    public function stageCounts(Collection $rows): array
    {
        return collect(self::STAGES)->mapWithKeys(fn ($s) => [$s => $rows->where('stage', $s)->count()])->all();
    }

    /** The stage's name from the client_stage list (what the pipeline shows). */
    public function stageLabel(string $stage): string
    {
        return Lookup::label('client_stage', $stage);
    }

    /**
     * Cartons per PI number: ordered on its current lines, received and loaded over every revision's
     * order contract lines not released.
     */
    private function cartons(array $numbers): Collection
    {
        $in = implode(',', array_fill(0, count($numbers), '?'));

        return collect(DB::select(<<<SQL
            SELECT p.pi_number,
                   (SELECT COALESCE(SUM(l.cartons), 0) FROM pi_lines l WHERE l.proforma_invoice_id = p.id) AS ordered,
                   (SELECT COALESCE(SUM(gr.cartons), 0) FROM goods_receipts gr
                      JOIN supplier_order_lines sol ON sol.id = gr.supplier_order_line_id AND sol.released_at IS NULL
                      JOIN pi_lines pl ON pl.id = sol.pi_line_id
                      JOIN proforma_invoices r ON r.id = pl.proforma_invoice_id
                     WHERE r.pi_number = p.pi_number) AS received,
                   (SELECT COALESCE(SUM(cl.cartons), 0) FROM container_loads cl
                      JOIN supplier_order_lines sol ON sol.id = cl.supplier_order_line_id
                      JOIN pi_lines pl ON pl.id = sol.pi_line_id
                      JOIN proforma_invoices r ON r.id = pl.proforma_invoice_id
                     WHERE r.pi_number = p.pi_number) AS loaded
            FROM proforma_invoices p
            WHERE p.is_current AND p.pi_number IN ({$in})
        SQL, $numbers))->keyBy('pi_number');
    }

    /** The latest ETA of the containers holding a PI's goods, and whether all of them have arrived. */
    private function arrival(array $numbers): Collection
    {
        $in = implode(',', array_fill(0, count($numbers), '?'));

        return collect(DB::select(<<<SQL
            SELECT x.pi_number, MAX(x.eta) AS eta, BOOL_AND(x.arrived) AS arrived
            FROM (
                SELECT DISTINCT r.pi_number, c.id, s.eta,
                       COALESCE((SELECT st.sort FROM container_events e JOIN lookups st ON st.list = 'container_status' AND st.code = e.status
                                  WHERE e.container_id = c.id ORDER BY e.id DESC LIMIT 1), 0)
                         >= COALESCE((SELECT sort FROM lookups WHERE list = 'container_status' AND code = 'arrived'), 2147483647) AS arrived
                FROM container_loads cl
                JOIN containers c ON c.id = cl.container_id
                JOIN shipments s ON s.id = c.shipment_id
                JOIN supplier_order_lines sol ON sol.id = cl.supplier_order_line_id
                JOIN pi_lines pl ON pl.id = sol.pi_line_id
                JOIN proforma_invoices r ON r.id = pl.proforma_invoice_id
                WHERE r.pi_number IN ({$in}) AND s.eta IS NOT NULL
            ) x
            GROUP BY x.pi_number
        SQL, $numbers))->keyBy('pi_number');
    }

    /** Late steps of the open order contracts holding a PI's lines, per PI number. */
    private function lateSteps(array $numbers): array
    {
        $late = $this->attention->steps(null, 100000)->where('late', true);
        if ($late->isEmpty()) {
            return [];
        }
        $orderPis = DB::table('supplier_order_lines as sol')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('proforma_invoices as r', 'r.id', '=', 'pl.proforma_invoice_id')
            ->whereNull('sol.released_at')
            ->whereIn('sol.supplier_order_id', $late->pluck('order_id')->unique()->all())
            ->whereIn('r.pi_number', $numbers)
            ->distinct()->get(['sol.supplier_order_id', 'r.pi_number'])
            ->groupBy('supplier_order_id');

        $out = [];
        foreach ($late as $step) {
            foreach ($orderPis->get($step->order_id, collect()) as $link) {
                $out[$link->pi_number] = ($out[$link->pi_number] ?? 0) + 1;
            }
        }

        return $out;
    }
}
