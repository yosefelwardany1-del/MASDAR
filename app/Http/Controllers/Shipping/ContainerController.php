<?php

namespace App\Http\Controllers\Shipping;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SupplierOrders\OperationExpenseController;
use App\Models\BusinessSetting;
use App\Models\Container;
use App\Models\ContainerFreightBill;
use App\Models\Lookup;
use App\Models\OperationExpense;
use App\Models\Party;
use App\Models\Setting;
use App\Models\Shipment;
use App\Models\ShipmentCertificate;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderLine;
use App\Models\User;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\Ledger;
use App\Services\Shipping\ContainerPermissionService;
use App\Services\Shipping\ContainerPlanQueries;
use App\Services\Shipping\ContainerPlanService;
use App\Services\Shipping\FreightBillService;
use App\Services\Shipping\LoadingGates;
use App\Services\Shipping\NearbyOrders;
use App\Services\Shipping\ShipmentService;
use App\Services\Shipping\ShippedGates;
use App\Services\Shipping\ShippingQueries;
use App\Services\Timeline\Timeline;
use App\Services\Workflow\ClosedRecords;
use App\Services\Workflow\GateResult;
use App\Support\Access\Visibility;
use App\Support\IO\ExcelDownload;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The container board (spec §5.5, §7) and a container's page: its status timeline, what is
 * inside, the load form, the fill gauge and its documents; plus the printable packing list.
 * Writes go to ShipmentService (the container itself) and ContainerTrackingController.
 */
class ContainerController extends Controller
{
    public function __construct(private ShipmentService $service, private ShippingQueries $queries) {}

    public function index(Request $request)
    {
        $user = $request->user();
        $statusNames = $this->queries->names('container_status');
        $status = $request->query('status');
        $status = ($status === '_none' || array_key_exists((string) $status, $statusNames)) ? $status : null;
        $filters = [
            'status' => $status,
            'shipping_company_id' => $request->integer('shipping_company_id') ?: null,
            'client_id' => $request->integer('client_id') ?: null,
            'soon' => $request->boolean('soon'),
            'late' => $request->boolean('late'),
        ];

        if ($request->query('export') === 'xlsx') {
            return $this->exportBoard($user, $filters, $statusNames);
        }

        $containers = $this->queries->board($user, $filters)->paginate(25)->withQueryString();
        $clientIds = $this->queries->visibleClientIds($user);

        return view('containers.index', [
            'containers' => $containers,
            'filters' => $filters,
            'clients' => $this->queries->clientsByContainer($containers->pluck('id')->all(), $clientIds),
            'statuses' => $statusNames,
            'statusOptions' => $this->queries->statusOptions(),
            'types' => $this->queries->names('container_type'),
            'modes' => $this->queries->names('shipping_mode'),
            'ports' => $this->queries->names('port'),
            'arrivedSort' => $this->queries->arrivedSort(),
            'statusSorts' => $this->statusSorts(),
            'companies' => Party::query()->shippingCompanies()->orderBy('name')->get(['id', 'name']),
            'clientOptions' => Visibility::scopeClients(Party::query()->clients(), $user)->orderBy('name')->get(['id', 'name']),
            'warningDays' => BusinessSetting::current()->eta_warning_days,
        ]);
    }

