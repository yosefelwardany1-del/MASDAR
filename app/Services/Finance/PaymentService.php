<?php

namespace App\Services\Finance;

use App\Models\Account;
use App\Models\BusinessSetting;
use App\Models\Container;
use App\Models\ExpenseClaim;
use App\Models\MoneyAccount;
use App\Models\OrderStepDefinition;
use App\Models\Party;
use App\Models\Payment;
use App\Models\PaymentApproval;
use App\Models\PayrollRun;
use App\Models\ProformaInvoice;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Services\Accounting\Decimal;
use App\Services\Accounting\OpenPeriods;
use App\Services\Attachments\AttachmentService;
use App\Services\Claims\NoteQueries;
use App\Services\Numbering\NumberingService;
use App\Services\SupplierOrders\OrderStepService;
use App\Services\SupplierOrders\SupplierDues;
use App\Support\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of payments and payment_approvals (spec §3.5). Payments are append-only
 * (I2): a correction is a reversal row repeating the payment, never an edit. A payment is in
 * its money account's currency and carries the rate to the book currency it was made at (I7).
 * book_amount, signed_amount and signed_book_amount are generated: never written here.
 */
class PaymentService
{
    /** Which party kind each kind of payment is with (Party flag), when it needs one. */
    private const PARTY_KIND = ['client_receipt' => 'is_client', 'supplier_payment' => 'is_supplier', 'shipping_payment' => 'is_shipping'];

    /** Kinds that need a counter account: the account the money comes from or goes to. */
    private const NEEDS_COUNTER_ACCOUNT = ['expense', 'other_in', 'other_out'];

    /** Which kinds may link which document. */
    private const LINKS = [
        'proforma_invoice_id' => ['client_receipt', 'expense'],
        'supplier_order_id' => ['supplier_payment', 'expense'],
        'container_id' => ['shipping_payment', 'expense'],
        'payroll_run_id' => ['salary_payment'],
        'expense_claim_id' => ['claim_payment'],
    ];

    public function __construct(
        private NumberingService $numbers,
        private FxRateService $rates,
        private AttachmentService $attachments,
    ) {}

    /**
     * Record one payment of a kind in PaymentQueries::RECORDABLE_KINDS.
     *
     * @param  array<string, mixed>  $data  kind, paid_on, money_account_id, amount, rate (optional), party_id,
     *                                      proforma_invoice_id, supplier_order_id, container_id, counter_account_id, reference, note
     * @param  list<UploadedFile>  $evidence  bank slips or screenshots
     * @param  bool  $tellSupplier  false when the caller tells the supplier once for several payments
     */
    public function record(array $data, User $by, array $evidence = [], bool $tellSupplier = true): Payment
    {
        $kind = (string) ($data['kind'] ?? '');
        if (! in_array($kind, PaymentQueries::RECORDABLE_KINDS, true)) {
            throw ValidationException::withMessages(['kind' => __('Choose what the payment is.')]);
        }
        $paidOn = $this->date($data['paid_on'] ?? null, 'paid_on');
        OpenPeriods::assert($paidOn->toDateString(), 'paid_on');
        $account = $this->activeAccount($data['money_account_id'] ?? null, 'money_account_id');
        $amount = $this->amount($data['amount'] ?? null, 'amount');
        $rate = $this->rate($account->currency, $paidOn, $data['rate'] ?? null, 'rate');
        $links = $this->links($kind, $data);

        return DB::transaction(function () use ($kind, $paidOn, $account, $amount, $rate, $links, $data, $by, $evidence, $tellSupplier) {
            $this->holdAccounts($account);
            $this->assertNotOverpaid($kind, $links, $account, $amount);
            if (! in_array($kind, Payment::KINDS_IN, true)) {
                $this->assertCovers($account, $amount);
            }
            $payment = Payment::create([
                'number' => $this->numbers->next('payment', $paidOn),
                'paid_on' => $paidOn->toDateString(),
                'kind' => $kind,
                'direction' => in_array($kind, Payment::KINDS_IN, true) ? 'in' : 'out',
                'money_account_id' => $account->id,
                'currency' => $account->currency,
                'amount' => $amount,
                'rate' => $rate,
                'reference' => $this->text($data['reference'] ?? null, 120),
                'note' => $this->text($data['note'] ?? null),
                'user_id' => $by->id,
            ] + $links);
            AuditTrail::record('created', $payment, [], $this->audited($payment));
            $this->storeEvidence($payment, $evidence, $by);
            $this->syncStepsForPayment($payment, $by);
            if ($tellSupplier) {
                $this->tellSupplier($payment, $by);
            }

            return $payment;
        });
    }

