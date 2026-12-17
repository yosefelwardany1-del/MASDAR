@extends('layouts.app')

@php
    use App\Models\FreightRequest;
    use App\Models\PartyNotice;
    use App\Services\Accounting\Decimal;
    $canEdit = Gate::allows('containers.edit');
    $decided = $freight->isDecided();
    $money = fn ($x) => $x === null ? '—' : Decimal::format((string) $x, 2);
    $noticeState = fn (PartyNotice $n) => $n->sent_at ? ['success', __('Sent')] : ($n->cancelled_at ? ['neutral', __('Cancelled')] : ['warning', __('To send')]);
    $capCbm = $capacity['cbm'] !== null ? bcmul($capacity['cbm'], (string) $freight->containers, 4) : null;
    $capKg = $capacity['kg'] !== null ? bcmul($capacity['kg'], (string) $freight->containers, 4) : null;
    $pct = fn ($used, $cap) => $used !== null && $cap !== null && Decimal::isPositive($cap) ? (int) round((float) bcdiv(bcmul((string) $used, '100', 4), $cap, 4)) : null;
    $best = $rows->firstWhere('best', true);
    $live = $rows->reject(fn ($r) => $r['quote']->isWithdrawn());
    $latest = $rounds->get($latestRound, collect());
@endphp

@section('title', $freight->number)

@section('content')
<x-page-header :title="$freight->number" :subtitle="$freight->client->name" :back="route('freight-requests.index')" :back-label="__('Freight requests')">
    <x-slot:meta><x-status :tone="FreightRequest::statusTone($freight->status)">{{ FreightRequest::statusLabel($freight->status) }}</x-status></x-slot:meta>
    @if($canEdit && $freight->status === 'confirmed' && ! $freight->shipment_id)
        <x-slot:actions>
            <form method="POST" action="{{ route('freight-requests.book', $freight) }}">@csrf<button class="btn btn-primary"><i class="bi bi-calendar-plus" aria-hidden="true"></i>{{ __('Open the shipment with this agent') }}</button></form>
        </x-slot:actions>
    @endif
</x-page-header>

@error('request')<div class="alert alert-danger">{{ $message }}</div>@enderror

@if($freight->status === 'confirmed')
    <div class="alert alert-success d-flex flex-wrap gap-2 align-items-center">
        <i class="bi bi-check2-circle" aria-hidden="true"></i>
        <div>
            {{ __('The client chose option :label: :price :currency with :agent, on :date (:contact).', [
                'label' => $freight->chosenOffer->label, 'price' => $money($freight->chosenOffer->price), 'currency' => $freight->chosenOffer->currency,
                'agent' => $freight->chosenOffer->quote->agent->name, 'date' => $freight->confirmed_on->format('Y-m-d'), 'contact' => $freight->confirmed_contact,
            ]) }}
            @if($freight->shipment)
                {{ __('Shipment') }} <a href="{{ route('shipments.show', $freight->shipment) }}" class="app-ltr fw-semibold">{{ $freight->shipment->number }}</a>.
            @endif
        </div>
    </div>
@elseif($freight->status === 'cancelled')
    <div class="alert alert-secondary">{{ __('Cancelled by :name on :date: :reason', ['name' => $freight->decider?->name ?? '—', 'date' => $freight->decided_at?->format('Y-m-d'), 'reason' => $freight->cancel_reason]) }}</div>
@endif

