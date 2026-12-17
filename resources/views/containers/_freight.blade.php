{{-- S7 2.12: the shipping agent's freight bill (inland and sea freight, each in its own currency, the
     document attached), posted by accounting to the agent's statement; then the container's invoice to
     each client, by selling price or by commission, once its costs are complete. --}}
@php
    $currencyOptions = \App\Models\Lookup::options('currency');
    $liveBill = $freightBills->firstWhere('voided_at', null);
    $postedIds = \Illuminate\Support\Facades\DB::table('journal_entries')->where('source_type', \App\Services\Accounting\PostingService::SOURCE_FREIGHT_BILL)
        ->whereIn('source_id', $freightBills->pluck('id'))->whereNull('reverses_entry_id')
        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('journal_entries as r')->whereColumn('r.reverses_entry_id', 'journal_entries.id'))
        ->pluck('source_id')->all();
    $money = fn ($amount, $currency) => $amount === null ? '—' : number_format((float) $amount, 2).' '.$currency;
    $clientsHere = $contents->unique('client_id');
@endphp
<div class="row g-3 mb-3 align-items-start">
    <div class="col-xl-7">
        <x-section :title="__('Freight bill')" icon="water" flush id="freight"
                   :subtitle="$liveBill ? __('From :agent', ['agent' => $liveBill->agent?->name]) : __('Not received yet')">
            @if($freightBills->isNotEmpty())
                <div class="table-responsive">
                    <table class="table app-table mb-0">
                        <thead><tr>
                            <th>{{ __('Shipping agent') }}</th><th>{{ __('Bill') }}</th><th>{{ __('Date') }}</th>
                            <th class="text-end">{{ __('Inland freight') }}</th><th class="text-end">{{ __('Sea freight') }}</th><th>{{ __('Status') }}</th><th></th>
                        </tr></thead>
                        <tbody>
                            @foreach($freightBills as $bill)
                                <tr>
                                    <td><bdi>{{ $bill->agent?->name }}</bdi></td>
                                    <td class="app-num" dir="ltr">{{ $bill->bill_no ?: '—' }}</td>
                                    <td class="app-num">{{ $bill->bill_date->toDateString() }}</td>
                                    <td class="text-end app-num">{{ $money($bill->inland_amount, $bill->inland_currency) }}</td>
                                    <td class="text-end app-num">{{ $money($bill->sea_amount, $bill->sea_currency) }}</td>
                                    <td>
                                        @if($bill->voided_at)
                                            <x-status tone="skip">{{ __('Voided') }}</x-status>
                                            <div class="small text-muted">{{ $bill->void_reason }}</div>
                                        @elseif(in_array($bill->id, $postedIds, true))
                                            <x-status tone="done">{{ __('On the agent\'s statement') }}</x-status>
                                        @else
                                            <x-status tone="due">{{ __('Waiting for accounting') }}</x-status>
                                        @endif
                                    </td>
                                    <td class="text-end text-nowrap">
                                        @foreach($bill->attachments as $document)
                                            <a href="{{ route('attachments.download', $document) }}" class="btn btn-sm btn-light" title="{{ __('Open the document') }}"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i><span class="visually-hidden">{{ __('Open the document') }}</span></a>
                                        @endforeach
                                        @if(! $bill->voided_at)
                                            @can('containers.edit')
                                                <details class="d-inline-block" @error('reason') open @enderror>
                                                    <summary class="btn btn-sm btn-light text-danger">{{ __('Void the bill') }}</summary>
                                                    <form method="POST" action="{{ route('containers.freight-bills.void', $bill) }}" class="mt-2 d-flex gap-2">
                                                        @csrf
                                                        <label class="visually-hidden" for="fb-void-{{ $bill->id }}">{{ __('Why is it void?') }}</label>
                                                        <input type="text" id="fb-void-{{ $bill->id }}" name="reason" class="form-control form-control-sm @error('reason') is-invalid @enderror" placeholder="{{ __('Why is it void?') }}" required maxlength="500">
                                                        <button class="btn btn-sm btn-outline-danger">{{ __('Void the bill') }}</button>
                                                        @error('reason')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                                    </form>
                                                </details>
                                            @endcan
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            @if(! $liveBill)
                @can('containers.edit')
                    <details class="app-section__body @if($freightBills->isNotEmpty()) border-top @endif" @if($errors->hasAny(['agent_id', 'bill_date', 'inland_amount', 'inland_currency', 'sea_amount', 'sea_currency', 'document'])) open @endif>
                        <summary class="fw-semibold">{{ __('Record the agent\'s freight bill') }}</summary>
                        <p class="form-text">{{ __('Filled from the freight price the client chose, when there is one. Check it against the agent\'s document.') }}</p>
                        <form method="POST" action="{{ route('containers.freight-bills.store', $container) }}" enctype="multipart/form-data" class="row g-2">
                            @csrf
                            <div class="col-md-6">
                                <label class="form-label" for="fb-agent">{{ __('Shipping agent') }} <span class="app-fu-req" aria-hidden="true">*</span></label>
                                <select id="fb-agent" name="agent_id" class="form-select @error('agent_id') is-invalid @enderror" required>
                                    <option value="">{{ __('Choose…') }}</option>
                                    @foreach($shippingAgents as $agent)
                                        <option value="{{ $agent->id }}" @selected((string) old('agent_id', $freightPrefill['agent_id'] ?? '') === (string) $agent->id)>{{ $agent->name }}</option>
                                    @endforeach
                                </select>
                                @error('agent_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="fb-no">{{ __('Bill no.') }}</label>
                                <input id="fb-no" name="bill_no" dir="ltr" maxlength="60" class="form-control" value="{{ old('bill_no') }}">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" for="fb-date">{{ __('Bill date') }} <span class="app-fu-req" aria-hidden="true">*</span></label>
                                <input id="fb-date" type="date" name="bill_date" max="{{ now()->toDateString() }}" class="form-control @error('bill_date') is-invalid @enderror" value="{{ old('bill_date', now()->toDateString()) }}" required>
                                @error('bill_date')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            @foreach(['inland' => __('Inland freight'), 'sea' => __('Sea freight')] as $part => $label)
                                <div class="col-md-6">
                                    <label class="form-label" for="fb-{{ $part }}">{{ $label }}</label>
                                    <div class="input-group">
                                        <input id="fb-{{ $part }}" name="{{ $part }}_amount" inputmode="decimal" class="form-control app-num @error($part.'_amount') is-invalid @enderror" value="{{ old($part.'_amount', $freightPrefill[$part.'_amount'] ?? '') }}">
                                        <label class="visually-hidden" for="fb-{{ $part }}-cur">{{ __('Currency') }}</label>
                                        <select id="fb-{{ $part }}-cur" name="{{ $part }}_currency" style="max-inline-size: 7rem" class="form-select flex-grow-0 @error($part.'_currency') is-invalid @enderror">
                                            <option value="">—</option>
                                            @foreach($currencyOptions as $code => $name)
                                                <option value="{{ $code }}" @selected(old($part.'_currency', $freightPrefill[$part.'_currency'] ?? '') === $code)>{{ $code }}</option>
                                            @endforeach
                                        </select>
                                        @error($part.'_amount')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                        @error($part.'_currency')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                            @endforeach
                            <div class="col-md-6">
                                <label class="form-label" for="fb-doc">{{ __('The agent\'s bill (scan or PDF)') }} <span class="app-fu-req" aria-hidden="true">*</span></label>
                                <input id="fb-doc" type="file" name="document" class="form-control @error('document') is-invalid @enderror" required>
                                @error('document')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" for="fb-note">{{ __('Note') }}</label>
                                <input id="fb-note" name="note" maxlength="2000" class="form-control" value="{{ old('note') }}">
                            </div>
                            <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg" aria-hidden="true"></i>{{ __('Record the freight bill') }}</button></div>
                        </form>
                    </details>
                @endcan
            @endif
        </x-section>
    </div>

    <div class="col-xl-5">
        @can('proforma_invoices.view')
            <x-section :title="__('Invoice to the client')" icon="receipt" id="invoice"
                       :subtitle="$container->invoice_basis === 'commission' ? __('By a commission of :rate%', ['rate' => rtrim(rtrim((string) $container->commission_rate, '0'), '.')]) : __('By the goods\' selling price')">
                <x-gate :result="$invoiceGate" class="mb-3" />
                @if($clientsHere->isNotEmpty())
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        @foreach($clientsHere as $c)
                            @if($invoiceGate->passes())
                                <a href="{{ route('containers.invoice', [$container, 'client' => $c->client_id]) }}" target="_blank" class="btn btn-outline-primary btn-sm"><i class="bi bi-printer" aria-hidden="true"></i>{{ __('Invoice') }} · <bdi>{{ $c->client_name }}</bdi></a>
                            @else
                                <button type="button" class="btn btn-outline-secondary btn-sm" disabled><i class="bi bi-lock" aria-hidden="true"></i>{{ __('Invoice') }} · <bdi>{{ $c->client_name }}</bdi></button>
                            @endif
                        @endforeach
                    </div>
                @endif
                @can('containers.edit')
                    <form method="POST" action="{{ route('containers.invoice-basis', $container) }}" class="row g-2 align-items-end">
                        @csrf
                        @method('PUT')
                        <div class="col-sm-7">
                            <label class="form-label" for="inv-basis">{{ __('Invoiced by') }}</label>
                            <select id="inv-basis" name="invoice_basis" class="form-select @error('invoice_basis') is-invalid @enderror">
                                <option value="selling_price" @selected(old('invoice_basis', $container->invoice_basis) === 'selling_price')>{{ __('The goods\' selling price') }}</option>
                                <option value="commission" @selected(old('invoice_basis', $container->invoice_basis) === 'commission')>{{ __('A commission') }}</option>
                            </select>
                        </div>
                        <div class="col-sm-5">
                            <label class="form-label" for="inv-rate">{{ __('Commission %') }}</label>
                            <input id="inv-rate" name="commission_rate" inputmode="decimal" class="form-control app-num @error('commission_rate') is-invalid @enderror" value="{{ old('commission_rate', $container->commission_rate !== null ? rtrim(rtrim((string) $container->commission_rate, '0'), '.') : '') }}">
                            @error('commission_rate')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-12"><button class="btn btn-light btn-sm">{{ __('Save') }}</button></div>
                    </form>
                @endcan
            </x-section>
        @endcan
    </div>
</div>
