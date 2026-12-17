<?php

namespace App\Services\Operations;

use App\Models\Account;
use App\Models\Lookup;
use App\Models\OperationExpense;
use App\Models\PostingRule;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Services\Accounting\OpenPeriods;
use App\Services\Finance\PaymentService;
use App\Support\Audit\AuditTrail;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of operation_expenses (spec §5.10, S7 2.6): money spent at a receipt in the
 * warehouse — delivery, packing, labels, labour — with who paid it.
 *
 * - Paid by the supplier: owed to them, and posted to their account from the accounting queue
 *   (PostingService::postOperationExpense), apart from the supply value.
 * - Paid by the office: a payment out of a money account, recorded here through PaymentService
 *   with its proof attached (S7: the payment statement and the proof are required). Only someone
 *   who records payments enters one.
 *
 * Never changed: a mistake is voided with a reason (once its entry or its payment is reversed).
 */
class OperationExpenseService
{
    public function __construct(private PaymentService $payments) {}

    /**
     * @param  array{stage?: string, supplier_order_id?: int|string|null, kind: string, description?: ?string, incurred_on?: ?string, amount: string|int, currency?: ?string, paid_by: string, money_account_id?: int|string|null, counter_account_id?: int|string|null, reference?: ?string}  $data
     */
    public function record(array $data, User $by, ?UploadedFile $proof = null): OperationExpense
    {
        $stage = (string) ($data['stage'] ?? 'receipt');
        if ($stage !== 'receipt') {
            throw ValidationException::withMessages(['stage' => __('Choose where the money was spent.')]);
        }
        if (! $by->can('goods_receipts.edit') && ! $by->can('supplier_orders.edit')) {
            throw new AuthorizationException(__('You may not do this.'));
        }
        $order = SupplierOrder::query()->find((int) ($data['supplier_order_id'] ?? 0));
        if (! $order || $order->status === 'cancelled') {
            throw ValidationException::withMessages(['supplier_order_id' => __('Choose the order contract the expense is for.')]);
        }
        $kind = (string) ($data['kind'] ?? '');
        if (! array_key_exists($kind, Lookup::options('operation_expense'))) {
            throw ValidationException::withMessages(['kind' => __('Choose what the money was for.')]);
        }
        $amount = (string) ($data['amount'] ?? '');
        if (! preg_match('/^\d+(\.\d{1,2})?$/', $amount) || bccomp($amount, '0', 2) <= 0) {
            throw ValidationException::withMessages(['amount' => __('Enter the amount, to the cent, more than zero.')]);
        }
        $on = filled($data['incurred_on'] ?? null) ? CarbonImmutable::parse((string) $data['incurred_on'])->startOfDay() : CarbonImmutable::today();
        if ($on->isFuture()) {
            throw ValidationException::withMessages(['incurred_on' => __('The date cannot be in the future.')]);
        }
        OpenPeriods::assert($on->toDateString(), 'incurred_on');
        $paidBy = (string) ($data['paid_by'] ?? '');
        if (! array_key_exists($paidBy, OperationExpense::PAID_BY)) {
            throw ValidationException::withMessages(['paid_by' => __('Say who paid it: the supplier or the office.')]);
        }
        $description = filled($data['description'] ?? null) ? mb_substr(trim((string) $data['description']), 0, 255) : null;

        return DB::transaction(function () use ($data, $by, $proof, $order, $kind, $amount, $on, $paidBy, $description) {
            $values = [
                'stage' => 'receipt', 'supplier_order_id' => $order->id, 'kind' => $kind, 'description' => $description,
                'incurred_on' => $on->toDateString(), 'amount' => $amount, 'paid_by' => $paidBy,
            ];
            if ($paidBy === 'supplier') {
                $currency = (string) ($data['currency'] ?? '');
                if (! array_key_exists($currency, Lookup::options('currency'))) {
                    throw ValidationException::withMessages(['currency' => __('Pick a currency.')]);
                }
                $values += ['currency' => $currency, 'supplier_id' => $order->supplier_id];
            } else {
                $values += $this->officePayment($data, $by, $proof, $order, $kind, $amount, $on, $description);
            }

            $expense = OperationExpense::create($values + ['created_by' => $by->id]);
            AuditTrail::record('created', $expense, [], $values + ['supplier_order' => $order->number]);

            return $expense;
        });
    }

    public function void(OperationExpense $expense, string $reason, User $by): OperationExpense
    {
        if (! $by->can('goods_receipts.edit') && ! $by->can('supplier_orders.edit')) {
            throw new AuthorizationException(__('You may not do this.'));
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Say why it is voided.')]);
        }
        if ($expense->isVoid()) {
            throw ValidationException::withMessages(['reason' => __('This expense is already voided.')]);
        }
        // Said plainly before the database refuses it (operation_expenses_guard).
        if ($expense->payment_id && ! DB::table('payments')->where('reverses_payment_id', $expense->payment_id)->exists()) {
            throw ValidationException::withMessages(['reason' => __('Reverse its payment on Payments first, then void the expense.')]);
        }
        $entry = DB::table('journal_entries')->where('source_type', 'operation_expense')->where('source_id', $expense->id)->whereNull('reverses_entry_id')->value('id');
        if ($entry && ! DB::table('journal_entries')->where('reverses_entry_id', $entry)->exists()) {
            throw ValidationException::withMessages(['reason' => __('Reverse its journal entry on Accounting first, then void the expense.')]);
        }

        return DB::transaction(function () use ($expense, $reason, $by) {
            $expense->update(['voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => $reason]);
            AuditTrail::record('voided', $expense, [], ['reason' => $reason]);

            return $expense;
        });
    }

    /**
     * The office paid: the payment out, recorded with its proof. Its account sets the currency;
     * its counter account is the one chosen, else the operation_expense rule's debit account.
     *
     * @return array{currency: string, payment_id: int}
     */
    private function officePayment(array $data, User $by, ?UploadedFile $proof, SupplierOrder $order, string $kind, string $amount, CarbonImmutable $on, ?string $description): array
    {
        if (! $by->can('payments.edit')) {
            throw ValidationException::withMessages(['paid_by' => __('An expense the office paid is a payment: someone who records payments enters it.')]);
        }
        if (! $proof) {
            throw ValidationException::withMessages(['proof' => __('Attach the proof of payment.')]);
        }
        $reference = trim((string) ($data['reference'] ?? ''));
        if ($reference === '') {
            throw ValidationException::withMessages(['reference' => __('Say how it was paid (cash, transfer, WeChat …) and its reference.')]);
        }
        $counter = filled($data['counter_account_id'] ?? null)
            ? (int) $data['counter_account_id']
            : PostingRule::query()->where('event', 'operation_expense')->value('debit_account_id');
        if (! $counter || ! Account::query()->whereKey($counter)->exists()) {
            throw ValidationException::withMessages(['counter_account_id' => __('Choose the account the expense is booked to.')]);
        }
        $payment = $this->payments->record([
            'kind' => 'expense', 'paid_on' => $on->toDateString(), 'money_account_id' => $data['money_account_id'] ?? null,
            'amount' => $amount, 'counter_account_id' => $counter, 'reference' => mb_substr($reference, 0, 120),
            'note' => mb_substr(trim(Lookup::label('operation_expense', $kind).' — '.$order->number.($description ? ' — '.$description : '')), 0, 2000),
        ], $by, [$proof]);

        return ['currency' => $payment->currency, 'payment_id' => $payment->id];
    }
}