    /**
     * S7 section 4: the board under its filters as an Excel file: one row per container with its
     * shipment, route, dates, status, fill and the clients whose goods it holds (those the user sees).
     */
    private function exportBoard(User $user, array $filters, array $statusNames)
    {
        $containers = $this->queries->board($user, $filters)->get();
        $clients = $this->queries->clientsByContainer($containers->pluck('id')->all(), $this->queries->visibleClientIds($user));
        $types = $this->queries->names('container_type');
        $ports = $this->queries->names('port');

        return ExcelDownload::response('containers', [
            __('Container'), __('Shipment'), __('Type'), __('Shipping company'), __('Port of loading'), __('Port of discharge'),
            __('ETD'), __('ETA'), __('Status'), __('Loaded CBM'), __('Capacity CBM'), __('Fill %'), __('Loaded KG'), __('Clients'),
        ], $containers->map(fn ($c) => [
            $c->container_no, $c->shipment_number, $types[$c->container_type] ?? $c->container_type, $c->shipping_company_name,
            $ports[$c->port_of_loading] ?? $c->port_of_loading, $ports[$c->port_of_discharge] ?? $c->port_of_discharge,
            $c->etd ? substr((string) $c->etd, 0, 10) : null, $c->eta ? substr((string) $c->eta, 0, 10) : null,
            $c->status ? ($statusNames[$c->status] ?? $c->status) : __('No status yet'),
            (float) $c->loaded_cbm, $c->capacity_cbm !== null ? (float) $c->capacity_cbm : null, $c->fill_percent !== null ? (int) $c->fill_percent : null,
            (float) $c->loaded_kg, collect($clients->get($c->id, []))->pluck('name')->unique()->implode(', '),
        ]));
    }

    public function show(Request $request, Container $container)
    {
        $user = $request->user();
        abort_unless($this->queries->canSeeContainer($user, $container), 404);
        $clientIds = $this->queries->visibleClientIds($user);
        $container->load(['shipment.shippingCompany', 'events.user', 'events.corrects']);
        $row = $this->queries->boardRow($container);
        $shipped = app(ShippedGates::class);

        return view('containers.show', [
            'container' => $container,
            'shipped' => app(ClosedRecords::class)->containerShipped($container),
            'shipment' => $container->shipment,
            'row' => $row,
            'eta' => $this->queries->etaFlag($container->shipment->eta?->toDateString(), $row->status_sort),
            'contents' => $this->queries->contents([$container->id], $clientIds),
            'totals' => $this->queries->contentTotals([$container->id], $clientIds),
            'loadable' => $loadable = $user->can('containers.edit') ? $this->queries->loadableLines($container->shipment, $clientIds) : collect(),
            'seesSuppliers' => Visibility::canSeeSupplierPrices($user),
            'statuses' => $this->queries->names('container_status'),
            'statusOptions' => $this->queries->statusOptions(),
            'types' => $this->queries->names('container_type'),
            'modes' => $this->queries->names('shipping_mode'),
            'ports' => $this->queries->names('port'),
            'statusSorts' => $this->statusSorts(),
            'plan' => $plan = app(ContainerPlanQueries::class)->lines($container, $clientIds),
            'planTotals' => app(ContainerPlanQueries::class)->totals($plan, $row),
            // S7 2.10: the loading gates per line, the sharing permissions, the loading expenses.
            'lineGates' => $this->lineGates($container, $loadable),
            'permissions' => $container->permissions()->with(['client', 'giver'])->get(),
            'sharingClients' => $this->sharingClients($container),
            'expenses' => OperationExpense::query()->where('container_id', $container->id)->with(['supplierOrder', 'payment', 'creator'])->orderByDesc('id')->get(),
            // S7 2.9: FOB orders of factories nearby that may fill the container.
            'nearby' => app(NearbyOrders::class)->for($container, $clientIds),
            // S7 2.11–2.12: the SC, what asking for it waits for, and what "On board" waits for.
            'needsSc' => $shipped->needsSc($container),
            'pcs' => $shipped->certificates($container),
            'timeline' => app(Timeline::class)->forContainer($container, $user),
            'scs' => ShipmentCertificate::query()->where('container_id', $container->id)->with(['agent', 'creator', 'voider', 'attachments'])->orderByDesc('id')->get(),
            'scGate' => $shipped->scRequest($container),
            'boardGate' => $shipped->crossesBoard($container, 'on_board') ? $shipped->onBoard($container) : null,
            // Certificate agents are suppliers: listed to those who see suppliers.
            // S7 2.12: the agent's freight bill and what invoicing the container waits for.
            'freightBills' => ContainerFreightBill::query()->where('container_id', $container->id)->with(['agent', 'creator', 'voider', 'attachments'])->orderByDesc('id')->get(),
            'freightPrefill' => app(FreightBillService::class)->prefill($container),
            'shippingAgents' => Party::query()->shippingCompanies()->where('active', true)->orderBy('name')->get(['id', 'name']),
            'invoiceGate' => $shipped->invoice($container),
            'certificateAgents' => Visibility::canSeeSupplierPrices($user) ? Party::query()->where('is_certificate_agent', true)->where('active', true)->orderBy('name')->get(['id', 'name']) : collect(),
            'expenseOrders' => SupplierOrder::query()->whereIn('id', DB::table('shipment_orders')->where('shipment_id', $container->shipment_id)->select('supplier_order_id'))->orderBy('number')->get(['id', 'number', 'currency']),
        ] + OperationExpenseController::formData($user, 'loading'));
    }

