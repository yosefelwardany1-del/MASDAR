<?php

namespace App\Services\Reports;

use App\Models\BusinessSetting;
use App\Models\Payment;
use App\Models\User;
use App\Services\Compliance\CertificateQueries;
use App\Services\Dashboard\AttentionQueries;
use App\Services\Finance\PaymentQueries;
use App\Services\Orders\OrderBoard;
use App\Support\Access\Visibility;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * S7 section 6: what is out of line, in one report — order contracts with late steps, orders stuck
 * in a stage, containers past their ETA, SABER certificates expired or missing for goods on open
 * orders, expenses the office paid without their proof of payment, and suppliers whose balance in
 * the documents differs from their statement in the books. Each part only for those who may see
 * it (null when not). Read-only.
 */
class ExceptionsReport
{
    public function __construct(
        private AttentionQueries $attention,
        private OrderBoard $orders,
        private CertificateQueries $certificates,
        private PaymentQueries $payments,
    ) {}

    /** @return array<string, ?Collection> */
    public function for(User $user): array
    {
        $suppliers = Visibility::canSeeSupplierPrices($user);
        $own = Visibility::ownClientsOnly($user) ? $user->id : null;

        return [
            'late_orders' => $user->can('supplier_orders.view') ? $this->lateOrders($own) : null,
            'stuck_orders' => $user->can('proforma_invoices.view') ? $this->stuckOrders($user) : null,
            'late_containers' => $user->can('containers.view') ? $this->attention->containers($own, 1000)->where('late', true)->values() : null,
            'certificates' => $user->can('products.view') ? $this->certificateGaps() : null,
            'expenses' => $suppliers && $user->can('payments.view') ? $this->expensesWithoutProof() : null,
            'supplier_balances' => $suppliers && $user->can('accounting.view') ? $this->supplierBalances() : null,
        ];
    }

    /** Open order contracts with a late step: how many and since when. */
    public function lateOrders(?int $accountManagerId = null): Collection
    {
        $late = $this->attention->steps(null, 100000)->where('late', true);
        if ($accountManagerId !== null) {
            $mine = DB::table('supplier_order_lines as sol')->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
                ->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')->join('parties as c', 'c.id', '=', 'pi.client_id')
                ->where('c.account_manager_id', $accountManagerId)->distinct()->pluck('sol.supplier_order_id')->flip();
            $late = $late->filter(fn ($s) => $mine->has($s->order_id));
        }

        return $late->groupBy('order_id')->map(fn (Collection $steps) => (object) [
            'order_id' => $steps->first()->order_id, 'order_number' => $steps->first()->order_number,
            'steps' => $steps->count(), 'since' => $steps->min('due_on'), 'first_step' => $steps->sortBy('due_on')->first()->step_label,
        ])->sortBy('since')->values();
    }

    /**
     * Orders that have not moved for longer than the stuck days of Lists & options: a PI issued or
     * accepted and not confirmed, or confirmed with nothing ordered from a factory.
     */
    public function stuckOrders(User $user): Collection
    {
        $limit = Carbon::today()->subDays(BusinessSetting::current()->stuck_days);

        return $this->orders->rows($user)
            ->filter(fn ($r) => in_array($r->stage, ['pi_sent', 'confirmed'], true) && $r->since !== null && $r->since->lt($limit))
            ->sortBy(fn ($r) => $r->since->getTimestamp())->values();
    }

    /**
     * Items on open orders (a current PI not cancelled, not all loaded) that need a PC and have none
     * valid for the factory making them, and certificates already expired.
     */
    public function certificateGaps(): Collection
    {
        $lines = DB::table('supplier_order_lines as sol')
            ->join('supplier_orders as so', 'so.id', '=', 'sol.supplier_order_id')
            ->join('pi_lines as pl', 'pl.id', '=', 'sol.pi_line_id')
            ->join('products as pr', 'pr.id', '=', 'pl.product_id')
            ->where('so.status', 'open')->whereNull('sol.released_at')->where('pl.needs_pc', true)
            ->whereRaw('sol.cartons > (SELECT COALESCE(SUM(cl.cartons), 0) FROM container_loads cl WHERE cl.supplier_order_line_id = sol.id)')
            ->distinct()->get(['pr.id as product_id', 'pr.code', 'pr.name', 'so.supplier_id', 'so.number as order_number']);

        $gaps = collect();
        foreach ($lines->groupBy(fn ($l) => $l->product_id.':'.$l->supplier_id) as $group) {
            $line = $group->first();
            ['state' => $state, 'certificate' => $certificate] = $this->certificates->stateFor((int) $line->product_id, (int) $line->supplier_id);
            if (in_array($state, [CertificateQueries::MISSING, CertificateQueries::EXPIRED], true)) {
                $gaps->push((object) [
                    'product_id' => (int) $line->product_id, 'item' => trim($line->code.' '.$line->name), 'state' => $state,
                    'number' => $certificate?->number, 'expires_on' => $certificate?->expires_on?->toDateString(),
                    'orders' => $group->pluck('order_number')->unique()->values()->all(),
                ]);
            }
        }

        return $gaps->sortBy('item')->values();
    }

