@extends('layouts.app')

@section('title', $product->code.' · '.$product->name)

@php
    use Illuminate\Support\Facades\Gate;
    $n = fn ($value) => $value === null ? '—' : rtrim(rtrim((string) $value, '0'), '.');
    $money = fn ($amount, $currency) => $amount === null ? '—' : $n($amount).' '.($currencies[$currency] ?? $currency);
    $hasSize = $product->carton_length_cm !== null || $product->carton_width_cm !== null || $product->carton_height_cm !== null;
@endphp

@section('content')
<x-page-header :title="$product->name" :subtitle="$product->name_local" :back="route('products.index')" :back-label="__('Products')">
    <x-slot:meta>
        <span class="app-doc-code">{{ $product->code }}</span>
        @if($product->active)
            <span class="app-pill app-pill--done"><i class="bi bi-check-circle" aria-hidden="true"></i>{{ __('Active') }}</span>
        @else
            <span class="app-pill app-pill--skip"><i class="bi bi-slash-circle" aria-hidden="true"></i>{{ __('Inactive') }}</span>
        @endif
    </x-slot:meta>
    @can('products.edit')
        <x-slot:actions>
            <a href="{{ route('products.edit', $product) }}" class="btn btn-light"><i class="bi bi-pencil" aria-hidden="true"></i>{{ __('Edit') }}</a>
            @if($product->active)
                <form method="POST" action="{{ route('products.deactivate', $product) }}" onsubmit="return confirm(@js(__('Deactivate this product? It stays on every document that refers to it.')));">
                    @csrf<button class="btn btn-outline-danger"><i class="bi bi-slash-circle" aria-hidden="true"></i>{{ __('Deactivate') }}</button>
                </form>
            @else
                <form method="POST" action="{{ route('products.reactivate', $product) }}">
                    @csrf<button class="btn btn-light"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>{{ __('Reactivate') }}</button>
                </form>
            @endif
        </x-slot:actions>
    @endcan
</x-page-header>