    /** S7 2.10: what each loadable line waits for, for the lines that wait. @return array<int, GateResult> */
    private function lineGates(Container $container, $loadable): array
    {
        $gates = app(LoadingGates::class);
        $out = [];
        foreach ($loadable as $l) {
            $gate = $gates->load($container, SupplierOrderLine::query()->find($l->supplier_order_line_id));
            if (! $gate->isClear()) {
                $out[$l->supplier_order_line_id] = $gate;
            }
        }

        return $out;
    }

    /** The other clients whose goods are booked on the container's shipment (S7 2.10). */
    private function sharingClients(Container $container)
    {
        if (! $container->client_id) {
            return collect();
        }

        return Party::query()->clients()->where('id', '<>', $container->client_id)
            ->whereIn('id', DB::table('shipment_orders as b')->join('supplier_order_lines as l', 'l.supplier_order_id', '=', 'b.supplier_order_id')
                ->join('pi_lines as pl', 'pl.id', '=', 'l.pi_line_id')->join('proforma_invoices as pi', 'pi.id', '=', 'pl.proforma_invoice_id')
                ->where('b.shipment_id', $container->shipment_id)->select('pi.client_id'))
            ->orderBy('name')->get(['id', 'name']);
    }

    /** S7 2.10: management's permission or the client's agreement for another client's goods. */
    public function grantPermission(Request $request, Container $container, ContainerPermissionService $permissions)
    {
        abort_unless($this->queries->canSeeContainer($request->user(), $container), 404);
        $data = $request->validate([
            'client_id' => ['required', 'integer'],
            'kind' => ['required', 'in:management,client'],
            'contact' => ['nullable', 'required_if:kind,client', 'string', 'max:120'],
            'given_on' => ['nullable', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], [
            'contact.required_if' => __('Say who at the client agreed, and how (WhatsApp, email, call).'),
            'given_on.before_or_equal' => __('The date cannot be in the future.'),
        ]);
        $client = Party::query()->clients()->find((int) $data['client_id']);
        if (! $client) {
            throw ValidationException::withMessages(['client_id' => __('Choose another client, whose goods are to share the container.')]);
        }
        $permissions->grant($container, $client, $data['kind'], $data, $request->user());

        return redirect()->to(route('containers.show', $container).'#sharing')->with('success', __('Permission recorded.'));
    }

    /** S5 1.6: save the loading plan — cartons per order line, before loading. */
    public function savePlan(Request $request, Container $container, ContainerPlanService $plans)
    {
        abort_unless($this->queries->canSeeContainer($request->user(), $container), 404);
        $request->validate(['plan' => ['array', 'max:500']]);
        $plans->save($container, (array) $request->input('plan', []), $request->user());

        return redirect()->to(route('containers.show', $container).'#plan')->with('success', __('Plan saved.'));
    }

    /** The planned list, printable (English, like the packing list). */
    public function printPlan(Request $request, Container $container, ContainerPlanQueries $plans)
    {
        $user = $request->user();
        abort_unless($this->queries->canSeeContainer($user, $container), 404);
        $lines = $plans->lines($container, $this->queries->visibleClientIds($user))->filter(fn ($l) => bccomp((string) $l->planned, '0', 4) > 0)->values();
        $english = fn (string $list, ?string $code) => $code ? (Lookup::query()->where('list', $list)->where('code', $code)->value('name') ?? $code) : '';

        return view('containers.plan-print', [
            'container' => $container, 'shipment' => $container->shipment, 'lines' => $lines,
            'totals' => $plans->totals($lines, $this->queries->boardRow($container)),
            'company' => Setting::current(), 'type' => $english('container_type', $container->container_type),
        ]);
    }

    public function store(Request $request, Shipment $shipment)
    {
        $container = $this->service->addContainer($shipment, $request->validate($this->rules($shipment, null)), $request->user());

        return redirect()->route('shipments.show', $shipment)
            ->with('success', __('Container :number added.', ['number' => $container->container_no ?: '#'.$container->id]));
    }

    public function edit(Container $container)
    {
        return view('containers.edit', [
            'container' => $container->load('shipment'),
            'typeOptions' => $this->typeOptions($container),
            'shipped' => app(ClosedRecords::class)->containerShipped($container),
            'clientChoices' => self::clientChoices(request()->user(), $container),
        ]);
    }

    public function update(Request $request, Container $container)
    {
        $this->service->updateContainer($container, $request->validate($this->rules($container->shipment, $container)), $request->user());

        return redirect()->route('containers.show', $container)->with('success', __('Container updated.'));
    }

    /** The packing list, from the loads: a standalone printable page, always in English. */
    public function packingList(Request $request, Container $container)
    {
        $user = $request->user();
        abort_unless($this->queries->canSeeContainer($user, $container), 404);
        $clientIds = $this->queries->visibleClientIds($user);
        $shipment = $container->shipment;
        $english = fn (string $list, ?string $code) => $code ? (Lookup::query()->where('list', $list)->where('code', $code)->value('name') ?? $code) : '';

        return view('containers.packing-list', [
            'container' => $container,
            'shipment' => $shipment,
            'lines' => $this->queries->contents([$container->id], $clientIds),
            'totals' => $this->queries->contentTotals([$container->id], $clientIds),
            'company' => Setting::current(),
            'business' => BusinessSetting::current(),
            'type' => $english('container_type', $container->container_type),
            'pol' => $english('port', $shipment->port_of_loading),
            'pod' => $english('port', $shipment->port_of_discharge),
            'shippingCompany' => $shipment->shippingCompany?->name,
        ]);
    }

    /**
     * The commercial invoice for one client's goods in the container (spec §5.5): English, MASDAR
     * as the seller, the client as the buyer, the goods at the PI's prices with their HS codes and
     * weights. Needs the container, the client and the PIs' prices to be visible to the user.
     */
    public function commercialInvoice(Request $request, Container $container)
    {
        $user = $request->user();
        abort_unless($this->queries->canSeeContainer($user, $container) && $user->can('proforma_invoices.view'), 404);
        $client = Party::query()->clients()->visibleTo($user)->findOrFail($request->integer('client'));
        $lines = $this->queries->invoiceLines($container->id, $client->id);
        abort_if($lines->isEmpty(), 404);
        $shipment = $container->shipment;
        $english = fn (string $list, ?string $code) => $code ? (Lookup::query()->where('list', $list)->where('code', $code)->value('name') ?? $code) : '';
        $business = BusinessSetting::current();
        $setting = Setting::current();

        return view('containers.commercial-invoice', [
            'container' => $container,
            'shipment' => $shipment,
            'client' => $client,
            'lines' => $lines,
            'number' => 'CI-'.$shipment->number.'-'.$client->code,
            'date' => ($shipment->etd ?? now())->format('Y-m-d'),
            'incoterm' => $shipment->incoterm ?: $business->default_incoterm,
            'bank' => $business->invoice_bank_details,
            'companyName' => $setting->company_name,
            'logoUrl' => $setting->logo ? route('settings.logo') : asset('images/masdar-logo.png'),
            'address' => $business->company_address,
            'phone' => $business->company_phone,
            'pol' => $english('port', $shipment->port_of_loading),
            'pod' => $english('port', $shipment->port_of_discharge),
            'country' => $english('country', $client->country),
            'units' => Lookup::query()->where('list', 'unit')->pluck('name', 'code')->all(),
        ]);
    }

    /**
     * S7 2.12: the container's invoice to one client, once its costs are complete (ShippedGates::invoice).
     * By the goods' selling price (the PI prices), or by a commission: the goods at their value (the PI
     * prices) or their cost (the order contracts' prices, converted to the PI currency at the rate of
     * the invoice date), as Lists & options says (Q-T7), plus the commission. English, like the PI.
     */
    public function invoice(Request $request, Container $container)
    {
        $user = $request->user();
        abort_unless($this->queries->canSeeContainer($user, $container) && $user->can('proforma_invoices.view'), 404);
        $gate = app(ShippedGates::class)->invoice($container);
        if (! $gate->passes()) {
            return view('containers.invoice-blocked', ['container' => $container, 'gate' => $gate]);
        }
        $client = Party::query()->clients()->visibleTo($user)->findOrFail($request->integer('client'));
        $lines = $this->queries->invoiceLines($container->id, $client->id);
        abort_if($lines->isEmpty(), 404);
        $shipment = $container->shipment;
        $business = BusinessSetting::current();
        $date = now()->toDateString();
        $commission = null;
        if ($container->invoice_basis === 'commission') {
            $base = $business->commission_base;
            if ($base === 'cost') {
                abort_unless(Visibility::canSeeSupplierPrices($user), 403);
                $lines = $this->atCost($lines, $container->id, $date);
            }
            $commission = ['rate' => (string) $container->commission_rate, 'base' => $base, 'by' => $lines->groupBy('currency')->map(
                fn ($rows) => bcdiv(bcmul($rows->reduce(fn ($c, $r) => bcadd($c, (string) $r->amount, 4), '0'), (string) $container->commission_rate, 6), '100', 2))->all()];
        }
        $setting = Setting::current();
        $english = fn (string $list, ?string $code) => $code ? (Lookup::query()->where('list', $list)->where('code', $code)->value('name') ?? $code) : '';

        return view('containers.commercial-invoice', [
            'heading' => 'INVOICE',
            'commission' => $commission,
            'container' => $container,
            'shipment' => $shipment,
            'client' => $client,
            'lines' => $lines,
            'number' => 'INV-'.$shipment->number.'-'.$client->code,
            'date' => $date,
            'incoterm' => $shipment->incoterm ?: $business->default_incoterm,
            'bank' => $business->invoice_bank_details,
            'companyName' => $setting->company_name,
            'logoUrl' => $setting->logo ? route('settings.logo') : asset('images/masdar-logo.png'),
            'address' => $business->company_address,
            'phone' => $business->company_phone,
            'pol' => $english('port', $shipment->port_of_loading),
            'pod' => $english('port', $shipment->port_of_discharge),
            'country' => $english('country', $client->country),
            'units' => Lookup::query()->where('list', 'unit')->pluck('name', 'code')->all(),
        ]);
    }

    /** The invoice lines at the order contracts' prices, converted to each PI's currency on $date. */
    private function atCost(Collection $lines, int $containerId, string $date): Collection
    {
        $ledger = app(Ledger::class);
        $costs = DB::table('container_loads as cl')
            ->join('supplier_order_lines as sol', 'sol.id', '=', 'cl.supplier_order_line_id')
            ->join('supplier_orders as so', 'so.id', '=', 'sol.supplier_order_id')
            ->where('cl.container_id', $containerId)->whereIn('sol.pi_line_id', $lines->pluck('id'))
            ->groupBy('sol.pi_line_id', 'so.currency')
            ->selectRaw('sol.pi_line_id, so.currency, ROUND(SUM(cl.cartons * sol.qty_per_carton * sol.unit_price), 4) AS amount')
            ->get()->groupBy('pi_line_id');

        return $lines->map(function ($line) use ($costs, $ledger, $date) {
            $parts = $costs[$line->id] ?? collect();
            try {
                $amount = $parts->reduce(fn ($c, $p) => bcadd($c, $p->currency === $line->currency ? (string) $p->amount
                    : bcdiv(bcmul((string) $p->amount, $ledger->rateOn($p->currency, $date), 10), $ledger->rateOn($line->currency, $date), 4), 4), '0');
            } catch (AccountingException $e) {
                throw ValidationException::withMessages(['invoice' => $e->getMessage()]);
            }
            $line = clone $line;
            $line->amount = $amount;
            $line->unit_price = bccomp((string) $line->qty, '0', 4) > 0 ? bcdiv($amount, (string) $line->qty, 4) : '0';

            return $line;
        });
    }

    /** S7 2.12: how the container is invoiced — by selling price or by commission. */
    public function updateInvoiceBasis(Request $request, Container $container)
    {
        abort_unless($this->queries->canSeeContainer($request->user(), $container), 404);
        $data = $request->validate([
            'invoice_basis' => ['required', Rule::in(['selling_price', 'commission'])],
            'commission_rate' => 'nullable|required_if:invoice_basis,commission|numeric|gt:0|max:100',
        ]);
        $this->service->setInvoiceBasis($container, $data['invoice_basis'], isset($data['commission_rate']) ? (string) $data['commission_rate'] : null, $request->user());

        return redirect()->to(route('containers.show', $container).'#invoice')->with('success', __('Saved.'));
    }

    /** Read-only, for the status stepper: each container status's place along the path (code => sort). */
    private function statusSorts(): array
    {
        return Lookup::query()->where('list', 'container_status')->pluck('sort', 'code')->map(fn ($sort) => (int) $sort)->all();
    }

    private function typeOptions(?Container $container): array
    {
        $options = Lookup::options('container_type');
        if ($container?->container_type && ! array_key_exists($container->container_type, $options)) {
            $options[$container->container_type] = Lookup::label('container_type', $container->container_type);
        }

        return $options;
    }

    private function rules(Shipment $shipment, ?Container $container): array
    {
        // Validate what will be stored: container and seal numbers in capitals, no spaces.
        foreach (['container_no', 'seal_no'] as $field) {
            if (is_string(request()->input($field))) {
                request()->merge([$field => strtoupper(preg_replace('/\s+/', '', request()->input($field)))]);
            }
        }

        return [
            'container_no' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9 -]+$/',
                Rule::unique('containers', 'container_no')->where('shipment_id', $shipment->id)->ignore($container?->id)],
            'container_type' => ['nullable', Rule::in(array_map('strval', array_keys($this->typeOptions($container))))],
            'seal_no' => 'nullable|string|max:40',
            'notes' => 'nullable|string|max:5000',
            // S7 section 6: the reason for changing a container that is on board.
            'change_reason' => 'nullable|string|max:2000',
            'client_id' => ['nullable', 'integer', Rule::exists('parties', 'id')->where('is_client', true)],
        ];
    }

    /**
     * The clients a container may be for (S7 2.10), those the user sees, plus its own.
     *
     * @return Collection<int, Party>
     */
    public static function clientChoices(User $user, ?Container $container = null): Collection
    {
        $clients = Visibility::scopeClients(Party::query()->clients(), $user)->orderBy('name')->get(['id', 'name']);
        if ($container?->client_id && ! $clients->contains('id', $container->client_id)) {
            $clients->push(Party::query()->find($container->client_id, ['id', 'name']));
        }

        return $clients->filter()->values();
    }
}
