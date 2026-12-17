<?php

namespace App\Services\Shipping;

use App\Models\FreightOffer;
use App\Models\FreightQuote;
use App\Models\FreightRequest;
use App\Models\Lookup;
use App\Models\Party;
use App\Models\PartyNotice;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Accounting\Decimal;
use App\Services\Notices\NoticeService;
use App\Services\Numbering\NumberingService;
use App\Services\Workflow\GateResult;
use App\Support\Audit\AuditTrail;
use App\Support\Database\Refusal;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of freight_requests, freight_quotes and freight_offers (S7 2.8, spec §5.10).
 * Prices are asked of shipping agents (a notice each, in their language), recorded as they come
 * (inland transport and sea freight apart), offered to the client in rounds (a notice with the
 * options and the day all their goods are expected in), and the client's choice is recorded,
 * from which the shipment can be booked with that agent. Every write needs containers.edit.
 */
class FreightService
{
    private const REQUEST_FIELDS = ['client_id', 'container_type', 'containers', 'port_of_loading', 'port_of_discharge', 'ready_on', 'cbm', 'kg', 'notes'];

    public function __construct(
        private NumberingService $numbers,
        private NoticeService $notices,
        private FreightQueries $queries,
        private ShippingQueries $shipping,
        private ShipmentService $shipments,
    ) {}

    /**
     * Opens a request and asks the agents in $data['agent_ids'] (if any). More containers than
     * asked would be needed for the goods is a warning, passed once `warnings_seen` is ticked.
     */
    public function create(array $data, User $by): FreightRequest
    {
        $this->authorize($by);
        $values = $this->values($data, $by);
        $this->capacityGate($values)->assert((bool) ($data['warnings_seen'] ?? false), 'containers');
        $agents = $this->agents((array) ($data['agent_ids'] ?? []));

        return $this->write(function () use ($values, $agents, $by) {
            $request = FreightRequest::create($values + ['number' => $this->numbers->next('freight_request'), 'created_by' => $by->id]);
            AuditTrail::record('created', $request, [], ['number' => $request->number] + $this->snapshot($request));
            foreach ($agents as $agent) {
                $this->askOne($request, $agent, $by);
            }

            return $request;
        });
    }

    /** Changes what is asked while no offer went to the client. */
    public function update(FreightRequest $request, array $data, User $by): FreightRequest
    {
        $this->authorize($by);
        $request = $this->locked($request);
        if ($request->status !== 'open') {
            throw ValidationException::withMessages(['request' => __('Offers went to the client: what was asked stays. Cancel the request and open a new one to change it.')]);
        }
        $values = $this->values($data, $by);
        $this->capacityGate($values)->assert((bool) ($data['warnings_seen'] ?? false), 'containers');

        return $this->write(function () use ($request, $values) {
            $old = $this->snapshot($request);
            $request->update($values);
            $new = $this->snapshot($request->refresh());
            $changed = array_keys(array_diff_assoc(array_map('strval', $new), array_map('strval', $old)));
            if ($changed !== []) {
                AuditTrail::record('updated', $request, array_intersect_key($old, array_flip($changed)), array_intersect_key($new, array_flip($changed)));
            }

            return $request;
        });
    }

    /**
     * Asks more agents for their price (a notice each). An agent already asked is not asked twice.
     *
     * @return list<PartyNotice>
     */
    public function ask(FreightRequest $request, array $agentIds, User $by): array
    {
        $this->authorize($by);
        $agents = $this->agents($agentIds);
        if ($agents->isEmpty()) {
            throw ValidationException::withMessages(['agent_ids' => __('Choose the shipping agents to ask.')]);
        }
        $request = $this->locked($request);
        if ($request->isDecided()) {
            throw ValidationException::withMessages(['agent_ids' => __('The request is decided: no more agents are asked.')]);
        }

        return $this->write(fn () => $agents->map(fn (Party $agent) => $this->askOne($request, $agent, $by))->values()->all());
    }

