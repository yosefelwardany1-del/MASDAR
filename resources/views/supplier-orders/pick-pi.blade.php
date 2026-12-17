@extends('layouts.app')

@section('title', __('New order contracts'))

@section('content')
<x-page-header :title="__('New order contracts')" :back="route('supplier-orders.index')" :back-label="__('Back to the board')"
               :subtitle="__('Order contracts are made from a PI: choose the PI, then one contract is made per factory.')" />

<x-section :title="__('PIs waiting for order contracts')" icon="cart-plus" flush>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead><tr><th scope="col">{{ __('PI') }}</th><th scope="col">{{ __('Client') }}</th><th scope="col">{{ __('Status') }}</th><th scope="col"><span class="visually-hidden">{{ __('Actions') }}</span></th></tr></thead>
            <tbody>
            @forelse($pis as $pi)
                <tr>
                    <td><a href="{{ route('proforma-invoices.show', $pi) }}" class="app-ltr">{{ $pi->reference() }}</a></td>
                    <td><bdi>{{ $pi->client?->name }}</bdi></td>
                    <td><x-status :tone="$pi->status === 'confirmed' ? 'done' : 'info'">{{ $pi->statusLabel() }}</x-status></td>
                    <td class="text-end"><a href="{{ route('supplier-orders.create', ['pi' => $pi->id]) }}" class="btn btn-primary btn-sm"><i class="bi bi-cart-plus" aria-hidden="true"></i>{{ __('Make order contracts') }}</a></td>
                </tr>
            @empty
                <tr><td colspan="4" class="p-0"><x-empty icon="check2-all" :title="__('No PI is waiting for order contracts.')" :text="\App\Services\SupplierOrders\SupplierOrderService::notOrderableMessage()" /></td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-section>
@endsection