<div class="row g-3 mb-3">
    <div class="col-lg-8">
        <x-section :title="__('What is asked')" icon="truck">
            <x-detail-list :cols="3" :items="[
                __('Containers') => $freight->containers.' × '.$typeLabel($freight->container_type),
                __('Port of loading') => $freight->port_of_loading ? $portLabel($freight->port_of_loading) : __('Any port in China'),
                __('Port of discharge') => $portLabel($freight->port_of_discharge),
                __('Goods all in by') => $freight->ready_on->format('Y-m-d'),
                __('CBM') => $freight->cbm !== null ? Decimal::format((string) $freight->cbm, 2) : null,
                __('KG') => $freight->kg !== null ? Decimal::format((string) $freight->kg, 0) : null,
                __('Opened by') => $freight->creator?->name,
            ]" />
            @if($freight->notes)<p class="mt-3 mb-0" dir="auto">{{ $freight->notes }}</p>@endif
            @if($canEdit && $freight->status === 'open')
                <details class="mt-3" @if($errors->hasAny(['client_id', 'container_type', 'containers', 'port_of_loading', 'port_of_discharge', 'ready_on', 'cbm', 'kg'])) open @endif>
                    <summary class="btn btn-sm btn-light">{{ __('Change what is asked') }}</summary>
                    <form method="POST" action="{{ route('freight-requests.update', $freight) }}" class="app-form mt-3">
                        @csrf @method('PUT')
                        @include('freight-requests._form')
                        <div class="mt-3"><button class="btn btn-light"><i class="bi bi-check2" aria-hidden="true"></i>{{ __('Save') }}</button></div>
                    </form>
                </details>
            @endif
        </x-section>
    </div>
    <div class="col-lg-4">
        <div class="d-flex flex-column gap-3 h-100">
            <x-section :title="__('Fill')" icon="speedometer2">
                @if($capCbm !== null || $capKg !== null)
                    @foreach([[__('CBM'), $freight->cbm, $capCbm, 2], [__('KG'), $freight->kg, $capKg, 0]] as [$label, $used, $cap, $dp])
                        @if($cap !== null)
                            @php $p = $pct($used, $cap); @endphp
                            <div class="mb-2">
                                <div class="d-flex justify-content-between small"><span>{{ $label }}</span><span class="app-num">{{ $used !== null ? Decimal::format((string) $used, $dp) : '—' }} / {{ Decimal::format($cap, $dp) }}</span></div>
                                <x-progress :value="$p ?? 0" :tone="($p ?? 0) > 100 ? 'late' : (($p ?? 0) >= 90 ? 'due' : 'done')" thin :sr-label="$label" />
                            </div>
                        @endif
                    @endforeach
                    @if($needed !== null && $needed > $freight->containers)
                        <div class="text-danger small"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> {{ __('The goods need :n containers of this type.', ['n' => $needed]) }}</div>
                    @endif
                @else
                    <p class="text-muted small mb-0">{{ __('This container type has no volume or weight limit on the list.') }}</p>
                @endif
                <p class="small text-muted mt-2 mb-0">{{ __('Now still to ship for this client: :cbm CBM, :kg KG.', ['cbm' => Decimal::format($goods['cbm'], 2), 'kg' => Decimal::format($goods['kg'], 0)]) }}</p>
            </x-section>
            @if($best)
                <x-kpi :label="__('Best price')" :value="$money($best['total']).' '.$book" icon="award" tone="gold" :hint="$best['quote']->agent->name" />
            @endif
        </div>
    </div>
</div>

<x-section :title="__('Agents asked')" icon="send" flush class="mb-3">
    @if($asked->isEmpty())
        <p class="p-3 mb-0 text-muted">{{ __('No agent asked yet.') }}</p>
    @else
        <ul class="list-group list-group-flush">
            @foreach($asked as $n)
                @php [$tone, $label] = $noticeState($n); @endphp
                <li class="list-group-item d-flex flex-wrap gap-2 align-items-center">
                    <bdi class="fw-semibold">{{ $n->party->name }}</bdi>
                    <x-status :tone="$tone">{{ $label }}</x-status>
                    @if($n->isOpen() && Gate::allows('notices.view'))<a href="{{ route('notices.index') }}#notice-{{ $n->id }}" class="small ms-auto">{{ __('Send it') }}</a>@endif
                </li>
            @endforeach
        </ul>
    @endif
    @if($canEdit && ! $decided && $otherAgents->isNotEmpty())
        <form method="POST" action="{{ route('freight-requests.ask', $freight) }}" class="p-3 border-top d-flex flex-wrap gap-3 align-items-center">
            @csrf
            <span class="small text-muted">{{ __('Ask more agents:') }}</span>
            @foreach($otherAgents as $a)
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" name="agent_ids[]" value="{{ $a->id }}" id="ask-{{ $a->id }}">
                    <label class="form-check-label" for="ask-{{ $a->id }}"><bdi>{{ $a->name }}</bdi></label>
                </div>
            @endforeach
            <button class="btn btn-sm btn-light"><i class="bi bi-send" aria-hidden="true"></i>{{ __('Ask') }}</button>
            @error('agent_ids')<div class="text-danger small w-100">{{ $message }}</div>@enderror
        </form>
    @endif
</x-section>

