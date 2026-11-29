<?php

namespace App\Http\Controllers\Shipping;

use App\Http\Controllers\Controller;
use App\Models\BusinessSetting;
use App\Models\Container;
use App\Models\Lookup;
use App\Models\Party;
use App\Models\Setting;
use App\Models\Shipment;
use App\Services\Shipping\ContainerPlanQueries;
use App\Services\Shipping\ContainerPlanService;
use App\Services\Shipping\ShipmentService;
use App\Services\Shipping\ShippingQueries;
use App\Support\Access\Visibility;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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

    public function show(Request $request, Container $container)
    {
        $user = $request->user();
        abort_unless($this->queries->canSeeContainer($user, $container), 404);
        $clientIds = $this->queries->visibleClientIds($user);
        $container->load(['shipment.shippingCompany', 'events.user', 'events.corrects']);
        $row = $this->queries->boardRow($container);

        return view('containers.show', [
            'container' => $container,
            'shipment' => $container->shipment,
            'row' => $row,
            'eta' => $this->queries->etaFlag($container->shipment->eta?->toDateString(), $row->status_sort),
            'contents' => $this->queries->contents([$container->id], $clientIds),
            'totals' => $this->queries->contentTotals([$container->id], $clientIds),
            'loadable' => $user->can('containers.edit') ? $this->queries->loadableLines($container->shipment, $clientIds) : collect(),
            'seesSuppliers' => Visibility::canSeeSupplierPrices($user),
            'statuses' => $this->queries->names('container_status'),
            'statusOptions' => $this->queries->statusOptions(),
            'types' => $this->queries->names('container_type'),
            'modes' => $this->queries->names('shipping_mode'),
            'ports' => $this->queries->names('port'),
            'statusSorts' => $this->statusSorts(),
            'plan' => $plan = app(ContainerPlanQueries::class)->lines($container, $clientIds),
            'planTotals' => app(ContainerPlanQueries::class)->totals($plan, $row),
        ]);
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
        ];
    }
}
