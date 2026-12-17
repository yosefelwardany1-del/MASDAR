<?php

namespace App\Services\SupplierOrders;

use App\Models\SupplierOrder;
use App\Services\Accounting\Decimal;
use App\Services\Claims\NoteQueries;
use App\Services\Finance\PaymentQueries;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What MASDAR owes its factories and when (S7, spec §5.10 row 2.7). Read-only.
 *
 * An order contract is owed its lines less its issued debit notes, plus the expenses its
 * supplier paid at receipt or loading. Goods fall due when they are received: each receipt's
 * value (its cartons at the line's price) is due its payment term (`payment_days`) after the
 * receipt, and an expense the supplier paid is due the same term after it was incurred. What
 * is paid (effective supplier payments) and credited by debit notes settles the oldest first,
 * so a deposit paid before production covers the first goods received.
 */
final class SupplierDues
{
    public function __construct(private PaymentQueries $payments, private NoteQueries $notes) {}

    /** Expenses the supplier paid for $orderId in $currency, not voided: owed to them. */
    public function expensesOwed(int $orderId, string $currency): string
    {
        return (string) DB::table('operation_expenses')
            ->where('supplier_order_id', $orderId)->where('paid_by', 'supplier')->whereNull('voided_at')
            ->where('currency', strtoupper($currency))
            ->selectRaw('COALESCE(SUM(amount), 0)::numeric(18,4) AS t')->value('t');
    }

    /** Everything $order owes its supplier in the order's currency: lines − debit notes + their expenses. */
    public function owedFor(SupplierOrder $order): string
    {
        $lines = (string) DB::table('supplier_order_lines')->where('supplier_order_id', $order->id)
            ->selectRaw('COALESCE(SUM(amount), 0)::numeric(18,4) AS t')->value('t');

        return Decimal::add(Decimal::sub($lines, $this->notes->debitedForOrder($order->id, $order->currency)), $this->expensesOwed($order->id, $order->currency));
    }

    /** Paid to the supplier and credited by debit notes, in the order's currency. */
    public function settled(SupplierOrder $order): string
    {
        return Decimal::add($this->payments->paidToSupplierOrder($order), $this->notes->debitedForOrder($order->id, $order->currency));
    }

    /**
     * What falls due on $order, oldest first, with what is left of each once the settled
     * amount is taken off the oldest.
     *
     * @return list<array{kind: string, on: string, due_on: string, amount: string, left: string, cartons?: string, line_id?: int, expense_id?: int}>
     */
    public function schedule(SupplierOrder $order, ?string $settled = null): array
    {
        $days = (int) ($order->payment_days ?? 0);
        $due = fn (string $on) => CarbonImmutable::parse($on)->addDays($days)->toDateString();
        $items = [];

        // Receipts with their corrections folded in, valued per line by cumulative cartons so a
        // line received in full is worth exactly its amount.
        $rows = DB::table('goods_receipts as g')->join('supplier_order_lines as l', 'l.id', '=', 'g.supplier_order_line_id')
            ->where('l.supplier_order_id', $order->id)
            ->orderBy('g.id')
            ->get(['g.id', 'g.corrects_receipt_id', 'g.received_on', 'g.cartons', 'l.id as line_id', 'l.cartons as line_cartons', 'l.amount as line_amount']);
        $receipts = [];
        foreach ($rows as $r) {
            $key = $r->corrects_receipt_id ?? $r->id;
            if (! isset($receipts[$key])) {
                $receipts[$key] = ['on' => substr((string) $r->received_on, 0, 10), 'cartons' => '0', 'line_id' => (int) $r->line_id,
                    'line_cartons' => (string) $r->line_cartons, 'line_amount' => (string) $r->line_amount];
            }
            if ($r->corrects_receipt_id === null) {
                $receipts[$key]['on'] = substr((string) $r->received_on, 0, 10);
            }
            $receipts[$key]['cartons'] = Decimal::add($receipts[$key]['cartons'], (string) $r->cartons);
        }
        $byLine = collect($receipts)->sortBy(fn ($r, $id) => $r['on'].'|'.str_pad((string) $id, 12, '0', STR_PAD_LEFT))->groupBy('line_id');
        foreach ($byLine as $lineReceipts) {
            $cumulative = '0';
            $valued = '0';
            foreach ($lineReceipts as $r) {
                if (! Decimal::isPositive($r['cartons']) || ! Decimal::isPositive($r['line_cartons'])) {
                    continue;
                }
                $cumulative = Decimal::add($cumulative, $r['cartons']);
                $upTo = Decimal::cmp($cumulative, $r['line_cartons']) >= 0 ? $r['line_amount']
                    : Decimal::round(bcdiv(bcmul($cumulative, $r['line_amount'], 8), $r['line_cartons'], 8), 2);
                $value = Decimal::sub($upTo, $valued);
                $valued = $upTo;
                if (Decimal::isPositive($value)) {
                    $items[] = ['kind' => 'receipt', 'on' => $r['on'], 'due_on' => $due($r['on']), 'amount' => $value, 'cartons' => $r['cartons'], 'line_id' => $r['line_id']];
                }
            }
        }

        $expenses = DB::table('operation_expenses')->where('supplier_order_id', $order->id)->where('paid_by', 'supplier')
            ->whereNull('voided_at')->where('currency', $order->currency)->orderBy('id')->get(['id', 'incurred_on', 'amount']);
        foreach ($expenses as $e) {
            $on = substr((string) $e->incurred_on, 0, 10);
            $items[] = ['kind' => 'expense', 'on' => $on, 'due_on' => $due($on), 'amount' => Decimal::normalize((string) $e->amount), 'expense_id' => (int) $e->id];
        }

        usort($items, fn ($a, $b) => [$a['due_on'], $a['on'], $a['kind']] <=> [$b['due_on'], $b['on'], $b['kind']]);

        $left = $settled ?? $this->settled($order);
        foreach ($items as &$item) {
            $taken = Decimal::cmp($left, $item['amount']) >= 0 ? $item['amount'] : (Decimal::isPositive($left) ? $left : '0');
            $item['left'] = Decimal::sub($item['amount'], $taken);
            $left = Decimal::sub($left, $taken);
        }
        unset($item);

        return $items;
    }

    /**
     * One row per order contract with something received and not paid in full: what is due by
     * $filters['by'] (default today) and what falls due later. Only rows with something due by
     * that date unless $filters['all'].
     *
     * @param  array{supplier_id?: int|null, currency?: string|null, by?: string|null, all?: bool}  $filters
     * @return Collection<int, object>
     */
    public function rows(array $filters = []): Collection
    {
        $by = filled($filters['by'] ?? null) ? CarbonImmutable::parse($filters['by'])->toDateString() : now()->toDateString();
        $today = now()->toDateString();

        $orders = SupplierOrder::query()->with('supplier')
            ->where('status', '<>', 'cancelled')
            ->when(filled($filters['supplier_id'] ?? null), fn ($q) => $q->where('supplier_id', (int) $filters['supplier_id']))
            ->when(filled($filters['currency'] ?? null), fn ($q) => $q->where('currency', strtoupper((string) $filters['currency'])))
            ->where(fn ($q) => $q
                ->whereExists(fn ($e) => $e->from('goods_receipts as g')->join('supplier_order_lines as l', 'l.id', '=', 'g.supplier_order_line_id')
                    ->whereColumn('l.supplier_order_id', 'supplier_orders.id'))
                ->orWhereExists(fn ($e) => $e->from('operation_expenses as x')->whereColumn('x.supplier_order_id', 'supplier_orders.id')
                    ->where('x.paid_by', 'supplier')->whereNull('x.voided_at')))
            ->orderBy('id')->get();

        $rows = collect();
        foreach ($orders as $order) {
            $settled = $this->settled($order);
            $items = collect($this->schedule($order, $settled));
            $outstanding = Decimal::sum($items->pluck('left'));
            if (! Decimal::isPositive($outstanding)) {
                continue;
            }
            $open = $items->filter(fn ($i) => Decimal::isPositive($i['left']));
            $dueBy = Decimal::sum($open->filter(fn ($i) => $i['due_on'] <= $by)->pluck('left'));
            if (! ($filters['all'] ?? false) && ! Decimal::isPositive($dueBy)) {
                continue;
            }
            $first = $open->first()['due_on'] ?? null;
            $rows->push((object) [
                'order' => $order,
                'supplier' => $order->supplier,
                'currency' => $order->currency,
                'received' => Decimal::sum($items->where('kind', 'receipt')->pluck('amount')),
                'expenses' => Decimal::sum($items->where('kind', 'expense')->pluck('amount')),
                'settled' => $settled,
                'outstanding' => $outstanding,
                'due' => $dueBy,
                'later' => Decimal::sub($outstanding, $dueBy),
                'first_due_on' => $first,
                'days_late' => $first !== null && $first < $today ? (int) CarbonImmutable::parse($first)->diffInDays(CarbonImmutable::parse($today)) : 0,
                'items' => $open->values(),
            ]);
        }

        return $rows->sortBy(fn ($r) => ($r->first_due_on ?? '9999-12-31').'|'.($r->supplier?->name ?? '').'|'.$r->order->number)->values();
    }

    /** How many order contracts have a payment due today or earlier (the home page and the morning summary). */
    public function dueCount(): int
    {
        return $this->rows()->count();
    }
}