    public function addQuote(FreightRequest $request, array $data, User $by): FreightQuote
    {
        $this->authorize($by);
        $request = $this->locked($request);
        if ($request->isDecided()) {
            throw ValidationException::withMessages(['agent_id' => __('The request is decided: it takes no more quotes.')]);
        }
        $values = $this->quoteValues($data);

        return $this->write(function () use ($request, $values, $by) {
            $quote = FreightQuote::create($values + ['freight_request_id' => $request->id, 'created_by' => $by->id]);
            AuditTrail::record('quote_added', $request, [], [
                'quote_id' => $quote->id, 'agent' => $quote->agent?->name,
                'inland' => $quote->inland_amount.' '.$quote->inland_currency, 'sea' => $quote->sea_amount.' '.$quote->sea_currency,
            ]);

            return $quote;
        });
    }

    public function withdrawQuote(FreightQuote $quote, string $reason, User $by): FreightQuote
    {
        $this->authorize($by);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Say why the quote is withdrawn.')]);
        }
        if ($quote->isWithdrawn()) {
            throw ValidationException::withMessages(['reason' => __('The quote is already withdrawn.')]);
        }
        if ($quote->request->isDecided()) {
            throw ValidationException::withMessages(['reason' => __('The request is decided: its quotes stay as they were.')]);
        }

