{{-- Requests to a certificate agent or a designer (S7 2.4), on a PI or an item's page.
     $requests, $mayRequest, $recipients (ServiceRequestController::recipients), $seeSuppliers,
     and either $lines (a PI's lines to pick from) or $product (the item). A gate's
     "Ask the certificate agent" link opens the form with ?request=certificate&line=ID. --}}
@php
    $lines = $lines ?? null;
    $product = $product ?? null;
    $e = $errors->getBag('request');
    $prefillKind = old('kind', request('request'));
    $prefillLine = (int) old('pi_line_id', request('line'));
    $openForm = $e->any() || filled(request('request'));
    $kinds = \App\Models\ServiceRequest::KINDS;
@endphp
@if($requests->isNotEmpty() || ($mayRequest && ($product || ($lines && $lines->isNotEmpty()))))
<x-section :title="__('Requests to agents and designers')" icon="send-check" id="requests" class="mt-3" flush>
    @if($requests->isEmpty())
        <p class="text-muted small p-3 mb-0">{{ __('No request yet. A missing or expired PC is asked for from a certificate agent; a design from a designer.') }}</p>
    @else
        <div class="table-responsive">
            <table class="table app-table mb-0">
                <thead><tr>
                    <th>{{ __('What is asked for') }}</th><th>{{ __('Item') }}</th><th>{{ __('To') }}</th><th>{{ __('Asked on') }}</th><th>{{ __('Status') }}</th><th></th>
                </tr></thead>
                <tbody>
                @foreach($requests as $r)
                    <tr>
                        <td>{{ __($kinds[$r->kind]) }}@if($r->note)<div class="small text-muted" dir="auto">{{ $r->note }}</div>@endif</td>
                        <td><span class="app-num">{{ $r->product?->code }}</span> {{ $r->product?->name }}</td>
                        <td>
                            @if($r->party)
                                {{ $seeSuppliers ? $r->party->name : ($r->kind === 'certificate' ? __('Certificate agent') : __('Designer')) }}
                            @else
                                {{ $r->assignee?->name }}
                            @endif
                        </td>
                        <td class="app-num">{{ $r->created_at->toDateString() }}<div class="small text-muted">{{ $r->creator?->name }}</div></td>
                        <td>
                            @if($r->isOpen())
                                <x-status tone="due">{{ __('Open') }}</x-status>
                            @elseif($r->outcome === 'done')
                                <x-status tone="done">{{ __('Done') }}</x-status>
                            @else
                                <x-status tone="skip">{{ __('Cancelled') }}</x-status>
                            @endif
                            @if($r->outcome_note)<div class="small text-muted" dir="auto">{{ $r->outcome_note }}</div>@endif
                        </td>
                        <td class="text-end text-nowrap">
                            @if($mayRequest && $r->isOpen())
                                <details class="d-inline-block" @if($errors->hasBag('close_'.$r->id)) open @endif>
                                    <summary class="btn btn-sm btn-light">{{ __('Close the request') }}</summary>
                                    <form method="POST" action="{{ route('service-requests.close', $r) }}" class="mt-2 d-flex flex-wrap gap-2 justify-content-end">
                                        @csrf
                                        <select name="outcome" class="form-select form-select-sm w-auto" aria-label="{{ __('How did it end?') }}">
                                            <option value="done">{{ __('Done') }}</option>
                                            <option value="cancelled">{{ __('Cancelled') }}</option>
                                        </select>
                                        <input type="text" name="outcome_note" class="form-control form-control-sm w-auto" placeholder="{{ __('Note (optional)') }}" maxlength="2000">
                                        <button class="btn btn-sm btn-primary">{{ __('Save') }}</button>
                                    </form>
                                </details>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @if($mayRequest && ($product || ($lines && $lines->isNotEmpty())))
        <details class="app-section__body border-top" @if($openForm) open @endif>
            <summary class="fw-semibold">{{ __('Make a request') }}</summary>
            <form method="POST" action="{{ route('service-requests.store') }}" class="row g-2 mt-1">
                @csrf
                <div class="col-md-3">
                    <label class="form-label" for="sr-kind">{{ __('What is asked for') }}</label>
                    <select name="kind" id="sr-kind" class="form-select @if($e->has('kind')) is-invalid @endif" required>
                        @foreach($kinds as $code => $label)
                            <option value="{{ $code }}" @selected($prefillKind === $code)>{{ __($label) }}</option>
                        @endforeach
                    </select>
                    @if($e->has('kind'))<div class="invalid-feedback">{{ $e->first('kind') }}</div>@endif
                </div>
                @if($lines)
                    <div class="col-md-4">
                        <label class="form-label" for="sr-line">{{ __('Line') }}</label>
                        <select name="pi_line_id" id="sr-line" class="form-select @if($e->has('pi_line_id')) is-invalid @endif" required>
                            @foreach($lines as $line)
                                <option value="{{ $line->id }}" @selected($prefillLine === $line->id)>{{ $line->line_no }} · {{ $line->product?->code }} {{ \Illuminate\Support\Str::limit($line->product?->name ?? $line->description, 50) }}</option>
                            @endforeach
                        </select>
                        @if($e->has('pi_line_id'))<div class="invalid-feedback">{{ $e->first('pi_line_id') }}</div>@endif
                    </div>
                @else
                    <input type="hidden" name="product_id" value="{{ $product->id }}">
                @endif
                <div class="col-md-5">
                    <label class="form-label" for="sr-recipient">{{ __('To') }}</label>
                    <select name="recipient" id="sr-recipient" class="form-select @if($e->has('recipient')) is-invalid @endif" required>
                        <option value="">{{ __('Choose…') }}</option>
                        @php $outside = $recipients->where('group', 'outside'); $staff = $recipients->where('group', 'staff'); @endphp
                        @if($outside->isNotEmpty())
                            <optgroup label="{{ __('Certificate agents and designers') }}">
                                @foreach($outside as $o)
                                    <option value="{{ $o['value'] }}" @selected(old('recipient') === $o['value'])>{{ $o['label'] }} · {{ collect([$o['agent'] ? __('Certificate agent') : null, $o['designer'] ? __('Designer') : null])->filter()->join(', ') }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                        <optgroup label="{{ __('Staff') }}">
                            @foreach($staff as $o)
                                <option value="{{ $o['value'] }}" @selected(old('recipient') === $o['value'])>{{ $o['label'] }}</option>
                            @endforeach
                        </optgroup>
                    </select>
                    @if($e->has('recipient'))<div class="invalid-feedback">{{ $e->first('recipient') }}</div>@endif
                    @if($seeSuppliers && $outside->isEmpty())
                        <div class="form-text">{{ __('Mark a supplier as a certificate agent or a designer on its page to send it requests.') }}</div>
                    @endif
                </div>
                <div class="col-12">
                    <label class="form-label" for="sr-note">{{ __('Notes for them') }}</label>
                    <textarea name="note" id="sr-note" rows="2" class="form-control @if($e->has('note')) is-invalid @endif" maxlength="2000">{{ old('note') }}</textarea>
                    @if($e->has('note'))<div class="invalid-feedback">{{ $e->first('note') }}</div>@endif
                </div>
                <div class="col-12"><button class="btn btn-primary"><i class="bi bi-send" aria-hidden="true"></i>{{ __('Send the request') }}</button></div>
            </form>
        </details>
    @endif
</x-section>
@endif
