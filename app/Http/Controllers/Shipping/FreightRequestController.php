<?php

namespace App\Http\Controllers\Shipping;

use App\Http\Controllers\Controller;
use App\Models\BusinessSetting;
use App\Models\FreightQuote;
use App\Models\FreightRequest;
use App\Models\Lookup;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Services\Shipping\FreightQueries;
use App\Services\Shipping\FreightService;
use App\Services\Shipping\ShippingQueries;
use App\Support\Access\Visibility;
use App\Support\Text;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Freight requests (S7 2.8, screen `containers`): ask shipping agents for prices, compare them,
 * offer the client and record the client's choice. Writes go through FreightService.
 */
class FreightRequestController extends Controller
{
    public function __construct(private FreightService $freight, private FreightQueries $queries, private ShippingQueries $shipping) {}

    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), ['open', 'offered', 'confirmed', 'cancelled', 'all'], true) ? $request->query('status') : 'live';
        $requests = $this->queries->visible($request->user())
            ->when($status === 'live', fn ($q) => $q->whereIn('status', ['open', 'offered']))
            ->when(! in_array($status, ['live', 'all'], true), fn ($q) => $q->where('status', $status))
            ->with(['client', 'chosenOffer.quote.agent'])->withCount(['quotes' => fn ($q) => $q->whereNull('withdrawn_at')])
            ->orderByDesc('id')->paginate(30)->withQueryString();

        return view('freight-requests.index', ['requests' => $requests, 'status' => $status] + $this->labels());
    }

    public function create(Request $request): View
    {
        $clients = $this->clients($request);
        $clientId = (int) $request->old('client_id', $request->query('client_id'));
        $client = $clients->firstWhere('id', $clientId);
        $goods = $client ? $this->queries->clientGoods($client->id) : null;
        $types = Lookup::options('container_type');
        $type = (string) $request->old('container_type', array_key_exists('40HQ', $types) ? '40HQ' : array_key_first($types));
        $defaults = [
            'container_type' => $type,
            'cbm' => $goods && $goods['cbm'] !== '0' ? rtrim(rtrim($goods['cbm'], '0'), '.') : null,
            'kg' => $goods && $goods['kg'] !== '0' ? rtrim(rtrim($goods['kg'], '0'), '.') : null,
            'ready_on' => $goods['ready_on'] ?? null,
        ];
        $defaults['containers'] = (string) ($this->queries->containersNeeded($type, $defaults['cbm'], $defaults['kg']) ?? 1);

        return view('freight-requests.create', [
            'freight' => null, 'clients' => $clients, 'client' => $client, 'goods' => $goods, 'defaults' => $defaults,
            'agents' => $this->agents(), 'gate' => $this->gateFor($request, $defaults),
        ] + $this->formOptions());
    }

    public function store(Request $request): RedirectResponse
    {
        $freight = $this->freight->create($request->all(), $request->user());

        return redirect()->route('freight-requests.show', $freight)->with('status', __('Request :number opened.', ['number' => $freight->number]));
    }

    public function show(Request $request, FreightRequest $freightRequest): View
    {
        abort_unless($this->queries->canSee($request->user(), $freightRequest), 404);
        $freightRequest->load(['client', 'creator', 'decider', 'shipment', 'chosenOffer.quote.agent']);
        $asked = PartyNotice::query()->where('event', 'freight_request')->where('dedupe_key', 'like', 'freight_request:'.$freightRequest->id.':%')
            ->with('party')->orderBy('id')->get();
        $sent = PartyNotice::query()->where('event', 'freight_offers')->where('dedupe_key', 'like', 'freight_offers:'.$freightRequest->id.':%')
            ->orderByDesc('id')->get();
        $askedIds = $asked->pluck('party_id')->all();
        $values = [
            'container_type' => $freightRequest->container_type, 'containers' => $freightRequest->containers,
            'cbm' => $freightRequest->cbm !== null ? (string) $freightRequest->cbm : null, 'kg' => $freightRequest->kg !== null ? (string) $freightRequest->kg : null,
        ];

        return view('freight-requests.show', [
            'freight' => $freightRequest,
            'rows' => $this->queries->compare($freightRequest),
            'rounds' => $freightRequest->offers()->with('quote.agent')->get()->groupBy('round')->sortKeysDesc(),
            'latestRound' => $this->queries->latestRound($freightRequest),
            'asked' => $asked, 'sent' => $sent,
            'otherAgents' => $this->agents()->reject(fn (Party $a) => in_array($a->id, $askedIds, true)),
            'agents' => $this->agents(),
            'capacity' => $this->queries->capacity($freightRequest->container_type),
            'needed' => $this->queries->containersNeeded($freightRequest->container_type, $values['cbm'], $values['kg']),
            'goods' => $this->queries->clientGoods($freightRequest->client_id),
            'clients' => $this->clients($request), 'client' => $freightRequest->client, 'defaults' => [],
            'gate' => $this->gateFor($request, $values),
            'book' => BusinessSetting::current()->book_currency,
        ] + $this->formOptions() + $this->labels());
    }

    public function update(Request $request, FreightRequest $freightRequest): RedirectResponse
    {
        abort_unless($this->queries->canSee($request->user(), $freightRequest), 404);
        $this->freight->update($freightRequest, $request->all(), $request->user());

        return back()->with('status', __('Saved.'));
    }

    public function ask(Request $request, FreightRequest $freightRequest): RedirectResponse
    {
        abort_unless($this->queries->canSee($request->user(), $freightRequest), 404);
        $notices = $this->freight->ask($freightRequest, (array) $request->input('agent_ids', []), $request->user());

        return back()->with('status', trans_choice('{1} One agent asked: send the notice from the list below.|[2,*] :count agents asked: send the notices from the list below.', count($notices), ['count' => count($notices)]));
    }

    public function storeQuote(Request $request, FreightRequest $freightRequest): RedirectResponse
    {
        abort_unless($this->queries->canSee($request->user(), $freightRequest), 404);
        $this->freight->addQuote($freightRequest, $request->all(), $request->user());

        return redirect()->to(route('freight-requests.show', $freightRequest).'#quotes')->with('status', __('Quote recorded.'));
    }

    public function withdrawQuote(Request $request, FreightQuote $freightQuote): RedirectResponse
    {
        abort_unless($this->queries->canSee($request->user(), $freightQuote->request), 404);
        $this->freight->withdrawQuote($freightQuote, (string) $request->input('reason', ''), $request->user());

        return redirect()->to(route('freight-requests.show', $freightQuote->freight_request_id).'#quotes')->with('status', __('Quote withdrawn.'));
    }

    public function offer(Request $request, FreightRequest $freightRequest): RedirectResponse
    {
        abort_unless($this->queries->canSee($request->user(), $freightRequest), 404);
        $this->freight->offer($freightRequest, (array) $request->input('offers', []), $request->user());

        return redirect()->to(route('freight-requests.show', $freightRequest).'#offers')->with('status', __('The offers are ready for the client: send the notice.'));
    }

    public function confirm(Request $request, FreightRequest $freightRequest): RedirectResponse
    {
        abort_unless($this->queries->canSee($request->user(), $freightRequest), 404);
        $freight = $this->freight->confirm($freightRequest, $request->all(), $request->user());

        return $freight->shipment
            ? redirect()->route('shipments.show', $freight->shipment)->with('status', __('The client\'s choice is recorded and the shipment opened with the agent.'))
            : back()->with('status', __('The client\'s choice is recorded.'));
    }

    public function book(Request $request, FreightRequest $freightRequest): RedirectResponse
    {
        abort_unless($this->queries->canSee($request->user(), $freightRequest), 404);
        $shipment = $this->freight->book($freightRequest, $request->user());

        return redirect()->route('shipments.show', $shipment)->with('status', __('Shipment :number opened with the agent.', ['number' => $shipment->number]));
    }

    public function cancel(Request $request, FreightRequest $freightRequest): RedirectResponse
    {
        abort_unless($this->queries->canSee($request->user(), $freightRequest), 404);
        $this->freight->cancel($freightRequest, (string) $request->input('reason', ''), $request->user());

        return back()->with('status', __('Request cancelled.'));
    }

    /** The capacity warning for the form: built from what was typed when the form came back refused. */
    private function gateFor(Request $request, array $values)
    {
        $old = fn (string $key) => $request->old($key, $values[$key] ?? null);
        $num = fn ($v) => is_string($v) && preg_match('/^\d{1,12}(\.\d{1,4})?$/', trim($v)) ? trim($v) : null;
        $type = (string) $old('container_type');
        if (! array_key_exists($type, Lookup::options('container_type'))) {
            return null;
        }

        return $this->freight->capacityGate([
            'container_type' => $type,
            'containers' => max(1, (int) $old('containers')),
            'cbm' => $num((string) $old('cbm')), 'kg' => $num((string) $old('kg')),
        ]);
    }

    private function clients(Request $request)
    {
        return Visibility::scopeClients(Party::query()->clients(), $request->user())->orderBy('name')->get(['id', 'name', 'code']);
    }

    private function agents()
    {
        return Party::query()->where('is_shipping', true)->orderBy('name')->get(['id', 'name', 'code', 'language']);
    }

    private function formOptions(): array
    {
        return [
            'types' => Lookup::options('container_type'),
            'loadingPorts' => $this->shipping->portOptions('loading'),
            'dischargePorts' => $this->shipping->portOptions('discharge'),
            'currencies' => Lookup::options('currency'),
        ];
    }

    private function labels(): array
    {
        return [
            'typeLabel' => fn (?string $code) => $code ? Text::lookup('container_type', $code)->render() : '—',
            'portLabel' => fn (?string $code) => $code ? Text::lookup('port', $code)->render() : '—',
        ];
    }
}