        return $this->write(function () use ($quote, $reason, $by) {
            $quote->update(['withdrawn_at' => now(), 'withdrawn_by' => $by->id, 'withdraw_reason' => mb_substr($reason, 0, 500)]);
            AuditTrail::record('quote_withdrawn', $quote->request, [], ['quote_id' => $quote->id, 'agent' => $quote->agent?->name, 'reason' => $reason]);

            return $quote;
        });
    }

    /**
     * Sends a round of offers to the client: $offers is [quote id => ['price' => …, 'currency' => …]]
     * for the quotes chosen. They are lettered A, B … cheapest first, and the client is told in a
     * notice that replaces any not yet sent from an earlier round.
     *
     * @return Collection<int, FreightOffer>
     */
    public function offer(FreightRequest $request, array $offers, User $by): Collection
    {
        $this->authorize($by);
        $request = $this->locked($request);
        if ($request->isDecided()) {
            throw ValidationException::withMessages(['offers' => __('The request is decided: no more offers go to the client.')]);
        }
        $quotes = $request->quotes()->whereNull('withdrawn_at')->get()->keyBy('id');
        $currencies = array_keys(Lookup::options('currency'));
        $chosen = [];
        foreach ($offers as $quoteId => $offer) {
            if (! is_array($offer) || ! ($offer['send'] ?? false)) {
                continue;
            }
            $quote = $quotes->get((int) $quoteId);
            if ($quote === null) {
                throw ValidationException::withMessages(['offers' => __('Offer only quotes of this request that are not withdrawn.')]);
            }
            $price = trim((string) ($offer['price'] ?? ''));
            if (! preg_match('/^\d{1,14}(\.\d{1,2})?$/', $price)) {
                throw ValidationException::withMessages(["offers.$quoteId.price" => __('Type the price for the client, to the cent.')]);
            }
            $currency = strtoupper(trim((string) ($offer['currency'] ?? '')));
            if (! in_array($currency, $currencies, true)) {
                throw ValidationException::withMessages(["offers.$quoteId.currency" => __('Choose a currency from the list.')]);
            }
            $chosen[] = ['quote' => $quote, 'price' => $price, 'currency' => $currency, 'book' => $this->queries->inBook($price, $currency)];
        }
        if ($chosen === []) {
            throw ValidationException::withMessages(['offers' => __('Tick at least one quote to offer the client.')]);
        }
        usort($chosen, fn ($a, $b) => [$a['book'] === null ? 1 : 0, (float) ($a['book'] ?? 0), $a['quote']->id]
            <=> [$b['book'] === null ? 1 : 0, (float) ($b['book'] ?? 0), $b['quote']->id]);

        return $this->write(function () use ($request, $chosen, $by) {
            $round = $this->queries->latestRound($request) + 1;
            $made = collect();
            foreach (array_values($chosen) as $i => $c) {
                $made->push(FreightOffer::create([
                    'freight_request_id' => $request->id, 'round' => $round, 'label' => $this->label($i),
                    'freight_quote_id' => $c['quote']->id, 'price' => $c['price'], 'currency' => $c['currency'], 'created_by' => $by->id,
                ]));
            }
            $request->update(['status' => 'offered']);
            AuditTrail::record('offered', $request, [], [
                'round' => $round,
                'offers' => $made->map(fn (FreightOffer $o) => $o->label.': '.$o->price.' '.$o->currency)->implode(', '),
            ]);

            $this->cancelOpen($request, 'freight_offers', $by);
            $this->notices->notify($request->client, 'freight_offers', $this->offersText($request, $made), $request,
                'freight_offers:'.$request->id.':'.$round, $by);

            return $made;
        });
    }

    /**
     * Records the client's choice among the latest offers (who agreed and how); with `book`, the
     * shipment is opened with that agent and the request's ports.
     */
    public function confirm(FreightRequest $request, array $data, User $by): FreightRequest
    {
        $this->authorize($by);
        $request = $this->locked($request);
        if ($request->status !== 'offered') {
            throw ValidationException::withMessages(['offer_id' => __('Send offers to the client first; the client chooses one of them.')]);
        }
        $offer = $this->queries->latestOffers($request)->firstWhere('id', (int) ($data['offer_id'] ?? 0));
        if ($offer === null || $offer->quote->isWithdrawn()) {
            throw ValidationException::withMessages(['offer_id' => __('Choose the option the client chose, from the latest offers sent.')]);
        }
        $contact = trim((string) ($data['contact'] ?? ''));
        if ($contact === '') {
            throw ValidationException::withMessages(['contact' => __('Say who at the client agreed, and how (WhatsApp, email, call).')]);
        }
        $on = filled($data['confirmed_on'] ?? null) ? CarbonImmutable::parse((string) $data['confirmed_on'])->startOfDay() : CarbonImmutable::today();
        if ($on->isFuture()) {
            throw ValidationException::withMessages(['confirmed_on' => __('The date cannot be in the future.')]);
        }

        return $this->write(function () use ($request, $offer, $contact, $on, $data, $by) {
            $request->update([
                'status' => 'confirmed', 'chosen_offer_id' => $offer->id, 'confirmed_on' => $on->toDateString(),
                'confirmed_contact' => mb_substr($contact, 0, 200), 'decided_by' => $by->id, 'decided_at' => now(),
            ]);
            AuditTrail::record('confirmed', $request, [], [
                'offer' => $offer->label.': '.$offer->price.' '.$offer->currency, 'agent' => $offer->quote->agent?->name,
                'contact' => $contact, 'confirmed_on' => $on->toDateString(),
            ]);
            if ($data['book'] ?? false) {
                $this->bookShipment($request, $by);
            }

            return $request->refresh();
        });
    }

    /** Opens the shipment with the chosen agent and the request's ports, once. */
    public function book(FreightRequest $request, User $by): Shipment
    {
        $this->authorize($by);
        $request = $this->locked($request);
        if ($request->status !== 'confirmed') {
            throw ValidationException::withMessages(['request' => __('The client confirms an offer before the shipment is booked.')]);
        }
        if ($request->shipment_id) {
            throw ValidationException::withMessages(['request' => __('The shipment is already booked from this request.')]);
        }

        return $this->write(fn () => $this->bookShipment($request, $by));
    }

    public function cancel(FreightRequest $request, string $reason, User $by): FreightRequest
    {
        $this->authorize($by);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => __('Say why the request is cancelled.')]);
        }
        $request = $this->locked($request);
        if ($request->isDecided()) {
            throw ValidationException::withMessages(['reason' => __('The request is already decided.')]);
        }

        return $this->write(function () use ($request, $reason, $by) {
            $request->update(['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 500), 'decided_by' => $by->id, 'decided_at' => now()]);
            AuditTrail::record('cancelled', $request, [], ['reason' => $reason]);
            $this->cancelOpen($request, 'freight_request', $by);
            $this->cancelOpen($request, 'freight_offers', $by);

            return $request;
        });
    }

    /** The warning shown before asking: the goods need more containers of the type than asked. */
    public function capacityGate(array $values): GateResult
    {
        $needed = $this->queries->containersNeeded((string) $values['container_type'], $values['cbm'], $values['kg']);

        return GateResult::for(Text::of('Before asking for prices'))->warnIf(
            $needed !== null && $needed > (int) $values['containers'],
            Text::of(':cbm CBM and :kg kg need :needed containers of this type; :asked asked.', [
                'cbm' => Decimal::format($values['cbm'] ?? '0', 2), 'kg' => Decimal::format($values['kg'] ?? '0', 0),
                'needed' => (string) $needed, 'asked' => (string) $values['containers'],
            ]),
        );
    }

    private function bookShipment(FreightRequest $request, User $by): Shipment
    {
        $offer = $request->chosenOffer()->with('quote')->firstOrFail();
        $mode = $request->container_type === 'LCL' ? 'sea_lcl' : 'sea_fcl';
        $shipment = $this->shipments->create([
            'shipping_company_id' => $offer->quote->agent_id,
            'mode' => array_key_exists($mode, Lookup::options('shipping_mode')) ? $mode : null,
            'port_of_loading' => $request->port_of_loading,
            'port_of_discharge' => $request->port_of_discharge,
            'etd' => $offer->quote->sailing_on?->toDateString(),
        ], $by);
        $request->update(['shipment_id' => $shipment->id]);
        AuditTrail::record('booked', $request, [], ['shipment' => $shipment->number]);

        return $shipment;
    }

    private function askOne(FreightRequest $request, Party $agent, User $by): PartyNotice
    {
        $parts = [Text::of($request->port_of_loading
            ? 'We ask for your best price for :containers × :type from :from to :to, ready on :date (reference :number).'
            : 'We ask for your best price for :containers × :type to :to, ready on :date (reference :number).', $this->routeParams($request))];
        if ($request->cbm !== null || $request->kg !== null) {
            $parts[] = Text::of('About :cbm CBM and :kg kg.', ['cbm' => Decimal::format((string) ($request->cbm ?? 0), 2), 'kg' => Decimal::format((string) ($request->kg ?? 0), 0)]);
        }
        $parts[] = Text::of('Please quote the inland transport to the port and the sea freight apart, each with its currency, with the validity, the sailing date and the transit time.');

        return $this->notices->notify($agent, 'freight_request', Text::join($parts, "\n"), $request, 'freight_request:'.$request->id.':'.$agent->id, $by);
    }

    /** @param  Collection<int, FreightOffer>  $offers */
    private function offersText(FreightRequest $request, Collection $offers): Text
    {
        $parts = [Text::of($request->port_of_loading
            ? 'Freight offers for your goods (:number): :containers × :type from :from to :to.'
            : 'Freight offers for your goods (:number): :containers × :type to :to.', $this->routeParams($request))];
        foreach ($offers as $offer) {
            $quote = $offer->quote;
            $line = [Text::of('- Option :label: :price :currency.', ['label' => $offer->label, 'price' => Decimal::format((string) $offer->price, 2), 'currency' => $offer->currency])];
            if ($quote->transit_days !== null) {
                $line[] = Text::of('About :days days at sea.', ['days' => (string) $quote->transit_days]);
            }
            if ($quote->sailing_on !== null) {
                $line[] = Text::of('Sailing about :date.', ['date' => $quote->sailing_on->toDateString()]);
            }
            if ($quote->valid_until !== null) {
                $line[] = Text::of('Valid until :date.', ['date' => $quote->valid_until->toDateString()]);
            }
            $parts[] = Text::join($line, ' ');
        }
        $parts[] = Text::of('All your goods are expected in our warehouse by :date.', ['date' => $request->ready_on->toDateString()]);
        $parts[] = Text::of('Please tell us which option you choose.');

        return Text::join($parts, "\n");
    }

    /** @return array<string, mixed> */
    private function routeParams(FreightRequest $request): array
    {
        return [
            'number' => $request->number,
            'containers' => (string) $request->containers,
            'type' => Text::lookup('container_type', $request->container_type),
            'from' => $request->port_of_loading ? Text::lookup('port', $request->port_of_loading) : '',
            'to' => Text::lookup('port', $request->port_of_discharge),
            'date' => $request->ready_on->toDateString(),
        ];
    }

    /** Cancels the request's notices of $event not sent yet. */
    private function cancelOpen(FreightRequest $request, string $event, User $by): void
    {
        PartyNotice::query()->where('event', $event)->where('dedupe_key', 'like', $event.':'.$request->id.':%')->get()
            ->filter(fn (PartyNotice $n) => $n->isOpen())->each(fn (PartyNotice $n) => $this->notices->cancel($n, $by));
    }

    private function label(int $i): string
    {
        return $i < 26 ? chr(65 + $i) : chr(65 + intdiv($i, 26) - 1).chr(65 + $i % 26);
    }

    /** @return Collection<int, Party> */
    private function agents(array $ids): Collection
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return collect();
        }
        $agents = Party::query()->whereIn('id', $ids)->where('is_shipping', true)->get();
        if ($agents->count() !== count($ids)) {
            throw ValidationException::withMessages(['agent_ids' => __('Choose shipping agents from the list.')]);
        }

        return $agents;
    }

    private function values(array $data, User $by): array
    {
        $errors = [];
        $client = Party::query()->clients()->find((int) ($data['client_id'] ?? 0));
        $visible = $this->shipping->visibleClientIds($by);
        if ($client === null || ($visible !== null && ! in_array($client->id, $visible, true))) {
            $errors['client_id'] = __('Choose a client from the list.');
        }
        $type = (string) ($data['container_type'] ?? '');
        if (! array_key_exists($type, Lookup::options('container_type'))) {
            $errors['container_type'] = __('Choose a container type from the list.');
        }
        $containers = filter_var($data['containers'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]]);
        if ($containers === false) {
            $errors['containers'] = __('Type how many containers, from 1 to 99.');
        }
        $from = filled($data['port_of_loading'] ?? null) ? (string) $data['port_of_loading'] : null;
        if ($from !== null && ! array_key_exists($from, $this->shipping->portOptions('loading'))) {
            $errors['port_of_loading'] = __('Choose a port from the list.');
        }
        $to = (string) ($data['port_of_discharge'] ?? '');
        if (! array_key_exists($to, $this->shipping->portOptions('discharge'))) {
            $errors['port_of_discharge'] = __('Choose the port the goods go to.');
        }
        $readyOn = null;
        try {
            $readyOn = filled($data['ready_on'] ?? null) ? CarbonImmutable::parse((string) $data['ready_on'])->toDateString() : null;
        } catch (\Throwable) {
        }
        if ($readyOn === null) {
            $errors['ready_on'] = __('Give the day all the goods are expected in.');
        }
        $measure = function (string $key) use ($data, &$errors): ?string {
            $v = trim((string) ($data[$key] ?? ''));
            if ($v === '') {
                return null;
            }
            if (! preg_match('/^\d{1,12}(\.\d{1,4})?$/', $v)) {
                $errors[$key] = __('Type a number of up to four decimals.');

                return null;
            }

            return $v;
        };
        $cbm = $measure('cbm');
        $kg = $measure('kg');
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'client_id' => $client->id, 'container_type' => $type, 'containers' => $containers,
            'port_of_loading' => $from, 'port_of_discharge' => $to, 'ready_on' => $readyOn, 'cbm' => $cbm, 'kg' => $kg,
            'notes' => filled($data['notes'] ?? null) ? mb_substr(trim((string) $data['notes']), 0, 2000) : null,
        ];
    }

    private function quoteValues(array $data): array
    {
        $errors = [];
        $agent = Party::query()->where('is_shipping', true)->find((int) ($data['agent_id'] ?? 0));
        if ($agent === null) {
            $errors['agent_id'] = __('Choose a shipping agent from the list.');
        }
        $currencies = array_keys(Lookup::options('currency'));
        $amounts = [];
        foreach (['inland', 'sea'] as $part) {
            $v = trim((string) ($data[$part.'_amount'] ?? ''));
            $v = $v === '' ? '0' : $v;
            if (! preg_match('/^\d{1,14}(\.\d{1,2})?$/', $v)) {
                $errors[$part.'_amount'] = __('Type the amount, to the cent.');
            }
            $amounts[$part] = $v;
            $currency = strtoupper(trim((string) ($data[$part.'_currency'] ?? '')));
            if (! in_array($currency, $currencies, true)) {
                $errors[$part.'_currency'] = __('Choose a currency from the list.');
            }
            $amounts[$part.'_currency'] = $currency;
        }
        if (! isset($errors['inland_amount'], $errors['sea_amount']) && ! Decimal::isPositive(Decimal::add($amounts['inland'], $amounts['sea']))) {
            $errors['sea_amount'] = __('Type the inland transport, the sea freight or both.');
        }
        $date = function (string $key) use ($data, &$errors): ?CarbonImmutable {
            if (! filled($data[$key] ?? null)) {
                return null;
            }
            try {
                return CarbonImmutable::parse((string) $data[$key])->startOfDay();
            } catch (\Throwable) {
                $errors[$key] = __('Type a date.');

                return null;
            }
        };
        $received = $date('received_on') ?? CarbonImmutable::today();
        if ($received->isFuture()) {
            $errors['received_on'] = __('The date cannot be in the future.');
        }
        $validUntil = $date('valid_until');
        if ($validUntil !== null && $validUntil->lt($received)) {
            $errors['valid_until'] = __('Valid until is on or after the day the quote came.');
        }
        $sailing = $date('sailing_on');
        $transit = filled($data['transit_days'] ?? null) ? filter_var($data['transit_days'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 365]]) : null;
        if ($transit === false) {
            $errors['transit_days'] = __('Type the days at sea, from 0 to 365.');
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'agent_id' => $agent->id,
            'inland_amount' => $amounts['inland'], 'inland_currency' => $amounts['inland_currency'],
            'sea_amount' => $amounts['sea'], 'sea_currency' => $amounts['sea_currency'],
            'received_on' => $received->toDateString(), 'valid_until' => $validUntil?->toDateString(),
            'transit_days' => $transit, 'sailing_on' => $sailing?->toDateString(),
            'note' => filled($data['note'] ?? null) ? mb_substr(trim((string) $data['note']), 0, 2000) : null,
        ];
    }

    /** @return array<string, string|null> */
    private function snapshot(FreightRequest $request): array
    {
        $out = [];
        foreach (self::REQUEST_FIELDS as $field) {
            $v = $request->getAttribute($field);
            $out[$field] = $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : ($v === null ? null : (string) $v);
        }

        return $out;
    }

    private function locked(FreightRequest $request): FreightRequest
    {
        return FreightRequest::query()->lockForUpdate()->findOrFail($request->id);
    }

    private function authorize(User $by): void
    {
        if (! $by->can('containers.edit')) {
            throw new AuthorizationException(__('You may not do this.'));
        }
    }

    private function write(callable $write): mixed
    {
        try {
            return DB::transaction($write);
        } catch (QueryException $e) {
            if (in_array($e->getCode(), ['23514', '23001', 'P0001'], true)) {
                throw ValidationException::withMessages(['request' => Refusal::message($e)]);
            }
            throw $e;
        }
    }
}
