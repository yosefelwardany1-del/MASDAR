<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Lookup;
use App\Models\MoneyAccount;
use App\Models\Party;
use App\Services\Accounting\Decimal;
use App\Services\Finance\PaymentQueries;
use App\Services\Finance\PaymentService;
use App\Services\SupplierOrders\SupplierDues;
use App\Support\Access\Visibility;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Supplier payments due (S7, spec §5.10 row 2.7): what each order contract owes its factory by a
 * date, from its receipts, its payment term and the expenses its supplier paid, and paying
 * several at once. Only for those who see supplier identities and prices.
 */
class SupplierDuesController extends Controller
{
    public function __construct(private SupplierDues $dues, private PaymentService $payments, private PaymentQueries $queries) {}

    public function index(Request $request): View
    {
        $user = $request->user();
        abort_unless(Visibility::canSeeSupplierPrices($user), 403);

        $filters = [
            'supplier_id' => $request->integer('supplier_id') ?: null,
            'currency' => is_string($request->query('currency')) ? strtoupper(substr($request->query('currency'), 0, 3)) : null,
            'by' => is_string($request->query('by')) && strtotime($request->query('by')) ? date('Y-m-d', strtotime($request->query('by'))) : now()->toDateString(),
            'all' => $request->boolean('all'),
        ];
        $rows = $this->dues->rows($filters);
        $mayPay = $user->can('payments.edit') && in_array('supplier_payment', $this->queries->recordableKinds($user), true);

        return view('payments.due', [
            'rows' => $rows,
            'filters' => $filters,
            'totals' => $rows->groupBy('currency')->map(fn ($group) => [
                'due' => Decimal::sum($group->pluck('due')),
                'outstanding' => Decimal::sum($group->pluck('outstanding')),
            ]),
            'suppliers' => Party::query()->suppliers()->orderBy('name')->get(['id', 'name', 'code']),
            'currencies' => Lookup::options('currency'),
            'mayPay' => $mayPay,
            'accounts' => $mayPay ? MoneyAccount::query()->where('active', true)->orderBy('name')->get() : collect(),
            'approvalRequired' => $this->queries->approvalRequired(),
        ]);
    }

    public function pay(Request $request)
    {
        $user = $request->user();
        abort_unless(Visibility::canSeeSupplierPrices($user) && in_array('supplier_payment', $this->queries->recordableKinds($user), true), 403);

        $maxKb = (int) config('attachments.max_size_kb', 10240);
        $maxFiles = (int) config('attachments.max_files_per_request', 20);
        $mimes = implode(',', config('attachments.allowed_mimes', ['pdf', 'jpg', 'jpeg', 'png']));
        $data = $request->validate([
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'money_account_id' => ['required', 'integer'],
            'rate' => ['nullable', 'string', 'max:30'],
            'reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:2000'],
            'orders' => ['required', 'array', 'min:1'],
            'orders.*' => ['integer'],
            'amounts' => ['nullable', 'array'],
            'amounts.*' => ['nullable', 'string', 'max:30'],
            'files' => ['nullable', 'array', "max:{$maxFiles}"],
            'files.*' => ['file', "max:{$maxKb}", "mimes:{$mimes}"],
        ], [
            'paid_on.before_or_equal' => __('A payment cannot be dated after today.'),
            'orders.required' => __('Choose the order contracts to pay, each with its amount.'),
            'money_account_id.required' => __('Choose the account the money is paid from.'),
        ]);

        $amounts = [];
        $missing = [];
        foreach (array_unique(array_map('intval', $data['orders'])) as $id) {
            $amount = trim((string) ($data['amounts'][$id] ?? ''));
            if ($amount === '') {
                $missing['amounts.'.$id] = __('Enter the amount to pay.');
            }
            $amounts[$id] = $amount;
        }
        if ($missing) {
            return back()->withInput()->withErrors($missing);
        }

        $paid = $this->payments->payOrders($data, $amounts, $user, $request->file('files', []));

        return redirect()->route('payments.due', array_filter(['supplier_id' => $request->input('supplier_id'), 'currency' => $request->input('currency')]))
            ->with('success', trans_choice('{1} Payment :numbers recorded.|[2,*] :count payments recorded: :numbers.', count($paid), [
                'count' => count($paid), 'numbers' => collect($paid)->pluck('number')->implode(', '),
            ]));
    }
}
