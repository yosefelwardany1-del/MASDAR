@extends('layouts.app')

@section('title', __('Order board'))

{{-- S7 section 4: every client order (a PI issued, accepted or confirmed) with the stage it has
     reached; done, in progress or needs action; search, quick filters, Excel export. --}}
@php
    use App\Services\Orders\OrderBoard;
    use App\Services\ProformaInvoices\PiAmounts;

    $board = app(OrderBoard::class);
    $query = array_filter($filters, fn ($v) => $v !== null && $v !== '');
    $url = fn (array $change) => route('orders.board', array_filter($change + $query, fn ($v) => $v !== null && $v !== ''));
    $tones = [OrderBoard::DONE => ['done', __('Done')], OrderBoard::ACTION => ['late', __('Needs action')], OrderBoard::PROGRESS => ['info', __('In progress')]];
    $filtered = $query !== [];
@endphp

@section('content')
<x-page-header :title="__('Order board')" :subtitle="__('Each client order and the stage it has reached: what is done, what is moving and what needs action.')">
    <x-slot:actions>
        <a href="{{ $url(['export' => 'xlsx', 'page' => null]) }}" class="btn btn-light"><i class="bi bi-file-earmark-excel" aria-hidden="true"></i>{{ __('Export to Excel') }}</a>
        <a href="{{ route('exceptions.index') }}" class="btn btn-light"><i class="bi bi-shield-exclamation" aria-hidden="true"></i>{{ __('Exceptions report') }}</a>
        <a href="{{ route('proforma-invoices.index') }}" class="btn btn-light"><i class="bi bi-receipt" aria-hidden="true"></i>{{ __('Proforma invoices (PI)') }}</a>
    </x-slot:actions>
</x-page-header>

<nav class="app-doc-chips" aria-label="{{ __('Stage') }}">
    <a href="{{ $url(['stage' => null, 'page' => null]) }}" class="app-doc-chip {{ $filters['stage'] ? '' : 'is-active' }}" @unless($filters['stage']) aria-current="page" @endunless>{{ __('All stages') }} <span class="app-num">{{ array_sum($stageCounts) }}</span></a>
    @foreach($stageCounts as $stage => $count)
        <a href="{{ $url(['stage' => $stage, 'page' => null]) }}" class="app-doc-chip {{ $filters['stage'] === $stage ? 'is-active' : '' }}" @if($filters['stage'] === $stage) aria-current="page" @endif>{{ $board->stageLabel($stage) }} <span class="app-num">{{ $count }}</span></a>
    @endforeach
    <a href="{{ $url(['tone' => $filters['tone'] === OrderBoard::ACTION ? null : OrderBoard::ACTION, 'page' => null]) }}" class="app-doc-chip {{ $filters['tone'] === OrderBoard::ACTION ? 'is-active' : '' }}">
        <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>{{ __('Needs action') }} <span class="app-num">{{ $actionCount }}</span></a>
</nav>

<form method="GET" class="d-flex flex-wrap gap-2 mb-3" role="search">
    @foreach(['stage', 'tone'] as $keep)@if($filters[$keep])<input type="hidden" name="{{ $keep }}" value="{{ $filters[$keep] }}">@endif @endforeach
    <div class="app-doc-search">
        <i class="bi bi-search" aria-hidden="true"></i>
        <label class="visually-hidden" for="ob-search">{{ __('Search by PI, PO or client') }}</label>
        <input type="search" id="ob-search" name="search" value="{{ $filters['search'] }}" class="form-control" placeholder="{{ __('Search by PI, PO or client') }}">
    </div>
    <label class="visually-hidden" for="ob-client">{{ __('Client') }}</label>
    <select id="ob-client" name="client" class="form-select app-doc-filter" onchange="this.form.submit()">
        <option value="">{{ __('All clients') }}</option>
        @foreach($clients as $client)<option value="{{ $client->id }}" @selected($filters['client'] === $client->id)>{{ $client->name }}</option>@endforeach
    </select>
    @if($managers->isNotEmpty())
        <label class="visually-hidden" for="ob-manager">{{ __('Account manager') }}</label>
        <select id="ob-manager" name="manager" class="form-select app-doc-filter" onchange="this.form.submit()">
            <option value="">{{ __('All account managers') }}</option>
            @foreach($managers as $manager)<option value="{{ $manager->id }}" @selected($filters['manager'] === $manager->id)>{{ $manager->name }}</option>@endforeach
        </select>
    @endif
    <button class="btn btn-light"><i class="bi bi-funnel" aria-hidden="true"></i>{{ __('Search') }}</button>
    @if($filtered)<a href="{{ route('orders.board') }}" class="btn btn-link"><i class="bi bi-x-lg" aria-hidden="true"></i>{{ __('Clear filters') }}</a>@endif
</form>

<div class="app-card">
    @if($rows->isEmpty())
        <x-empty icon="kanban" :title="__('No orders here.')" :text="$filtered ? __('Nothing matches these filters. Clear them to see every order.') : __('An order appears here once its PI is issued.')" />
    @else
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0 app-doc-list">
                <thead><tr>
                    <th scope="col">{{ __('PI number') }}</th><th scope="col">{{ __('Client') }}</th><th scope="col">{{ __('Stage') }}</th>
                    <th scope="col">{{ __('State') }}</th><th scope="col" class="text-end">{{ __('Cartons') }}</th><th scope="col">{{ __('ETA') }}</th>
                    <th scope="col" class="text-end">{{ __('Paid') }}</th>
                </tr></thead>
                <tbody>
                @foreach($rows as $row)
                    @php [$tone, $word] = $tones[$row->tone]; @endphp
                    <tr>
                        <td><a href="{{ route('proforma-invoices.show', $row->pi) }}#order-status" class="app-doc-list__ref"><span class="app-ltr">{{ $row->reference }}</span></a></td>
                        <td class="app-doc-list__client"><bdi>{{ $row->client?->name }}</bdi>
                            @if($row->client?->accountManager)<div class="app-doc-list__sub">{{ $row->client->accountManager->name }}</div>@endif</td>
                        <td>{{ $board->stageLabel($row->stage) }}
                            @if($row->since)<div class="app-doc-list__sub app-num">{{ __('since :date', ['date' => $row->since->toDateString()]) }}</div>@endif</td>
                        <td><x-status :tone="$tone">{{ $word }}</x-status>
                            @foreach($row->holds as $hold)<div class="small text-danger">{{ $hold }}</div>@endforeach</td>
                        <td class="app-num text-end text-nowrap small">
                            {{ __(':received received · :loaded loaded of :ordered', ['received' => $row->received, 'loaded' => $row->loaded, 'ordered' => $row->ordered]) }}
                            @if($row->ordered > 0)<x-progress :value="(float) $row->loaded" :max="(float) $row->ordered" :tone="$row->loaded >= $row->ordered ? 'done' : 'primary'" thin :label="__('Loaded against ordered')" class="app-doc-list__bar" />@endif
                        </td>
                        <td class="app-num text-nowrap">{{ $row->eta ? substr($row->eta, 0, 10) : '—' }}</td>
                        <td class="app-num text-end text-nowrap">{{ PiAmounts::money($row->paid, $row->currency) }}
                            <div class="app-doc-list__sub">{{ __('of :total', ['total' => PiAmounts::money($row->total, $row->currency)]) }}</div></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
    @if($rows->hasPages())<div class="p-3 border-top">{{ $rows->links() }}</div>@endif
</div>
@endsection
