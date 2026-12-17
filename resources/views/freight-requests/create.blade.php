@extends('layouts.app')

@section('title', __('New freight request'))

@section('content')
@php use App\Services\Accounting\Decimal; @endphp
<x-page-header :title="__('New freight request')" :back="route('freight-requests.index')" :back-label="__('Freight requests')" :subtitle="__('What the agents quote on; their prices are recorded on the next page.')" />

@if($goods)
    <div class="row g-3 mb-3">
        <div class="col-6 col-lg-3"><x-kpi :label="__('Still to ship')" :value="Decimal::format($goods['cbm'], 2).' '.__('CBM')" icon="box-seam" :hint="Decimal::format($goods['kg'], 0).' '.__('KG')" /></div>
        <div class="col-6 col-lg-3"><x-kpi :label="__('Already in our warehouse')" :value="Decimal::format($goods['in_warehouse_cbm'], 2).' '.__('CBM')" icon="building" /></div>
        <div class="col-6 col-lg-3"><x-kpi :label="__('Order contracts')" :value="$goods['orders']" icon="file-earmark-text" /></div>
        <div class="col-6 col-lg-3"><x-kpi :label="__('Goods all in by')" :value="$goods['ready_on'] ?? '—'" icon="calendar-check" tone="gold" /></div>
    </div>
    @if($goods['undated'] !== [])
        <div class="alert alert-warning">{{ __('No delivery date yet on :orders: the day all goods are in is a guess until they have one.', ['orders' => implode(', ', $goods['undated'])]) }}</div>
    @endif
@endif

<form method="POST" action="{{ route('freight-requests.store') }}" class="app-form">
    @csrf
    <x-section :title="__('What is asked')" icon="truck">@include('freight-requests._form')</x-section>
    <x-section :title="__('Ask these agents')" icon="send" class="mt-3" :subtitle="__('Each gets a notice in their language, to send by WhatsApp or email. More can be asked later.')">
        @if($agents->isEmpty())
            <p class="text-muted mb-0">{{ __('No shipping agents yet: add them under Shipping agents.') }}</p>
        @else
            <div class="d-flex flex-wrap gap-3">
                @foreach($agents as $a)
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="agent_ids[]" value="{{ $a->id }}" id="agent-{{ $a->id }}" @checked(in_array($a->id, array_map('intval', (array) old('agent_ids', [])), true))>
                        <label class="form-check-label" for="agent-{{ $a->id }}"><bdi>{{ $a->name }}</bdi></label>
                    </div>
                @endforeach
            </div>
            @error('agent_ids')<div class="text-danger small mt-2">{{ $message }}</div>@enderror
        @endif
    </x-section>
    <div class="mt-3"><button class="btn btn-primary"><i class="bi bi-send" aria-hidden="true"></i>{{ __('Open the request') }}</button></div>
</form>
@endsection
