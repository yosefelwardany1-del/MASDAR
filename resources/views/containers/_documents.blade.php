{{-- S7 2.13: the container's papers in one place — the PC of each item that needs one (kept with the
     item and its factory), the SC, the shipping agent's freight bill, the bill of lading and the
     release documents the client needs to clear the goods. Each row links to where it is kept. --}}
@php
    $files = $container->attachments->groupBy('kind');
    $liveSc = $scs->firstWhere('voided_at', null);
    $liveBill = $freightBills->firstWhere('voided_at', null);
    $pcTones = ['valid' => ['done', __('Valid')], 'expiring' => ['due', __('Expiring soon')], 'expired' => ['late', __('Expired')], 'missing' => ['late', __('Missing')]];
    $scans = fn ($attachments) => $attachments->map(fn ($a) => '<a href="'.e(route('attachments.download', $a)).'" class="btn btn-sm btn-light" title="'.e(__('Open the file')).'"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i><span class="visually-hidden">'.e(__('Open the file')).'</span></a>')->implode(' ');
@endphp
<x-section :title="__('Documents')" icon="folder2-open" flush class="mb-3" id="documents"
           :subtitle="__('Certificates and papers of this container')">
    <div class="table-responsive">
        <table class="table app-table mb-0">
            <thead><tr>
                <th>{{ __('Document') }}</th><th>{{ __('Reference') }}</th><th>{{ __('Status') }}</th><th></th>
            </tr></thead>
            <tbody>
                @foreach($pcs as $pc)
                    @php [$tone, $word] = $pcTones[$pc->state]; @endphp
                    <tr>
                        <td>
                            <a href="{{ route('products.show', $pc->product_id) }}#certificates">{{ __('PC') }} · <bdi>{{ $pc->item }}</bdi></a>
                            @if($seesSuppliers && $pc->supplier_name)<div class="small text-muted"><bdi>{{ $pc->supplier_name }}</bdi></div>@endif
                        </td>
                        <td class="app-num" dir="ltr">{{ $pc->certificate ? $pc->certificate->number.' · '.$pc->certificate->expires_on->toDateString() : '—' }}</td>
                        <td><x-status :tone="$tone">{{ $word }}</x-status></td>
                        <td class="text-end text-nowrap">{!! $pc->certificate ? $scans($pc->certificate->attachments) : '' !!}</td>
                    </tr>
                @endforeach
                @if($needsSc || $liveSc)
                    <tr>
                        <td><a href="#sc">{{ __('Shipment certificate (SC)') }}</a></td>
                        <td class="app-num" dir="ltr">{{ $liveSc ? $liveSc->number.' · '.$liveSc->issued_on->toDateString() : '—' }}</td>
                        <td>@if($liveSc)<x-status tone="done">{{ __('Recorded') }}</x-status>@else<x-status tone="due">{{ __('Not recorded yet') }}</x-status>@endif</td>
                        <td class="text-end text-nowrap">{!! $liveSc ? $scans($liveSc->attachments) : '' !!}</td>
                    </tr>
                @endif
                <tr>
                    <td><a href="#freight">{{ __('Freight bill') }}</a></td>
                    <td class="app-num" dir="ltr">{{ $liveBill ? ($liveBill->bill_no ?: '—').' · '.$liveBill->bill_date->toDateString() : '—' }}</td>
                    <td>@if($liveBill)<x-status tone="done">{{ __('Recorded') }}</x-status>@else<x-status tone="skip">{{ __('Not received yet') }}</x-status>@endif</td>
                    <td class="text-end text-nowrap">{!! $liveBill ? $scans($liveBill->attachments) : '' !!}</td>
                </tr>
                @foreach(['bl' => __('Bill of lading'), 'release_documents' => __('Release documents')] as $kind => $label)
                    @php $kept = $files->get($kind, collect()); @endphp
                    <tr>
                        <td><a href="#files">{{ $label }}</a></td>
                        <td class="small text-muted">{{ $kept->isNotEmpty() ? $kept->map(fn ($a) => $a->title ?: $a->file_name)->implode(', ') : '—' }}</td>
                        <td>@if($kept->isNotEmpty())<x-status tone="done">{{ __('Filed') }}</x-status>@else<x-status tone="due">{{ __('Not filed yet') }}</x-status>@endif</td>
                        <td class="text-end text-nowrap">{!! $scans($kept) !!}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</x-section>