<div class="app-product-page">
    <figure class="app-card app-product-page__photo">
        @if($product->photo)
            <a href="{{ route('products.photo', $product) }}" target="_blank" rel="noopener" title="{{ __('Open the photo') }}">
                <img src="{{ route('products.photo', $product) }}" alt="{{ $product->name }}" width="480" height="480">
            </a>
        @else
            <x-empty icon="image" :title="__('No photo yet.')" :text="__('A photo shows on every PI line of this product.')">
                @can('products.edit')
                    <x-slot:action><a href="{{ route('products.edit', $product) }}" class="btn btn-light btn-sm"><i class="bi bi-upload" aria-hidden="true"></i>{{ __('Add photo') }}</a></x-slot:action>
                @endcan
            </x-empty>
        @endif
    </figure>

    <div class="app-product-page__info">
        @if($product->description)
            <x-section :title="__('Description')" icon="card-text">
                <div class="app-product-page__desc" dir="auto">{!! nl2br(e($product->description)) !!}</div>
            </x-section>
        @endif

        <x-section :title="__('Carton')" icon="box-seam">
            <dl class="app-product-page__packing">
                <div><dt>{{ __('Unit') }}</dt><dd>{{ $units[$product->unit] ?? $product->unit }}</dd></div>
                <div><dt>{{ __('Quantity per carton') }}</dt><dd class="app-num">{{ $n($product->qty_per_carton) }}</dd></div>
                <div><dt>{{ __('Carton size (cm)') }}</dt><dd>@if($hasSize)<span class="app-num">{{ $n($product->carton_length_cm) }} × {{ $n($product->carton_width_cm) }} × {{ $n($product->carton_height_cm) }}</span>@else — @endif</dd></div>
                <div><dt>{{ __('CBM per carton') }}</dt><dd class="app-num">{{ $n($product->cbm_per_carton) }}</dd></div>
                <div><dt>{{ __('Gross KG per carton') }}</dt><dd class="app-num">{{ $n($product->kg_per_carton) }}</dd></div>
                <div><dt>{{ __('HS code') }}</dt><dd class="app-num">{{ $product->hs_code ?: '—' }}</dd></div>
            </dl>
        </x-section>

        <x-section :title="__('Prices')" icon="tags">
            <dl class="app-product-page__packing">
                <div><dt>{{ __('Sale price') }}</dt><dd class="app-num app-product-page__price">{{ $money($product->sale_price, $product->sale_currency) }}</dd></div>
            </dl>
            @if($canSeeSupplier)
                <div class="app-doc-internal mt-3">
                    <div class="app-doc-internal__label"><i class="bi bi-lock" aria-hidden="true"></i>{{ __('Supplier') }} · {{ __('Never printed on the PI.') }}</div>
                    <dl class="app-product-page__packing">
                        <div><dt>{{ __('Usual supplier') }}</dt>
                            <dd>
                                @if($product->supplier)
                                    @if(Gate::allows('suppliers.view'))<a href="{{ route('suppliers.show', $product->supplier) }}">{{ $product->supplier->name }}</a>@else{{ $product->supplier->name }}@endif
                                    <span class="app-doc-code">{{ $product->supplier->code }}</span>
                                @else — @endif
                            </dd></div>
                        <div><dt>{{ __('Supplier price') }}</dt><dd class="app-num" data-test="supplier-price">{{ $money($product->supplier_price, $product->supplier_currency) }}</dd></div>
                    </dl>
                </div>
            @endif
        </x-section>

        {{-- S7 (spec §5.10, 2.2): what the item needs, its SABER certificates and its archive. --}}
        <x-section :title="__('What the item needs')" icon="patch-check">
            <div class="d-flex flex-wrap gap-2">
                @php $needs = array_filter(\App\Models\Product::REQUIREMENTS, fn ($label, $field) => $product->{$field}, ARRAY_FILTER_USE_BOTH); @endphp
                @forelse($needs as $field => $label)
                    <x-status tone="info" icon="check2-square">{{ __($label) }}</x-status>
                @empty
                    <span class="text-muted small">{{ __('No certificate, sample, design or shipping marks needed.') }}</span>
                @endforelse
            </div>
        </x-section>

        <x-section :title="__('SABER product certificates (PC)')" icon="patch-check-fill" id="certificates" flush>
            @php
                $tones = ['valid' => ['done', 'Valid'], 'expiring' => ['due', 'Expiring soon'], 'expired' => ['late', 'Expired'], 'replaced' => ['skip', 'Replaced'], 'voided' => ['skip', 'Voided']];
            @endphp
            @if($certificates->isEmpty())
                <p class="text-muted small p-3 mb-0">{{ $product->needs_pc ? __('This item needs a PC and none is recorded yet.') : __('No certificate recorded.') }}</p>
            @else
                <div class="table-responsive">
                    <table class="table app-table mb-0">
                        <thead><tr>
                            <th>{{ __('Number') }}</th>
                            @if($canSeeSupplier)<th>{{ __('Factory') }}</th>@endif
                            <th>{{ __('Issuer') }}</th><th>{{ __('Issued on') }}</th><th>{{ __('Expires') }}</th><th>{{ __('Status') }}</th><th></th>
                        </tr></thead>
                        <tbody>
                            @foreach($certificates as $certificate)
                                @php [$tone, $word] = $tones[$certificateState($certificate)]; @endphp
                                <tr>
                                    <td class="app-num" dir="ltr">{{ $certificate->number }}</td>
                                    @if($canSeeSupplier)<td>{{ $certificate->supplier?->name ?? __('Any factory') }}</td>@endif
                                    <td>{{ $certificate->issuer ?: '—' }}</td>
                                    <td class="app-num">{{ $certificate->issued_on?->toDateString() ?? '—' }}</td>
                                    <td class="app-num">{{ $certificate->expires_on->toDateString() }}</td>
                                    <td>
                                        <x-status :tone="$tone">{{ __($word) }}</x-status>
                                        @if($certificate->voided_at)<div class="small text-muted">{{ $certificate->void_reason }}</div>@endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        @foreach($certificate->attachments as $scan)
                                            <a href="{{ route('attachments.download', $scan) }}" class="btn btn-sm btn-light" title="{{ __('Open the scan') }}"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i></a>
                                        @endforeach
                                        @can('products.edit')
                                            @if(! $certificate->voided_at)
                                                <details class="d-inline-block" @if($errors->hasBag('void_'.$certificate->id)) open @endif>
                                                    <summary class="btn btn-sm btn-light text-danger">{{ __('Void the certificate') }}</summary>
                                                    <form method="POST" action="{{ route('products.certificates.void', $certificate) }}" class="mt-2 d-flex gap-2">
                                                        @csrf
                                                        <input type="text" name="reason" class="form-control form-control-sm @error('reason', 'void_'.$certificate->id) is-invalid @enderror" placeholder="{{ __('Why is it void?') }}" required maxlength="500">
                                                        <button class="btn btn-sm btn-outline-danger">{{ __('Void the certificate') }}</button>
                                                        @error('reason', 'void_'.$certificate->id)<div class="invalid-feedback">{{ $message }}</div>@enderror
                                                    </form>
                                                </details>
                                            @endif
                                        @endcan
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @can('products.edit')
                <details class="app-section__body border-top" @if($errors->hasBag('certificate')) open @endif>
                    <summary class="fw-semibold">{{ __('Record a certificate') }}</summary>
                    <form method="POST" action="{{ route('products.certificates.store', $product) }}" enctype="multipart/form-data" class="row g-2 mt-1">
                        @csrf
                        @php $e = $errors->getBag('certificate'); @endphp
                        <div class="col-md-4">
                            <label class="form-label" for="c-number">{{ __('Certificate number') }}</label>
                            <input type="text" name="number" id="c-number" dir="ltr" class="form-control @if($e->has('number')) is-invalid @endif" value="{{ old('number') }}" required maxlength="100">
                            @if($e->has('number'))<div class="invalid-feedback">{{ $e->first('number') }}</div>@endif
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="c-issuer">{{ __('Issued by') }}</label>
                            <input type="text" name="issuer" id="c-issuer" class="form-control @if($e->has('issuer')) is-invalid @endif" value="{{ old('issuer') }}" maxlength="255">
                            @if($e->has('issuer'))<div class="invalid-feedback">{{ $e->first('issuer') }}</div>@endif
                        </div>
                        @if($canSeeSupplier)
                            <div class="col-md-4">
                                <label class="form-label" for="c-supplier">{{ __('Factory') }}</label>
                                <select name="supplier_id" id="c-supplier" class="form-select @if($e->has('supplier_id')) is-invalid @endif">
                                    <option value="">{{ __('Any factory') }}</option>
                                    @foreach($suppliers as $supplier)
                                        <option value="{{ $supplier->id }}" @selected((string) old('supplier_id', $product->supplier_id) === (string) $supplier->id)>{{ $supplier->name }} · {{ $supplier->code }}</option>
                                    @endforeach
                                </select>
                                @if($e->has('supplier_id'))<div class="invalid-feedback">{{ $e->first('supplier_id') }}</div>@endif
                            </div>
                        @endif
                        <div class="col-md-3">
                            <label class="form-label" for="c-issued">{{ __('Issued on') }}</label>
                            <input type="date" name="issued_on" id="c-issued" class="form-control @if($e->has('issued_on')) is-invalid @endif" value="{{ old('issued_on') }}">
                            @if($e->has('issued_on'))<div class="invalid-feedback">{{ $e->first('issued_on') }}</div>@endif
                        </div>
                        <div class="col-md-3">
                            <label class="form-label" for="c-expires">{{ __('Expires on') }}</label>
                            <input type="date" name="expires_on" id="c-expires" class="form-control @if($e->has('expires_on')) is-invalid @endif" value="{{ old('expires_on') }}" required>
                            @if($e->has('expires_on'))<div class="invalid-feedback">{{ $e->first('expires_on') }}</div>@endif
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="c-scan">{{ __('Scan of the certificate') }}</label>
                            <input type="file" name="scan" id="c-scan" accept=".pdf,.jpg,.jpeg,.png,.webp" class="form-control @if($e->has('scan')) is-invalid @endif">
                            @if($e->has('scan'))<div class="invalid-feedback">{{ $e->first('scan') }}</div>@endif
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="c-note">{{ __('Note') }}</label>
                            <input type="text" name="note" id="c-note" class="form-control" value="{{ old('note') }}" maxlength="2000">
                        </div>
                        <div class="col-12"><button class="btn btn-primary"><i class="bi bi-plus-lg" aria-hidden="true"></i>{{ __('Record the certificate') }}</button></div>
                    </form>
                </details>
            @endcan
        </x-section>

        @include('partials.service-requests', ['product' => $product, 'requests' => $requests, 'seeSuppliers' => $canSeeSupplier])

        <div id="archive" class="mt-3">
            @include('partials.attachments', ['attachable' => $product, 'type' => 'products'])
        </div>
    </div>
</div>
@endsection