<x-section :title="__('Quotes compared')" icon="list-ol" flush id="quotes" class="mb-3" :subtitle="__('Inland transport and sea freight in :book at the latest rate; the cheapest valid quote is marked.', ['book' => $book])">
    <div class="table-responsive">
        <table class="table align-middle mb-0">
            <thead><tr>
                <th scope="col">{{ __('Agent') }}</th>
                <th scope="col" class="text-end">{{ __('Inland transport') }}</th>
                <th scope="col" class="text-end">{{ __('Sea freight') }}</th>
                <th scope="col" class="text-end">{{ __('Total in :book', ['book' => $book]) }}</th>
                <th scope="col" class="text-end">{{ __('Days at sea') }}</th>
                <th scope="col">{{ __('Sailing') }}</th>
                <th scope="col">{{ __('Valid until') }}</th>
                <th scope="col"><span class="visually-hidden">{{ __('Actions') }}</span></th>
            </tr></thead>
            <tbody>
            @forelse($rows as $row)
                @php $q = $row['quote']; @endphp
                <tr class="{{ $q->isWithdrawn() ? 'text-muted' : ($row['best'] ? 'table-success' : '') }}">
                    <td>
                        <bdi class="fw-semibold">{{ $q->agent->name }}</bdi>
                        @if($row['best'])<x-status tone="success" icon="award">{{ __('Best price') }}</x-status>@endif
                        @if($q->isWithdrawn())<x-status tone="neutral">{{ __('Withdrawn') }}</x-status><div class="small">{{ $q->withdraw_reason }}</div>@endif
                        @if($q->note)<div class="small text-muted" dir="auto">{{ $q->note }}</div>@endif
                    </td>
                    <td class="text-end app-num">{{ $money($q->inland_amount) }} {{ $q->inland_currency }}</td>
                    <td class="text-end app-num">{{ $money($q->sea_amount) }} {{ $q->sea_currency }}</td>
                    <td class="text-end app-num fw-semibold">
                        @if($row['total'] !== null){{ $money($row['total']) }}@else<span class="small text-danger">{{ __('No :currency rate', ['currency' => $row['missing']]) }}</span>@endif
                    </td>
                    <td class="text-end app-num">{{ $q->transit_days ?? '—' }}</td>
                    <td class="app-num">{{ $q->sailing_on?->format('Y-m-d') ?? '—' }}</td>
                    <td class="app-num">
                        {{ $q->valid_until?->format('Y-m-d') ?? '—' }}
                        @if(! $row['valid'])<x-status tone="danger">{{ __('Expired') }}</x-status>@endif
                    </td>
                    <td class="text-end">
                        @if($canEdit && ! $decided && ! $q->isWithdrawn())
                            <details>
                                <summary class="btn btn-sm btn-light">{{ __('Withdraw') }}</summary>
                                <form method="POST" action="{{ route('freight-quotes.withdraw', $q) }}" class="d-flex gap-2 mt-2">
                                    @csrf
                                    <input name="reason" class="form-control form-control-sm" placeholder="{{ __('Why') }}" required aria-label="{{ __('Why') }}">
                                    <button class="btn btn-sm btn-light text-danger">{{ __('Withdraw') }}</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8"><x-empty icon="hourglass" :title="__('No quotes yet.')" :text="__('Record each agent\'s price as it comes in.')" /></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @error('reason')<div class="text-danger small p-3">{{ $message }}</div>@enderror

    @if($canEdit && ! $decided)
        @php $quoteFields = ['agent_id', 'inland_amount', 'inland_currency', 'sea_amount', 'sea_currency', 'received_on', 'valid_until', 'transit_days', 'sailing_on']; @endphp
        <details class="border-top p-3" @if(old('_form') === 'quote' || $errors->hasAny($quoteFields)) open @endif>
            <summary class="btn btn-sm btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('Record a quote') }}</summary>
            <form method="POST" action="{{ route('freight-requests.quotes.store', $freight) }}" class="app-form mt-3">
                @csrf
                <input type="hidden" name="_form" value="quote">
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label" for="agent_id">{{ __('Agent') }}</label>
                        <select id="agent_id" name="agent_id" class="form-select @error('agent_id') is-invalid @enderror" required>
                            <option value="">{{ __('Choose…') }}</option>
                            @foreach($agents as $a)<option value="{{ $a->id }}" @selected((int) old('agent_id') === $a->id)>{{ $a->name }}</option>@endforeach
                        </select>
                        @error('agent_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @foreach(['inland' => __('Inland transport'), 'sea' => __('Sea freight')] as $part => $label)
                        <div class="col-6 col-md-2">
                            <label class="form-label" for="{{ $part }}_amount">{{ $label }}</label>
                            <input id="{{ $part }}_amount" name="{{ $part }}_amount" inputmode="decimal" value="{{ old($part.'_amount') }}" class="form-control @error($part.'_amount') is-invalid @enderror">
                            @error($part.'_amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-6 col-md-2">
                            <label class="form-label" for="{{ $part }}_currency">{{ __('Currency') }}</label>
                            <select id="{{ $part }}_currency" name="{{ $part }}_currency" class="form-select @error($part.'_currency') is-invalid @enderror">
                                @foreach($currencies as $code => $l)<option value="{{ $code }}" @selected(old($part.'_currency', $part === 'inland' ? 'CNY' : 'USD') === $code)>{{ $code }}</option>@endforeach
                            </select>
                            @error($part.'_currency')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    @endforeach
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="received_on">{{ __('Received on') }}</label>
                        <input id="received_on" type="date" name="received_on" value="{{ old('received_on', today()->toDateString()) }}" class="form-control @error('received_on') is-invalid @enderror">
                        @error('received_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="valid_until">{{ __('Valid until') }}</label>
                        <input id="valid_until" type="date" name="valid_until" value="{{ old('valid_until') }}" class="form-control @error('valid_until') is-invalid @enderror">
                        @error('valid_until')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="sailing_on">{{ __('Sailing') }}</label>
                        <input id="sailing_on" type="date" name="sailing_on" value="{{ old('sailing_on') }}" class="form-control @error('sailing_on') is-invalid @enderror">
                        @error('sailing_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-6 col-md-3">
                        <label class="form-label" for="transit_days">{{ __('Days at sea') }}</label>
                        <input id="transit_days" type="number" min="0" max="365" name="transit_days" value="{{ old('transit_days') }}" class="form-control @error('transit_days') is-invalid @enderror">
                        @error('transit_days')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="note">{{ __('Note') }}</label>
                        <input id="note" name="note" value="{{ old('note') }}" class="form-control" dir="auto">
                    </div>
                </div>
                <div class="mt-3"><button class="btn btn-primary"><i class="bi bi-check2" aria-hidden="true"></i>{{ __('Record the quote') }}</button></div>
            </form>
        </details>
    @endif
</x-section>

<x-section :title="__('Offers to the client')" icon="chat-square-text" flush id="offers" class="mb-3">
    @if($canEdit && ! $decided && $live->isNotEmpty())
        <form method="POST" action="{{ route('freight-requests.offer', $freight) }}" class="p-3">
            @csrf
            <p class="small text-muted">{{ __('Tick the quotes to offer and type the client\'s price for each. They go as options A, B … cheapest first, without the agents\' names, with the day all the goods are in.') }}</p>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-2">
                    <thead><tr><th scope="col">{{ __('Offer') }}</th><th scope="col">{{ __('Agent') }}</th><th scope="col">{{ __('Price for the client') }}</th><th scope="col">{{ __('Currency') }}</th></tr></thead>
                    <tbody>
                    @foreach($live as $row)
                        @php
                            $q = $row['quote'];
                            $same = $q->inland_currency === $q->sea_currency;
                            $defaultPrice = $same ? Decimal::round(Decimal::add((string) $q->inland_amount, (string) $q->sea_amount), 2) : ($row['total'] !== null ? Decimal::round($row['total'], 2) : '');
                            $defaultCurrency = $same ? $q->sea_currency : $book;
                            $plain = fn ($x) => $x === '' ? '' : (rtrim(rtrim((string) $x, '0'), '.') ?: '0');
                        @endphp
                        <tr>
                            <td><input class="form-check-input" type="checkbox" name="offers[{{ $q->id }}][send]" value="1" id="offer-{{ $q->id }}" @checked(old('offers.'.$q->id.'.send', $row['valid'] ? '1' : null)) aria-label="{{ __('Offer :agent', ['agent' => $q->agent->name]) }}"></td>
                            <td><label for="offer-{{ $q->id }}"><bdi>{{ $q->agent->name }}</bdi></label>@unless($row['valid']) <x-status tone="danger">{{ __('Expired') }}</x-status>@endunless</td>
                            <td>
                                <input name="offers[{{ $q->id }}][price]" inputmode="decimal" value="{{ old('offers.'.$q->id.'.price', $plain($defaultPrice)) }}" class="form-control form-control-sm @error('offers.'.$q->id.'.price') is-invalid @enderror" aria-label="{{ __('Price for the client') }}">
                                @error('offers.'.$q->id.'.price')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </td>
                            <td>
                                <select name="offers[{{ $q->id }}][currency]" class="form-select form-select-sm" aria-label="{{ __('Currency') }}">
                                    @foreach($currencies as $code => $l)<option value="{{ $code }}" @selected(old('offers.'.$q->id.'.currency', $defaultCurrency) === $code)>{{ $code }}</option>@endforeach
                                </select>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @error('offers')<div class="text-danger small mb-2">{{ $message }}</div>@enderror
            <button class="btn btn-primary"><i class="bi bi-send" aria-hidden="true"></i>{{ $latestRound > 0 ? __('Send new offers') : __('Send the offers') }}</button>
        </form>
    @endif

    @foreach($rounds as $round => $offers)
        @php $notice = $sent->first(fn ($n) => str_ends_with((string) $n->dedupe_key, ':'.$round)); @endphp
        <div class="p-3 border-top {{ $round === $latestRound ? '' : 'text-muted' }}">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                <strong>{{ __('Round :n', ['n' => $round]) }}</strong>
                <span class="small app-num">{{ $offers->first()->created_at->format('Y-m-d H:i') }}</span>
                @if($notice)
                    @php [$tone, $label] = $noticeState($notice); @endphp
                    <x-status :tone="$tone">{{ $label }}</x-status>
                    @if($notice->isOpen() && Gate::allows('notices.view'))<a href="{{ route('notices.index') }}#notice-{{ $notice->id }}" class="small">{{ __('Send it') }}</a>@endif
                @endif
            </div>
            <ul class="mb-0">
                @foreach($offers as $o)
                    <li>
                        <strong>{{ $o->label }}</strong> · <span class="app-num">{{ $money($o->price) }} {{ $o->currency }}</span>
                        · <bdi>{{ $o->quote->agent->name }}</bdi>
                        @if($freight->chosen_offer_id === $o->id)<x-status tone="success">{{ __('Chosen') }}</x-status>@endif
                        @if($o->quote->isWithdrawn())<x-status tone="neutral">{{ __('Withdrawn') }}</x-status>@endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach

    @if($rounds->isEmpty() && ($decided || ! $canEdit || $live->isEmpty()))
        <p class="p-3 mb-0 text-muted">{{ __('No offers sent yet.') }}</p>
    @endif
</x-section>

@if($canEdit && $freight->status === 'offered')
    <x-section :title="__('The client\'s choice')" icon="hand-thumbs-up" id="choice" class="mb-3">
        <form method="POST" action="{{ route('freight-requests.confirm', $freight) }}" class="app-form">
            @csrf
            <div class="row g-3">
                <div class="col-md-4">
                    <span class="form-label d-block">{{ __('Option chosen') }}</span>
                    @foreach($latest as $o)
                        <div class="form-check">
                            <input class="form-check-input @error('offer_id') is-invalid @enderror" type="radio" name="offer_id" value="{{ $o->id }}" id="choose-{{ $o->id }}" @checked((int) old('offer_id') === $o->id) @disabled($o->quote->isWithdrawn())>
                            <label class="form-check-label" for="choose-{{ $o->id }}"><strong>{{ $o->label }}</strong> · <span class="app-num">{{ $money($o->price) }} {{ $o->currency }}</span> · <bdi>{{ $o->quote->agent->name }}</bdi></label>
                        </div>
                    @endforeach
                    @error('offer_id')<div class="text-danger small">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-5">
                    <label class="form-label" for="contact">{{ __('Who agreed, and how') }}</label>
                    <input id="contact" name="contact" value="{{ old('contact') }}" class="form-control @error('contact') is-invalid @enderror" dir="auto" required>
                    @error('contact')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="confirmed_on">{{ __('Date') }}</label>
                    <input id="confirmed_on" type="date" name="confirmed_on" value="{{ old('confirmed_on', today()->toDateString()) }}" class="form-control @error('confirmed_on') is-invalid @enderror">
                    @error('confirmed_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                <div class="col-12">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="book" value="1" id="book" @checked(old('book', '1'))>
                        <label class="form-check-label" for="book">{{ __('Open the shipment with this agent and the request\'s ports') }}</label>
                    </div>
                </div>
            </div>
            <div class="mt-3"><button class="btn btn-primary"><i class="bi bi-check2-circle" aria-hidden="true"></i>{{ __('Record the client\'s choice') }}</button></div>
        </form>
    </x-section>
@endif

@if($canEdit && ! $decided)
    <details class="mb-3" @if($errors->has('reason') && old('_form') === 'cancel') open @endif>
        <summary class="btn btn-sm btn-light text-danger">{{ __('Cancel the request') }}</summary>
        <form method="POST" action="{{ route('freight-requests.cancel', $freight) }}" class="d-flex gap-2 mt-2" style="max-inline-size: 36rem">
            @csrf
            <input type="hidden" name="_form" value="cancel">
            <input name="reason" class="form-control @error('reason') is-invalid @enderror" placeholder="{{ __('Why') }}" aria-label="{{ __('Why') }}" required>
            <button class="btn btn-light text-danger">{{ __('Cancel the request') }}</button>
        </form>
        <div class="small text-muted mt-1">{{ __('The notices not sent yet are cancelled with it.') }}</div>
    </details>
@endif
@endsection
