<?php

namespace App\Http\Controllers\SupplierOrders;

use App\Http\Controllers\Controller;
use App\Models\Container;
use App\Models\MoneyAccount;
use App\Models\OperationExpense;
use App\Models\PostingRule;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Services\Finance\PaymentQueries;
use App\Services\Operations\OperationExpenseService;
use App\Services\Shipping\ShippingQueries;
use App\Services\SupplierOrders\FollowUpBoard;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Expenses at a receipt in the warehouse (spec §5.10, S7 2.6), entered on the goods received
 * screen or the order contract's page, and at a loading (S7 2.10), on the container's page;
 * OperationExpenseService writes. The form's errors are said next to its fields (`_form` = expense).
 */
class OperationExpenseController extends Controller
{
    public function __construct(private OperationExpenseService $expenses, private FollowUpBoard $board, private ShippingQueries $shipping) {}

    public function store(Request $request)
    {
        $maxKb = (int) config('attachments.max_size_kb', 10240);
        $mimes = implode(',', config('attachments.allowed_mimes', ['pdf', 'jpg', 'jpeg', 'png']));
        $data = $request->validate([
            'stage' => ['nullable', 'in:receipt,loading'],
            'container_id' => ['nullable', 'required_if:stage,loading', 'integer'],
            'supplier_order_id' => ['nullable', 'required_unless:stage,loading', 'integer'],
            'kind' => ['required', 'string', 'max:30'],
            'description' => ['nullable', 'string', 'max:255'],
            'incurred_on' => ['required', 'date', 'before_or_equal:today'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'paid_by' => ['required', 'in:supplier,office'],
            'money_account_id' => ['nullable', 'required_if:paid_by,office', 'integer'],
            'counter_account_id' => ['nullable', 'integer'],
            'reference' => ['nullable', 'required_if:paid_by,office', 'string', 'max:120'],
            'proof' => ['nullable', 'required_if:paid_by,office', 'file', "max:{$maxKb}", "mimes:{$mimes}"],
        ], [
            'money_account_id.required_if' => __('Choose the account the office paid from.'),
            'reference.required_if' => __('Say how it was paid (cash, transfer, WeChat …) and its reference.'),
            'proof.required_if' => __('Attach the proof of payment.'),
            'supplier_order_id.required_unless' => __('Choose the order contract the expense is for.'),
            'container_id.required_if' => __('Choose the container the expense is for.'),
        ]);
        $user = $request->user();
        $stage = $data['stage'] ?? 'receipt';
        $order = filled($data['supplier_order_id'] ?? null) ? SupplierOrder::query()->find((int) $data['supplier_order_id']) : null;
        if ($stage === 'loading') {
            $container = Container::query()->find((int) $data['container_id']);
            if (! $container || ! $this->shipping->canSeeContainer($user, $container)) {
                throw ValidationException::withMessages(['container_id' => __('Choose the container the expense is for.')]);
            }
            if ($order && ! $this->shipping->isBooked($container->shipment, $order)) {
                throw ValidationException::withMessages(['supplier_order_id' => __('Choose an order contract booked on this container\'s shipment.')]);
            }
        } elseif (! $order || ! $this->board->visibleTo($order, $user)) {
            throw ValidationException::withMessages(['supplier_order_id' => __('Choose the order contract the expense is for.')]);
        }
        $expense = $this->expenses->record(['stage' => $stage] + $data, $user, $request->file('proof'));

        return back()->with('success', $expense->paid_by === 'office'
            ? __('Expense recorded, with its payment :number.', ['number' => $expense->payment?->number])
            : __('Expense recorded: it is owed to the supplier and waits on the accounting queue to be posted.'));
    }

    public function void(Request $request, OperationExpense $expense)
    {
        abort_unless($expense->stage === 'loading'
            ? $expense->container && $this->shipping->canSeeContainer($request->user(), $expense->container)
            : $expense->supplierOrder && $this->board->visibleTo($expense->supplierOrder, $request->user()), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);
        $this->expenses->void($expense, $data['reason'], $request->user());

        return back()->with('success', __('Expense voided.'));
    }

    /** What the expense form needs, for a user who may record expenses at $stage. */
    public static function formData(User $user, string $stage = 'receipt'): array
    {
        $mayPay = $user->can('payments.edit');

        return [
            'mayRecordExpense' => app(OperationExpenseService::class)->mayRecord($user, $stage),
            'mayPayExpense' => $mayPay,
            'expenseAccounts' => $mayPay ? MoneyAccount::query()->where('active', true)->orderBy('name')->get() : collect(),
            'expenseCounters' => $mayPay ? app(PaymentQueries::class)->counterAccounts('expense')->get() : collect(),
            'expenseCounterDefault' => PostingRule::query()->where('event', 'operation_expense')->value('debit_account_id'),
        ];
    }
}