    /** Expenses at receipt or loading the office paid whose payment has no proof attached. */
    public function expensesWithoutProof(): Collection
    {
        $morph = (new Payment)->getMorphClass();

        return collect(DB::select(<<<'SQL'
            SELECT e.id, e.stage, e.kind, e.incurred_on, e.amount, e.currency, e.payment_id, e.supplier_order_id, e.container_id,
                   p.number AS payment_number, so.number AS order_number, c.container_no
            FROM operation_expenses e
            JOIN payments p ON p.id = e.payment_id
            LEFT JOIN supplier_orders so ON so.id = e.supplier_order_id
            LEFT JOIN containers c ON c.id = e.container_id
            WHERE e.paid_by = 'office' AND e.voided_at IS NULL
              AND NOT EXISTS (SELECT 1 FROM attachments a WHERE a.attachable_type = ? AND a.attachable_id = e.payment_id)
            ORDER BY e.incurred_on, e.id
        SQL, [$morph]));
    }

    /**
     * Per supplier and currency, the balance the documents give against the supplier's statement in
     * the books (opening balances aside): bills of order contracts fully received and the expenses the
     * supplier paid, less debit notes and the supplier payments that count. A difference means
     * something waits to be posted, or was posted otherwise than the documents say.
     */
    public function supplierBalances(): Collection
    {
        $documents = collect(DB::select(<<<'SQL'
            SELECT supplier_id, currency, SUM(amount) AS balance FROM (
                SELECT so.supplier_id, so.currency, SUM(sol.amount) AS amount
                FROM supplier_orders so JOIN supplier_order_lines sol ON sol.supplier_order_id = so.id
                WHERE so.status <> 'cancelled'
                  AND NOT EXISTS (SELECT 1 FROM supplier_order_lines l WHERE l.supplier_order_id = so.id
                        AND l.cartons > (SELECT COALESCE(SUM(g.cartons), 0) FROM goods_receipts g WHERE g.supplier_order_line_id = l.id))
                GROUP BY so.supplier_id, so.currency
                UNION ALL
                SELECT e.supplier_id, e.currency, SUM(e.amount)
                FROM operation_expenses e
                WHERE e.paid_by = 'supplier' AND e.voided_at IS NULL AND e.supplier_id IS NOT NULL
                GROUP BY e.supplier_id, e.currency
                UNION ALL
                SELECT so.supplier_id, n.currency, -SUM(l.amount)
                FROM trade_notes n JOIN trade_note_lines l ON l.trade_note_id = n.id JOIN supplier_orders so ON so.id = n.supplier_order_id
                WHERE n.kind = 'debit' AND n.status = 'issued'
                GROUP BY so.supplier_id, n.currency
            ) d GROUP BY supplier_id, currency
        SQL));
        $paid = DB::table('payments')->where('kind', 'supplier_payment')->whereNotNull('party_id');
        $this->payments->whereEffective($paid);
        $payments = $paid->groupBy('party_id', 'currency')->get(['party_id as supplier_id', 'currency', DB::raw('SUM(signed_amount) AS balance')]);

        $books = collect(DB::select(<<<'SQL'
            SELECT l.party_id AS supplier_id, l.currency,
                   SUM(CASE WHEN l.credit > 0 THEN l.amount_currency ELSE -l.amount_currency END) AS balance
            FROM journal_lines l
            JOIN journal_entries e ON e.id = l.journal_entry_id
            JOIN parties p ON p.id = l.party_id AND p.is_supplier
            WHERE e.status = 'posted' AND e.event IS DISTINCT FROM 'opening_balance'
            GROUP BY l.party_id, l.currency
        SQL));

        $sum = [];
        foreach ($documents as $row) {
            $key = $row->supplier_id.'|'.$row->currency;
            $sum[$key]['documents'] = bcadd($sum[$key]['documents'] ?? '0', (string) $row->balance, 4);
        }
        foreach ($payments as $row) {
            // Money out is negative: it lowers what is owed.
            $key = $row->supplier_id.'|'.$row->currency;
            $sum[$key]['documents'] = bcadd($sum[$key]['documents'] ?? '0', (string) $row->balance, 4);
        }
        foreach ($books as $row) {
            $key = $row->supplier_id.'|'.$row->currency;
            $sum[$key]['books'] = bcadd($sum[$key]['books'] ?? '0', (string) $row->balance, 4);
        }

        $names = DB::table('parties')->whereIn('id', collect(array_keys($sum))->map(fn ($k) => (int) explode('|', $k)[0])->unique()->all())->pluck('name', 'id');
        $out = collect();
        foreach ($sum as $key => $values) {
            [$supplierId, $currency] = explode('|', $key);
            $documentsBalance = bcadd($values['documents'] ?? '0', '0', 4);
            $booksBalance = bcadd($values['books'] ?? '0', '0', 4);
            $difference = bcsub($documentsBalance, $booksBalance, 4);
            if (bccomp(ltrim($difference, '-'), '0.01', 4) >= 0) {
                $out->push((object) ['supplier_id' => (int) $supplierId, 'supplier' => $names[(int) $supplierId] ?? '#'.$supplierId, 'currency' => $currency,
                    'documents' => $documentsBalance, 'books' => $booksBalance, 'difference' => $difference]);
            }
        }

        return $out->sortBy('supplier')->values();
    }
}
