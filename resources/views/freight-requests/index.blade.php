@extends('layouts.app')

@section('title', __('Freight requests'))

@section('content')
@php use App\Models\FreightRequest; use App\Services\Accounting\Decimal; @endphp
<x-page-header :title="__('Freight requests')" :subtitle="__('Ask shipping agents for the inland transport and the sea freight, compare them, and send the client the offers with the day their goods are all in.')" :back="route('containers.index')" :back-label="__('Containers')">
    @can('containers.edit')
        <x-slot:actions><a href="{{ route('freight-requests.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('New freight request') }}</a></x-slot:actions>
    @endcan
</x-page-header>

<nav class="app-doc-chips mb-3" aria-label="{{ __('Status') }}">
    @foreach(['live' => __('Open'), 'open' => FreightRequest::statusLabel('open'), 'offered' => FreightRequest::statusLabel('offered'), 'confirmed' => FreightRequest::statusLabel('confirmed'), 'cancelled' => FreightRequest::statusLabel('cancelled'), 'all' => __('All')] as $value => $label)
        <a class="app-doc-chip {{ $status === $value ? 'is-active' : '' }}" href="{{ route('freight-requests.index', ['status' => $value]) }}" @if($status === $value) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>

@if($requests->isEmpty())
    <div class="app-card"><x-empty icon="truck" :title="__('No freight requests here.')" :text="__('When a client\'s goods are nearly ready, ask the shipping agents for their prices here.')" /></div>
@else
    <x-section :title="__('Requests')" icon="truck" flush>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr>
                    <th scope="col">{{ __('Request') }}</th><th scope="col">{{ __('Client') }}</th><th scope="col">{{ __('Containers') }}</th>
                    <th scope="col">{{ __('Route') }}</th><th scope="col">{{ __('Goods all in by') }}</th><th scope="col" class="text-end">{{ __('Quotes') }}</th>
                    <th scope="col">{{ __('Chosen') }}</th><th scope="col">{{ __('Status') }}</th>
                </tr></thead>
                <tbody>
                @foreach($requests as $r)
                    <tr>
                        <td><a href="{{ route('freight-requests.show', $r) }}" class="fw-semibold app-ltr">{{ $r->number }}</a></td>
                        <td><bdi>{{ $r->client?->name }}</bdi></td>
                        <td><span class="app-num">{{ $r->containers }}</span> × {{ $typeLabel($r->container_type) }}</td>
                        <td>{{ $r->port_of_loading ? $portLabel($r->port_of_loading).' → ' : '' }}{{ $portLabel($r->port_of_discharge) }}</td>
                        <td><span class="app-num">{{ $r->ready_on->format('Y-m-d') }}</span></td>
                        <td class="text-end"><span class="app-num">{{ $r->quotes_count }}</span></td>
                        <td>@if($r->chosenOffer)<bdi>{{ $r->chosenOffer->quote?->agent?->name }}</bdi> <span class="app-num small text-muted">{{ Decimal::format((string) $r->chosenOffer->price) }} {{ $r->chosenOffer->currency }}</span>@else — @endif</td>
                        <td><x-status :tone="FreightRequest::statusTone($r->status)">{{ FreightRequest::statusLabel($r->status) }}</x-status></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </x-section>
    <div class="mt-3">{{ $requests->links() }}</div>
@endif
@endsection