    /**
     * Pay several order contracts at once (S7, spec §5.10 row 2.7): one supplier payment per order
     * from one money account, on one date, with one reference and proof, all or none. Each order
     * is in the account's currency and is paid no more than it still owes. Each supplier is told
     * once, when the payments count.
     *
     * @param  array<string, mixed>  $data  paid_on, money_account_id, reference, note, rate
     * @param  array<int|string, string>  $amounts  supplier_order_id => amount
     * @param  list<UploadedFile>  $evidence  attached to every payment
     * @return list<Payment>
     */
    public function payOrders(array $data, array $amounts, User $by, array $evidence = []): array
    {
        $amounts = array_filter($amounts, fn ($a) => trim((string) $a) !== '');
        if ($amounts === []) {
            throw ValidationException::withMessages(['orders' => __('Choose the order contracts to pay, each with its amount.')]);
        }
        $account = $this->activeAccount($data['money_account_id'] ?? null, 'money_account_id');
        $orders = SupplierOrder::query()->whereIn('id', array_map('intval', array_keys($amounts)))->get()->keyBy('id');
        $errors = [];
        foreach ($amounts as $id => $amount) {
            $order = $orders->get((int) $id);
            $field = 'amounts.'.(int) $id;
            if (! $order || $order->status === 'cancelled') {
                $errors[$field] = __('That order contract cannot be paid.');
            } elseif ($order->currency !== $account->currency) {
                $errors[$field] = __('Order contract :number is in :currency: pay it from an account in :currency.', ['number' => $order->number, 'currency' => $order->currency]);
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return DB::transaction(function () use ($data, $amounts, $orders, $by, $evidence) {
            $paid = [];
            foreach ($amounts as $id => $amount) {
                $order = $orders->get((int) $id);
                try {
                    $paid[] = $this->record([
                        'kind' => 'supplier_payment',
                        'paid_on' => $data['paid_on'] ?? null,
                        'money_account_id' => $data['money_account_id'] ?? null,
                        'amount' => $amount,
                        'rate' => $data['rate'] ?? null,
                        'party_id' => $order->supplier_id,
                        'supplier_order_id' => $order->id,
                        'reference' => $data['reference'] ?? null,
                        'note' => $data['note'] ?? null,
                    ], $by, $evidence, tellSupplier: false);
                } catch (ValidationException $e) {
                    $messages = [];
                    foreach ($e->errors() as $key => $list) {
                        $target = in_array($key, ['amount', 'supplier_order_id', 'party_id'], true) ? 'amounts.'.$order->id : $key;
                        $messages[$target] = $target === $key ? $list : array_map(fn ($m) => __('Order contract :number: :message', ['number' => $order->number, 'message' => $m]), $list);
                    }
                    throw ValidationException::withMessages($messages);
                }
            }
            $told = [];
            foreach ($paid as $payment) {
                if (! isset($told[$payment->party_id])) {
                    $told[$payment->party_id] = true;
                    $this->tellSupplier($payment, $by);
                }
            }

            return $paid;
        });
    }

    /** A supplier payment that counts tells its supplier (one notice per supplier and day). */
    private function tellSupplier(Payment $payment, User $by): void
    {
        if ($payment->kind !== 'supplier_payment' || $payment->reverses_payment_id !== null || $payment->party_id === null
            || ! app(PaymentQueries::class)->isEffective($payment)) {
            return;
        }
        $supplier = Party::query()->find($payment->party_id);
        if ($supplier) {
            app(SupplierPaymentNotices::class)->tell($supplier, CarbonImmutable::parse($payment->paid_on)->toDateString(), $by);
        }
    }

    /**
     * Move money between two of MASDAR's own accounts: a transfer_out row from one and a
     * transfer_in row to the other, under one transfer_group. Between currencies the amounts
     * differ (an exchange), each with its own rate; in one currency they are equal (a fee is
     * an expense of its own).
     *
     * @param  array<string, mixed>  $data  from_account_id, to_account_id, paid_on, amount, rate, in_paid_on, in_amount, in_rate, reference, note
     * @param  list<UploadedFile>  $evidence  attached to the outgoing row
     * @return array{out: Payment, in: Payment}
     */
    public function transfer(array $data, User $by, array $evidence = []): array
    {
        $from = $this->activeAccount($data['from_account_id'] ?? null, 'from_account_id');
        $to = $this->activeAccount($data['to_account_id'] ?? null, 'to_account_id');
        if ($from->id === $to->id) {
            throw ValidationException::withMessages(['to_account_id' => __('Choose two different accounts.')]);
        }
        $paidOn = $this->date($data['paid_on'] ?? null, 'paid_on');
        $arrivedOn = filled($data['in_paid_on'] ?? null) ? $this->date($data['in_paid_on'], 'in_paid_on') : $paidOn;
        if ($arrivedOn->lt($paidOn)) {
            throw ValidationException::withMessages(['in_paid_on' => __('The money cannot arrive before it leaves.')]);
        }
        OpenPeriods::assert($paidOn->toDateString(), 'paid_on');
        OpenPeriods::assert($arrivedOn->toDateString(), 'in_paid_on');
        $outAmount = $this->amount($data['amount'] ?? null, 'amount');
        if ($from->currency === $to->currency) {
            $inAmount = filled($data['in_amount'] ?? null) ? $this->amount($data['in_amount'], 'in_amount') : $outAmount;
            if (bccomp($inAmount, $outAmount, 4) !== 0) {
                throw ValidationException::withMessages(['in_amount' => __('Both accounts are in :currency, so the same amount arrives as leaves. Record a transfer fee as an expense.', ['currency' => $from->currency])]);
            }
        } else {
            $inAmount = $this->amount($data['in_amount'] ?? null, 'in_amount');
        }
        $outRate = $this->rate($from->currency, $paidOn, $data['rate'] ?? null, 'rate');
        $inRate = $this->rate($to->currency, $arrivedOn, $data['in_rate'] ?? null, 'in_rate');

        return DB::transaction(function () use ($from, $to, $paidOn, $arrivedOn, $outAmount, $inAmount, $outRate, $inRate, $data, $by, $evidence) {
            $this->holdAccounts($from, $to);
            $this->assertCovers($from, $outAmount, 'amount');
            $common = [
                'transfer_group' => (string) Str::uuid(),
                'reference' => $this->text($data['reference'] ?? null, 120),
                'note' => $this->text($data['note'] ?? null),
                'user_id' => $by->id,
            ];
            $out = Payment::create($common + [
                'number' => $this->numbers->next('payment', $paidOn),
                'paid_on' => $paidOn->toDateString(), 'kind' => 'transfer_out', 'direction' => 'out',
                'money_account_id' => $from->id, 'currency' => $from->currency, 'amount' => $outAmount, 'rate' => $outRate,
            ]);
            $in = Payment::create($common + [
                'number' => $this->numbers->next('payment', $arrivedOn),
                'paid_on' => $arrivedOn->toDateString(), 'kind' => 'transfer_in', 'direction' => 'in',
                'money_account_id' => $to->id, 'currency' => $to->currency, 'amount' => $inAmount, 'rate' => $inRate,
            ]);
            AuditTrail::record('created', $out, [], $this->audited($out));
            AuditTrail::record('created', $in, [], $this->audited($in));
            $this->storeEvidence($out, $evidence, $by);

            return ['out' => $out, 'in' => $in];
        });
    }

    /**
     * A manager's approval of an outgoing payment (spec §6): one row, once. Transfers are
     * approved on their outgoing row. A payment already reversed is not approved; the reversal
     * of money out is approved like any payment out, once the payment it reverses is approved
     * (until then neither counts, so they cannot count apart).
     */
    public function approve(Payment $payment, User $by, ?string $note = null): PaymentApproval
    {
        if (! $by->can('payments.approve')) {
            throw new AuthorizationException(__('Only a manager approves payments.'));
        }

        return DB::transaction(function () use ($payment, $by, $note) {
            $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            $refuse = match (true) {
                $payment->direction !== 'out' => __('Only outgoing payments are approved.'),
                $payment->reversal()->exists() => __('This payment has been reversed.'),
                $payment->reverses_payment_id !== null && ! PaymentApproval::query()->where('payment_id', $payment->reverses_payment_id)->exists() => __('The payment this reverses was never approved, so neither of them counts and there is nothing to approve.'),
                $payment->approval()->exists() => __('This payment is already approved.'),
                // B16: as with expense claims, nobody approves their own.
                BusinessSetting::current()->payments_approved_by_another && (int) $payment->user_id === (int) $by->id => __('You recorded this payment, so another manager approves it.'),
                default => null,
            };
            if ($refuse) {
                throw ValidationException::withMessages(['payment' => $refuse]);
            }
            // The balance may have changed since it was recorded: it still has to be there (B06).
            $account = MoneyAccount::query()->whereKey($payment->money_account_id)->lockForUpdate()->firstOrFail();
            if ($payment->reverses_payment_id === null) {
                $this->assertCovers($account, '0', 'payment');
            }

            $approval = PaymentApproval::create([
                'payment_id' => $payment->id,
                'approved_by' => $by->id,
                'note' => $this->text($note),
            ]);
            AuditTrail::record('approved', $payment, [], ['number' => $payment->number, 'approval_id' => $approval->id, 'note' => $approval->note]);
            $this->syncStepsForPayment($payment->fresh(), $by);
            $this->tellSupplier($payment->fresh(), $by);

            return $approval;
        });
    }

    /**
     * Correct a payment by a reversal row that repeats it (same kind, direction, account,
     * amount, rate and links) with reverses_payment_id, today, the reason in its note. A
     * transfer is reversed as a whole: both rows. A reversal is never reversed.
     *
     * @return list<Payment> the reversal rows
     */
    public function reverse(Payment $payment, User $by, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Say why the payment is reversed.')]);
        }

        return DB::transaction(function () use ($payment, $by, $reason) {
            if ($payment->reverses_payment_id !== null) {
                throw ValidationException::withMessages(['reason' => __('A reversal cannot be reversed. Record the payment again instead.')]);
            }
            // Lock every row reversed together, in id order, so two people never interleave.
            $legs = Payment::query()
                ->when($payment->transfer_group,
                    fn ($q, $group) => $q->where('transfer_group', $group)->whereNull('reverses_payment_id'),
                    fn ($q) => $q->whereKey($payment->id))
                ->orderBy('id')->lockForUpdate()->get();
            if (Payment::query()->whereIn('reverses_payment_id', $legs->pluck('id'))->exists()) {
                throw ValidationException::withMessages(['reason' => __('This payment has already been reversed.')]);
            }

            // Reversing money in takes it out again: it must still be there (B06).
            $held = MoneyAccount::query()->whereKey($legs->pluck('money_account_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            foreach ($legs->where('direction', 'in') as $leg) {
                $this->assertCovers($held[$leg->money_account_id], (string) $leg->amount, 'reason');
            }

            $today = CarbonImmutable::now();
            OpenPeriods::assert($today->toDateString(), 'reason');
            $reversals = [];
            foreach ($legs as $leg) {
                $reversal = Payment::create([
                    'number' => $this->numbers->next('payment', $today),
                    'paid_on' => $today->toDateString(),
                    'reverses_payment_id' => $leg->id,
                    'note' => $reason,
                    'user_id' => $by->id,
                ] + $leg->only([
                    'kind', 'direction', 'money_account_id', 'currency', 'amount', 'rate', 'party_id', 'proforma_invoice_id',
                    'supplier_order_id', 'container_id', 'payroll_run_id', 'counter_account_id', 'transfer_group', 'reference',
                ]));
                AuditTrail::record('created', $reversal, [], $this->audited($reversal));
                AuditTrail::record('reversed', $leg, [], ['number' => $leg->number, 'reversal' => $reversal->number, 'reason' => $reason]);
                $this->syncStepsForPayment($reversal, $by);
                $reversals[] = $reversal;
            }

            return $reversals;
        });
    }

    /**
     * A supplier payment moves its order's payment steps (spec S2: "Deposit", "Money transfer
     * to factory" — every active step of kind `payment`, in board order). Once some of the
     * order is paid, the first is done; once all of it is paid, every one is. A reversal that
     * takes the paid figure back down reopens what no longer holds. Only payments that count
     * (PaymentQueries::isEffective) move a step: one awaiting approval moves it when approved.
     * A manager turns this off by giving those steps another kind on Lists & options.
     */
    private function syncStepsForPayment(Payment $payment, User $by): void
    {
        if ($payment->kind !== 'supplier_payment' || $payment->supplier_order_id === null) {
            return;
        }
        $order = SupplierOrder::query()->find($payment->supplier_order_id);
        if (! $order) {
            return;
        }
        $queries = app(PaymentQueries::class);
        // Link the step to this payment only when it is the money that just started to count.
        $paymentId = $payment->reverses_payment_id === null && $queries->isEffective($payment) ? $payment->id : null;

        $this->syncOrderPaymentSteps($order, $by, $payment->reverses_payment_id !== null, 'Payment '.$payment->number, $paymentId, $payment->paid_on?->toDateString());
    }

    /**
     * Bring $order's payment steps in line with what is paid against what is due: the order's
     * total less its issued debit notes (spec §5.8), plus the expenses its supplier paid (S7). $reopen lets a step that no longer holds
     * go back (a reversal, a voided debit note); otherwise a step only moves forward.
     */
    public function syncOrderPaymentSteps(SupplierOrder $order, User $by, bool $reopen = false, string $note = '', ?int $paymentId = null, ?string $on = null): void
    {
        $codes = OrderStepDefinition::query()->where('active', true)->where('kind', 'payment')->ordered()->pluck('code')->all();
        if ($codes === []) {
            return;
        }

        $paid = app(PaymentQueries::class)->paidToSupplierOrder($order);
        $due = app(SupplierDues::class)->owedFor($order);
        $steps = app(OrderStepService::class);

        $paidSome = bccomp($paid, '0', 4) > 0;
        $paidAll = $paidSome && bccomp($paid, $due, 4) >= 0;
        foreach ($codes as $i => $code) {
            $isFirst = $i === 0;
            $shouldBeDone = $paidAll || ($isFirst && $paidSome);
            if ($shouldBeDone) {
                $steps->recordAutomatic($order, $code, $by, $note, $paymentId, $on);
            } elseif ($reopen) {
                // Only a reversal or a voided debit note takes a step back; a step a person marked done stays done.
                $steps->reopenAutomatic($order, $code, $by, $note);
            }
        }
    }

    /** @return array<string, int|null> the document links $kind may carry, checked */
    private function links(string $kind, array $data): array
    {
        $id = fn (string $key) => filled($data[$key] ?? null) ? (int) $data[$key] : null;
        $links = [
            'party_id' => $id('party_id'),
            'proforma_invoice_id' => $id('proforma_invoice_id'),
            'supplier_order_id' => $id('supplier_order_id'),
            'container_id' => $id('container_id'),
            'payroll_run_id' => $id('payroll_run_id'),
            'expense_claim_id' => $id('expense_claim_id'),
            'counter_account_id' => in_array($kind, self::NEEDS_COUNTER_ACCOUNT, true) ? $id('counter_account_id') : null,
        ];
        $errors = [];

        foreach (self::LINKS as $key => $kinds) {
            if ($links[$key] !== null && ! in_array($kind, $kinds, true)) {
                $errors[$key] = __('This kind of payment is not linked to that document.');
            }
        }

        $party = $links['party_id'] !== null ? Party::query()->find($links['party_id']) : null;
        if ($links['party_id'] !== null && ! $party) {
            $errors['party_id'] = __('That party does not exist.');
        }
        if ($flag = self::PARTY_KIND[$kind] ?? null) {
            $message = match ($kind) {
                'client_receipt' => __('Choose the client who paid.'),
                'supplier_payment' => __('Choose the supplier paid.'),
                default => __('Choose the shipping agent paid.'),
            };
            if (! $party || ! $party->{$flag}) {
                $errors['party_id'] = $message;
            }
        }

        if ($links['proforma_invoice_id'] !== null && ! isset($errors['proforma_invoice_id'])) {
            $pi = ProformaInvoice::query()->find($links['proforma_invoice_id']);
            // A receipt is from the PI's client; an expense may be a cost of any PI (spec §5.8, profit).
            if (! $pi || ($kind === 'client_receipt' && (! $party || $pi->client_id !== $party->id))) {
                $errors['proforma_invoice_id'] = __('Choose a PI of this client.');
            }
        }
        if ($links['supplier_order_id'] !== null && ! isset($errors['supplier_order_id'])) {
            $order = SupplierOrder::query()->find($links['supplier_order_id']);
            if (! $order || ($kind === 'supplier_payment' && (! $party || $order->supplier_id !== $party->id))) {
                $errors['supplier_order_id'] = __('Choose an order of this supplier.');
            }
        }
        if ($links['container_id'] !== null && ! isset($errors['container_id']) && ! Container::query()->whereKey($links['container_id'])->exists()) {
            $errors['container_id'] = __('That container does not exist.');
        }

        // Salaries are paid against an approved payroll run, from an account in its currency (spec §5.7).
        if ($kind === 'salary_payment' && ! isset($errors['payroll_run_id'])) {
            $run = $links['payroll_run_id'] !== null ? PayrollRun::query()->find($links['payroll_run_id']) : null;
            $account = MoneyAccount::query()->find($data['money_account_id'] ?? null);
            if (! $run || $run->status !== 'approved') {
                $errors['payroll_run_id'] = __('Choose the approved payroll run the salaries are paid for.');
            } elseif ($account && $account->currency !== $run->currency) {
                $errors['money_account_id'] = __('Payroll run :number is in :currency: pay it from an account in :currency.', ['number' => $run->number, 'currency' => $run->currency]);
            }
        }

        // An expense claim is paid back once approved, from an account in its currency (spec §5.8).
        if ($kind === 'claim_payment' && ! isset($errors['expense_claim_id'])) {
            $claim = $links['expense_claim_id'] !== null ? ExpenseClaim::query()->with('latestDecision')->find($links['expense_claim_id']) : null;
            $account = MoneyAccount::query()->find($data['money_account_id'] ?? null);
            if (! $claim || $claim->status() !== 'approved') {
                $errors['expense_claim_id'] = __('Choose the approved expense claim paid back.');
            } elseif ($account && $account->currency !== $claim->currency) {
                $errors['money_account_id'] = __('Claim :number is in :currency: pay it from an account in :currency.', ['number' => $claim->number, 'currency' => $claim->currency]);
            }
        }

        if (in_array($kind, self::NEEDS_COUNTER_ACCOUNT, true)) {
            $counter = $links['counter_account_id'] !== null ? Account::query()->find($links['counter_account_id']) : null;
            if (! $counter || ! $counter->is_postable || ! $counter->active) {
                $errors['counter_account_id'] = __('Choose the account the money is for: an active account that can be posted to (not a heading).');
            } elseif (MoneyAccount::query()->where('ledger_account_id', $counter->id)->exists()) {
                // B29: a money account's own ledger account would debit and credit the same account.
                $errors['counter_account_id'] = __('Account :account is the ledger account of a money account. Choose the account the money is for; to move money between your own accounts, record a transfer.', ['account' => $counter->label()]);
            } elseif (! in_array($counter->type, $types = BusinessSetting::current()->counterAccountTypes($kind), true)) {
                $errors['counter_account_id'] = __('A payment of kind “:kind” takes an account of type :types. :account is of type :type.', [
                    'account' => $counter->label(), 'type' => $counter->typeLabel(), 'kind' => Payment::kindLabel($kind),
                    'types' => implode(', ', array_map(fn (string $t) => Account::typeLabels()[$t], $types)),
                ]);
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $links;
    }

    /**
     * B05: a payment against a document never pays more than is left on it. Left = what it asks
     * (a PI's current total less its credit notes; a purchase order's total less its debit notes;
     * a payroll run's net pay; an expense claim's total) less what is already paid on it in its
     * currency — every payment counted, those awaiting approval too, so two of them cannot
     * overpay together. The document's row is locked until the payment commits. Money beyond a
     * PI's balance is recorded on the client without a PI: an advance, by choice.
     */
    private function assertNotOverpaid(string $kind, array $links, MoneyAccount $account, string $amount): void
    {
        $paid = fn (string $column, int $id, ?string $piNumber = null) => (string) DB::table('payments')
            ->when($piNumber, fn ($q) => $q->join('proforma_invoices as r', 'r.id', '=', 'payments.proforma_invoice_id')->where('r.pi_number', $piNumber),
                fn ($q) => $q->where("payments.{$column}", $id))
            ->where('payments.kind', $kind)->where('payments.currency', $account->currency)
            ->selectRaw('ABS(COALESCE(SUM(payments.signed_amount), 0))::numeric(18,4) AS t')->value('t');
        $sum = fn (string $table, string $column, int $id, string $field = 'amount') => (string) DB::table($table)->where($column, $id)
            ->selectRaw("COALESCE(SUM({$field}), 0)::numeric(18,4) AS t")->value('t');

        [$left, $document, $field] = match (true) {
            $kind === 'client_receipt' && $links['proforma_invoice_id'] !== null => (function () use ($links, $account, $paid, $sum) {
                $pi = ProformaInvoice::query()->whereKey($links['proforma_invoice_id'])->lockForUpdate()->firstOrFail();
                if ($pi->currency !== $account->currency) {
                    return [null, null, null];
                }
                $current = ProformaInvoice::query()->where('pi_number', $pi->pi_number)->where('is_current', true)->first() ?? $pi;
                $asked = bcsub($sum('pi_lines', 'proforma_invoice_id', $current->id), app(NoteQueries::class)->creditedForPiNumber($pi->pi_number, $pi->currency), 4);

                return [bcsub($asked, $paid('proforma_invoice_id', $pi->id, $pi->pi_number), 4), $current->reference(), 'amount'];
            })(),
            $kind === 'supplier_payment' && $links['supplier_order_id'] !== null => (function () use ($links, $account, $paid) {
                $order = SupplierOrder::query()->whereKey($links['supplier_order_id'])->lockForUpdate()->firstOrFail();
                if ($order->currency !== $account->currency) {
                    return [null, null, null];
                }
                // Lines less debit notes, plus the expenses the supplier paid at receipt or loading (S7).
                $asked = app(SupplierDues::class)->owedFor($order);

                return [bcsub($asked, $paid('supplier_order_id', $order->id), 4), $order->number, 'amount'];
            })(),
            $kind === 'salary_payment' && $links['payroll_run_id'] !== null => (function () use ($links, $paid, $sum) {
                $run = PayrollRun::query()->whereKey($links['payroll_run_id'])->lockForUpdate()->firstOrFail();

                return [bcsub($sum('payroll_lines', 'payroll_run_id', $run->id, 'net'), $paid('payroll_run_id', $run->id), 4), $run->number, 'amount'];
            })(),
            $kind === 'claim_payment' && $links['expense_claim_id'] !== null => (function () use ($links, $paid) {
                $claim = ExpenseClaim::query()->whereKey($links['expense_claim_id'])->lockForUpdate()->firstOrFail();

                return [bcsub($claim->total(), $paid('expense_claim_id', $claim->id), 4), $claim->number, 'amount'];
            })(),
            default => [null, null, null],
        };
        if ($left === null || bccomp($amount, $left, 4) <= 0) {
            return;
        }
        $left = bccomp($left, '0', 4) > 0 ? $left : '0';
        $money = $account->currency.' '.Decimal::format($left);
        throw ValidationException::withMessages([$field => $kind === 'client_receipt'
            ? __(':document has :left left to pay. Record at most that on it, and money beyond it on the client without a PI (an advance).', ['document' => $document, 'left' => $money])
            : __(':document has :left left to pay. A payment against it cannot be more.', ['document' => $document, 'left' => $money])]);
    }

    /**
     * B06: what $account holds covers $amount more going out, unless it may go below zero. What it
     * holds is what has arrived (money_account_available, which the trigger reads too): money out
     * awaiting approval already counts as gone, so nothing waiting can overdraw it later.
     */
    private function assertCovers(MoneyAccount $account, string $amount, string $field = 'amount'): void
    {
        if ($account->allow_negative) {
            return;
        }
        $available = (string) DB::selectOne('SELECT money_account_available(?)::numeric(18,4) AS a', [$account->id])->a;
        if (bccomp(bcsub($available, $amount, 4), '0', 4) < 0) {
            $format = fn (string $v) => $account->currency.' '.Decimal::format($v);
            throw ValidationException::withMessages([$field => __(':account holds :available (money out awaiting approval counted as gone), not enough for :amount. Record the money coming in first, or pay from another account.', [
                'account' => $account->name, 'available' => $format($available), 'amount' => $format($amount),
            ])]);
        }
    }

    /**
     * Hold the accounts' rows (FOR UPDATE, in id order) until the payment commits, so an account's
     * currency cannot change between the check above and the insert (money_accounts_currency_guard).
     */
    private function holdAccounts(MoneyAccount ...$accounts): void
    {
        $ids = collect($accounts)->pluck('id')->sort()->values();
        // FOR UPDATE: two payments out of one account wait for each other, so both cannot pass the balance check.
        $held = MoneyAccount::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id', 'currency', 'active'])->keyBy('id');
        foreach ($accounts as $account) {
            $now = $held->get($account->id);
            if (! $now || ! $now->active || $now->currency !== $account->currency) {
                throw ValidationException::withMessages(['money_account_id' => __('The money account changed while the payment was being saved. Check it and try again.')]);
            }
        }
    }

    private function activeAccount(mixed $id, string $field): MoneyAccount
    {
        $account = filled($id) ? MoneyAccount::query()->find((int) $id) : null;
        if (! $account || ! $account->active) {
            throw ValidationException::withMessages([$field => __('Choose an active money account.')]);
        }

        return $account;
    }

    /** A payment's date: today or earlier, by the company's clock (APP_TIMEZONE) — B07. */
    private function date(mixed $value, string $field): CarbonImmutable
    {
        try {
            $date = CarbonImmutable::parse((string) $value)->startOfDay();
        } catch (\Throwable) {
            throw ValidationException::withMessages([$field => __('Give a valid date.')]);
        }
        if ($date->gt(CarbonImmutable::today())) {
            throw ValidationException::withMessages([$field => __('A payment cannot be dated after today.')]);
        }

        return $date;
    }

    /** A positive amount to the cent (B09: every listed currency has 2 decimals), as a string (never a float). */
    private function amount(mixed $value, string $field): string
    {
        $value = trim(str_replace(',', '', (string) $value));
        // "1200.5000" is a cent amount too: zeros past the cents are dropped.
        if (preg_match('/^\d+\.\d+$/', $value)) {
            $value = rtrim(rtrim($value, '0'), '.');
        }
        if (! preg_match('/^\d{1,14}(\.\d{1,2})?$/', $value) || bccomp($value, '0', 2) <= 0) {
            throw ValidationException::withMessages([$field => __('The amount is a number greater than zero, with up to 2 decimals.')]);
        }

        return $value;
    }

    /**
     * The rate to the book currency: 1 for the book currency; otherwise the rate typed (the
     * one actually obtained), or the FX table's rate for the day. Refused when there is neither.
     */
    private function rate(string $currency, CarbonImmutable $on, mixed $typed, string $field): string
    {
        $book = BusinessSetting::current()->book_currency;
        if ($currency === $book) {
            return '1';
        }
        $typed = trim((string) $typed);
        if ($typed !== '') {
            if (! preg_match('/^\d{1,12}(\.\d{1,6})?$/', $typed) || bccomp($typed, '0', 6) <= 0) {
                throw ValidationException::withMessages([$field => __('The rate is a number greater than zero, with up to 6 decimals.')]);
            }

            return $typed;
        }

        return $this->rates->rateFor($currency, $on)
            ?? throw ValidationException::withMessages([$field => __('There is no :currency rate on or before :date. Type the rate obtained (:book for one :currency), or add it to the FX rates.', [
                'currency' => $currency, 'date' => $on->toDateString(), 'book' => $book,
            ])]);
    }

    private function text(mixed $value, ?int $max = null): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return $max ? mb_substr($value, 0, $max) : $value;
    }

    /** @param list<UploadedFile> $evidence */
    private function storeEvidence(Payment $payment, array $evidence, User $by): void
    {
        foreach ($evidence as $file) {
            if ($file instanceof UploadedFile) {
                $this->attachments->store($payment, $file, $by->id);
            }
        }
    }

    private function audited(Payment $payment): array
    {
        return $payment->only([
            'number', 'paid_on', 'kind', 'direction', 'money_account_id', 'currency', 'amount', 'rate', 'party_id', 'proforma_invoice_id',
            'supplier_order_id', 'container_id', 'payroll_run_id', 'counter_account_id', 'transfer_group', 'reverses_payment_id', 'reference', 'note',
        ]);
    }
}
