<?php

namespace App\Services\Finance;

use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\Payment;
use App\Models\User;
use App\Services\Accounting\Decimal;
use App\Services\Notices\NoticeService;
use App\Services\ProformaInvoices\PiAmounts;
use App\Services\SupplierOrders\SupplierDues;
use App\Support\Text;

/**
 * Tell a factory what MASDAR paid it (S7, spec §5.10 row 2.7): one notice per supplier and day,
 * written once the payments count (at once, or when approved while approval is on). A later
 * payment the same day replaces a notice not sent yet and lists the day's payments since the last
 * notice that was sent, each with what is still to pay on its order contract.
 */
final class SupplierPaymentNotices
{
    public function __construct(private PaymentQueries $payments, private SupplierDues $dues, private NoticeService $notices) {}

    public function tell(Party $supplier, string $on, User $by): ?PartyNotice
    {
        $prefix = 'supplier_paid:'.$supplier->id.':'.$on.':';
        $earlier = PartyNotice::query()->where('party_id', $supplier->id)->where('event', 'payment')
            ->where('dedupe_key', 'like', $prefix.'%')->get();
        $sentUpTo = (int) $earlier->whereNotNull('sent_at')->map(fn (PartyNotice $n) => (int) substr((string) $n->dedupe_key, strlen($prefix)))->max();

        $query = Payment::query()->where('kind', 'supplier_payment')->where('party_id', $supplier->id)
            ->whereDate('paid_on', $on)->whereNull('reverses_payment_id')->where('id', '>', $sentUpTo)
            ->whereNotExists(fn ($q) => $q->from('payments as r')->whereColumn('r.reverses_payment_id', 'payments.id'));
        $this->payments->whereEffective($query);
        $paid = $query->with('supplierOrder')->orderBy('id')->get();
        if ($paid->isEmpty()) {
            return null;
        }

        $earlier->filter(fn (PartyNotice $n) => $n->isOpen())->each(fn (PartyNotice $n) => $this->notices->cancel($n, $by));

        $parts = [Text::of('MASDAR paid you on :date:', ['date' => $on])];
        foreach ($paid as $payment) {
            $amount = PiAmounts::money((string) $payment->amount, $payment->currency);
            $reference = (string) ($payment->reference ?: $payment->number);
            if ($order = $payment->supplierOrder) {
                $left = Decimal::sub($this->dues->owedFor($order), $this->payments->paidToSupplierOrder($order));
                $parts[] = Decimal::isPositive($left)
                    ? Text::of('- Order contract :number: :amount (:reference); :left still to pay.', ['number' => $order->number, 'amount' => $amount, 'reference' => $reference, 'left' => PiAmounts::money($left, $order->currency)])
                    : Text::of('- Order contract :number: :amount (:reference); paid in full.', ['number' => $order->number, 'amount' => $amount, 'reference' => $reference]);
            } else {
                $parts[] = Text::of('- :amount (:reference).', ['amount' => $amount, 'reference' => $reference]);
            }
        }

        return $this->notices->notify($supplier, 'payment', Text::join($parts, "\n"), $paid->last(), $prefix.$paid->last()->id, $by);
    }
}
