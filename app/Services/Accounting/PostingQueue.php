<?php

namespace App\Services\Accounting;

use App\Models\ContainerFreightBill;
use App\Models\ExpenseClaim;
use App\Models\OperationExpense;
use App\Models\Payment;
use App\Models\PayrollRun;
use App\Models\ProformaInvoice;
use App\Models\ServiceInvoice;
use App\Models\SupplierOrder;
use App\Models\TradeNote;
use App\Services\Finance\PaymentQueries;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * What is waiting to be posted (the "To post" screen). Read-only: posting goes through
 * PostingService.
 */
class PostingQueue
{
    public function __construct(private Ledger $ledger) {}

    /** Effective payments (phase-1 contract) with no entry yet; originals before their reversals. */
    public function payments(): Collection
    {
        return $this->ledger->effectivePayments()
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.source_type', PostingService::SOURCE_PAYMENT)->whereColumn('e.source_id', 'payments.id'))
            ->with('moneyAccount', 'party', 'reverses')
            ->orderBy('paid_on')->orderBy('id')
            ->get();
    }

    /**
     * Outgoing payments not posted because they still wait for a manager's approval — the one rule
     * every screen counts by (B17): a payment withdrawn before approval, and its withdrawal row, wait
     * for nothing.
     */
    public function awaitingApproval(): int
    {
        return app(PaymentQueries::class)->whereAwaitingApproval(Payment::query())->count();
    }

    /** Confirmed, current PIs with no client_invoice yet — on this revision or, unreversed, on another. */
    public function invoices(): Collection
    {
        return ProformaInvoice::query()->current()->where('status', 'confirmed')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.source_type', PostingService::SOURCE_PI)->where('e.event', 'client_invoice')
                ->whereColumn('e.source_id', 'proforma_invoices.id'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->join('proforma_invoices as other', 'other.id', '=', 'e.source_id')
                ->where('e.source_type', PostingService::SOURCE_PI)->where('e.event', 'client_invoice')
                ->whereNull('e.reverses_entry_id')
                ->whereColumn('other.pi_number', 'proforma_invoices.pi_number')
                ->whereNotExists(fn (Builder $r) => $r->selectRaw('1')->from('journal_entries as r')->whereColumn('r.reverses_entry_id', 'e.id')))
            ->with('client')
            ->withSum('lines', 'amount')
            ->orderBy('confirmed_at')->orderBy('id')
            ->get();
    }

    /** Approved payroll runs with no payroll entry yet (spec §5.7). */
    public function payrolls(): Collection
    {
        return PayrollRun::query()->where('status', 'approved')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.source_type', PostingService::SOURCE_PAYROLL)->where('e.event', 'payroll')
                ->whereColumn('e.source_id', 'payroll_runs.id'))
            ->withSum('lines', 'gross')->withSum('lines', 'net')
            ->orderBy('period')->orderBy('id')
            ->get();
    }

    /** Supplier orders whose every line is fully received, not cancelled, with no supplier_bill yet. */
    public function bills(): Collection
    {
        return SupplierOrder::query()->where('status', '<>', 'cancelled')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('supplier_order_lines as l')->whereColumn('l.supplier_order_id', 'supplier_orders.id'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('supplier_order_lines as l')
                ->whereColumn('l.supplier_order_id', 'supplier_orders.id')
                ->whereRaw('l.cartons > (SELECT COALESCE(SUM(g.cartons), 0) FROM goods_receipts g WHERE g.supplier_order_line_id = l.id)'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.source_type', PostingService::SOURCE_SUPPLIER_ORDER)->where('e.event', 'supplier_bill')
                ->whereColumn('e.source_id', 'supplier_orders.id'))
            ->with('supplier')
            ->withSum('lines', 'amount')
            ->addSelect(['received_on' => fn (Builder $q) => $q->selectRaw('MAX(g.received_on)')->from('goods_receipts as g')
                ->join('supplier_order_lines as l', 'l.id', '=', 'g.supplier_order_line_id')
                ->whereColumn('l.supplier_order_id', 'supplier_orders.id')])
            ->orderBy('id')
            ->get();
    }

    /** Issued credit and debit notes with no entry yet (spec §5.8). */
    public function tradeNotes(): Collection
    {
        return TradeNote::query()->where('status', 'issued')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.source_type', PostingService::SOURCE_TRADE_NOTE)
                ->whereColumn('e.source_id', 'trade_notes.id'))
            ->with('party')
            ->withSum('lines', 'amount')
            ->orderBy('issued_on')->orderBy('id')
            ->get();
    }

    /** Approved expense claims with no entry yet (spec §5.8). */
    public function expenseClaims(): Collection
    {
        return ExpenseClaim::query()
            ->whereHas('latestDecision', fn ($q) => $q->where('decision', 'approved'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.source_type', PostingService::SOURCE_EXPENSE_CLAIM)->whereColumn('e.source_id', 'expense_claims.id'))
            ->with(['user', 'latestDecision'])->withSum('lines', 'amount')
            ->orderBy('id')->get();
    }

    /** Expenses a supplier paid at a receipt or a loading, not voided, with no entry yet (S7 2.6). */
    public function operationExpenses(): Collection
    {
        return OperationExpense::query()->where('paid_by', 'supplier')->whereNull('voided_at')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.source_type', PostingService::SOURCE_OPERATION_EXPENSE)->whereColumn('e.source_id', 'operation_expenses.id'))
            ->with(['supplier', 'supplierOrder'])
            ->orderBy('incurred_on')->orderBy('id')->get();
    }

    /** Containers' freight bills from their shipping agents, not voided, with no entry yet (S7 2.12). */
    public function freightBills(): Collection
    {
        return ContainerFreightBill::query()->whereNull('voided_at')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.source_type', PostingService::SOURCE_FREIGHT_BILL)->whereColumn('e.source_id', 'container_freight_bills.id'))
            ->with(['agent', 'container'])
            ->orderBy('bill_date')->orderBy('id')->get();
    }

    /** Issued service invoices with no entry yet (spec §5.8). */
    public function serviceInvoices(): Collection
    {
        return ServiceInvoice::query()->where('status', 'issued')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('journal_entries as e')
                ->where('e.source_type', PostingService::SOURCE_SERVICE_INVOICE)->whereColumn('e.source_id', 'service_invoices.id'))
            ->with('client')->withSum('lines', 'amount')
            ->orderBy('issued_on')->orderBy('id')->get();
    }

    /** S7 section 4: how many documents wait to be posted, over every list of the queue. */
    public function waitingCount(): int
    {
        return $this->payments()->count() + $this->invoices()->count() + $this->bills()->count() + $this->payrolls()->count()
            + $this->tradeNotes()->count() + $this->expenseClaims()->count() + $this->serviceInvoices()->count()
            + $this->operationExpenses()->count() + $this->freightBills()->count();
    }
}
