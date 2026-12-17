@extends('layouts.app')

@section('title', __('Exceptions'))

{{-- S7 section 6: what is out of line, part by part. A part shows only to those who may see it
     (null), and says so plainly when there is nothing in it. --}}
@php
    use App\Models\Lookup;
    use App\Services\Compliance\CertificateQueries;
    use App\Services\ProformaInvoices\PiAmounts;

    $count = fn ($part) => $part === null ? 0 : $part->count();
    $total = collect($parts)->sum(fn ($part) => $count($part));
@endphp

@section('content')
<x-page-header :title="__('Exceptions')" :subtitle="__('What is out of line across orders, containers, certificates and money, so it can be put right.')">
    <x-slot:actions>
        @can('proforma_invoices.view')<a href="{{ route('orders.board') }}" class="btn btn-light"><i class="bi bi-kanban" aria-hidden="true"></i>{{ __('Order board') }}</a>@endcan
    </x-slot:actions>
</x-page-header>

@if($nothingToSee)
    <div class="app-card"><x-empty icon="shield-check" :title="__('No exceptions for you to see.')" :text="__('This report shows the parts of the work your screens cover.')" /></div>
@else
    <p class="text-secondary">{{ $total === 0 ? __('Nothing is out of line.') : trans_choice('{1} One exception|[2,*] :count exceptions', $total, ['count' => $total]) }}</p>

    @if($parts['late_orders'] !== null)
        <x-section :title="__('Order contracts with late steps')" icon="clock-history" id="late-orders" flush class="mb-3">
            @if($parts['late_orders']->isEmpty())
                <p class="app-exceptions__clear"><i class="bi bi-check2-circle" aria-hidden="true"></i>{{ __('No order contract is late.') }}</p>
            @else
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th scope="col">{{ __('Order contract') }}</th><th scope="col">{{ __('First late step') }}</th>
                        <th scope="col" class="text-end">{{ __('Late steps') }}</th><th scope="col">{{ __('Late since') }}</th></tr></thead>
                    <tbody>
                    @foreach($parts['late_orders'] as $row)
                        <tr>
                            <td><a href="{{ route('supplier-orders.show', $row->order_id) }}" class="app-ltr">{{ $row->order_number }}</a></td>
                            <td>{{ $row->first_step }}</td>
                            <td class="app-num text-end">{{ $row->steps }}</td>
                            <td class="app-num">{{ substr((string) $row->since, 0, 10) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif

    @if($parts['stuck_orders'] !== null)
        <x-section :title="__('Orders stuck in a stage')" :subtitle="__('No move for more than :days days', ['days' => $stuckDays])" icon="hourglass-split" id="stuck-orders" flush class="mb-3">
            @if($parts['stuck_orders']->isEmpty())
                <p class="app-exceptions__clear"><i class="bi bi-check2-circle" aria-hidden="true"></i>{{ __('No order is stuck.') }}</p>
            @else
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th scope="col">{{ __('PI number') }}</th><th scope="col">{{ __('Client') }}</th>
                        <th scope="col">{{ __('Stage') }}</th><th scope="col">{{ __('Since') }}</th><th scope="col">{{ __('What it waits for') }}</th></tr></thead>
                    <tbody>
                    @foreach($parts['stuck_orders'] as $row)
                        <tr>
                            <td><a href="{{ route('proforma-invoices.show', $row->pi) }}#order-status" class="app-ltr">{{ $row->reference }}</a></td>
                            <td><bdi>{{ $row->client?->name }}</bdi></td>
                            <td>{{ $board->stageLabel($row->stage) }}</td>
                            <td class="app-num">{{ $row->since->toDateString() }}
                                <div class="small text-secondary">{{ trans_choice('{0} Today|{1} One day|[2,*] :count days', (int) $row->since->diffInDays(today()), ['count' => (int) $row->since->diffInDays(today())]) }}</div></td>
                            <td>{{ $row->stage === 'pi_sent' ? __('The client to confirm and pay the deposit') : __('An order contract with a factory') }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif

    @if($parts['late_containers'] !== null)
        <x-section :title="__('Containers past their ETA')" icon="truck" id="late-containers" flush class="mb-3">
            @if($parts['late_containers']->isEmpty())
                <p class="app-exceptions__clear"><i class="bi bi-check2-circle" aria-hidden="true"></i>{{ __('No container is past its ETA.') }}</p>
            @else
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th scope="col">{{ __('Container') }}</th><th scope="col">{{ __('Shipment') }}</th>
                        <th scope="col">{{ __('Status') }}</th><th scope="col">{{ __('ETA') }}</th></tr></thead>
                    <tbody>
                    @foreach($parts['late_containers'] as $row)
                        <tr>
                            <td><a href="{{ route('containers.show', $row->container_id) }}" class="app-ltr">{{ $row->container_no ?: '#'.$row->container_id }}</a></td>
                            <td class="app-ltr">{{ $row->shipment_number }}</td>
                            <td>{{ $row->status ? Lookup::label('container_status', $row->status) : '—' }}</td>
                            <td class="app-num">{{ substr((string) $row->eta, 0, 10) }}
                                <div class="small text-danger">{{ trans_choice('{1} One day late|[2,*] :count days late', abs((int) $row->days), ['count' => abs((int) $row->days)]) }}</div></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif

    @if($parts['certificates'] !== null)
        <x-section :title="__('SABER certificates expired or missing')" :subtitle="__('Items on open orders that need a PC')" icon="patch-exclamation" id="certificates" flush class="mb-3">
            @if($parts['certificates']->isEmpty())
                <p class="app-exceptions__clear"><i class="bi bi-check2-circle" aria-hidden="true"></i>{{ __('Every item on an open order has a valid PC.') }}</p>
            @else
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th scope="col">{{ __('Item') }}</th><th scope="col">{{ __('Certificate') }}</th><th scope="col">{{ __('Order contracts') }}</th></tr></thead>
                    <tbody>
                    @foreach($parts['certificates'] as $row)
                        <tr>
                            <td><a href="{{ route('products.show', $row->product_id) }}#certificates"><bdi>{{ $row->item }}</bdi></a></td>
                            <td>@if($row->state === CertificateQueries::EXPIRED)
                                    <x-status tone="late">{{ __('Expired on :date', ['date' => $row->expires_on]) }}</x-status>
                                    <div class="small text-secondary app-ltr">{{ $row->number }}</div>
                                @else
                                    <x-status tone="late">{{ __('Missing') }}</x-status>
                                @endif</td>
                            <td class="app-ltr small">{{ implode(', ', $row->orders) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif

    @if($parts['expenses'] !== null)
        <x-section :title="__('Expenses paid without their proof of payment')" icon="receipt" id="expenses" flush class="mb-3">
            @if($parts['expenses']->isEmpty())
                <p class="app-exceptions__clear"><i class="bi bi-check2-circle" aria-hidden="true"></i>{{ __('Every expense the office paid has its proof attached.') }}</p>
            @else
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th scope="col">{{ __('Payment') }}</th><th scope="col">{{ __('Expense') }}</th><th scope="col">{{ __('For') }}</th>
                        <th scope="col">{{ __('Date') }}</th><th scope="col" class="text-end">{{ __('Amount') }}</th></tr></thead>
                    <tbody>
                    @foreach($parts['expenses'] as $row)
                        <tr>
                            <td><a href="{{ route('payments.show', $row->payment_id) }}" class="app-ltr">{{ $row->payment_number }}</a></td>
                            <td>{{ Lookup::label('operation_expense', $row->kind) }}</td>
                            <td class="app-ltr">
                                @if($row->container_id)<a href="{{ route('containers.show', $row->container_id) }}">{{ $row->container_no ?: '#'.$row->container_id }}</a>
                                @elseif($row->supplier_order_id)<a href="{{ route('supplier-orders.show', $row->supplier_order_id) }}">{{ $row->order_number }}</a>@endif
                            </td>
                            <td class="app-num">{{ substr((string) $row->incurred_on, 0, 10) }}</td>
                            <td class="app-num text-end text-nowrap">{{ PiAmounts::money((string) $row->amount, $row->currency) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            @endif
        </x-section>
    @endif

    @if($parts['supplier_balances'] !== null)
        <x-section :title="__('Supplier balances that do not match the books')" :subtitle="__('What the documents say is owed against the supplier\'s statement')" icon="scale" id="supplier-balances" flush class="mb-3">
            <x-slot:actions>
                @can('accounting.edit')<a href="{{ route('accounting.to-post.index') }}" class="btn btn-sm btn-light">{{ __('Waiting to post') }}</a>@endcan
            </x-slot:actions>
            @if($parts['supplier_balances']->isEmpty())
                <p class="app-exceptions__clear"><i class="bi bi-check2-circle" aria-hidden="true"></i>{{ __('Every supplier\'s balance matches the books.') }}</p>
            @else
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th scope="col">{{ __('Supplier') }}</th><th scope="col" class="text-end">{{ __('By the documents') }}</th>
                        <th scope="col" class="text-end">{{ __('In the books') }}</th><th scope="col" class="text-end">{{ __('Difference') }}</th></tr></thead>
                    <tbody>
                    @foreach($parts['supplier_balances'] as $row)
                        <tr>
                            <td><a href="{{ route('suppliers.show', $row->supplier_id) }}"><bdi>{{ $row->supplier }}</bdi></a></td>
                            <td class="app-num text-end text-nowrap">{{ PiAmounts::money($row->documents, $row->currency) }}</td>
                            <td class="app-num text-end text-nowrap">{{ PiAmounts::money($row->books, $row->currency) }}</td>
                            <td class="app-num text-end text-nowrap text-danger">{{ PiAmounts::money($row->difference, $row->currency) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                <p class="small text-secondary p-3 mb-0 border-top">{{ __('A difference usually means a bill, expense, note or payment waits to be posted, or was posted otherwise than the document says.') }}</p>
            @endif
        </x-section>
    @endif
@endif
@endsection
