{{-- S7 2.11: the container's SABER shipment certificate (SC). One live SC for all the goods when an
     item needs a PC; asked for from a certificate agent once the goods are matched; recorded with
     its scan; voided once with a reason. --}}
@php $live = $scs->firstWhere('voided_at', null); @endphp
<x-section :title="__('Shipment certificate (SC)')" icon="patch-check" flush class="mb-3" id="sc"
           :subtitle="$live ? __('SC :number of :date', ['number' => $live->number, 'date' => $live->issued_on->toDateString()]) : ($needsSc ? __('Needed: an item in this container needs a PC') : __('Not needed: no item needs a PC'))">
    @if($scs->isNotEmpty())
        <div class="table-responsive">
            <table class="table app-table mb-0">
                <thead><tr>
                    <th>{{ __('Number') }}</th><th>{{ __('Date') }}</th><th>{{ __('Certificate agent') }}</th><th>{{ __('Recorded by') }}</th><th>{{ __('Status') }}</th><th></th>
                </tr></thead>
                <tbody>
                    @foreach($scs as $sc)
                        <tr>
                            <td class="app-num" dir="ltr">{{ $sc->number }}</td>
                            <td class="app-num">{{ $sc->issued_on->toDateString() }}</td>
                            <td>{{ $sc->agent?->name ?? '—' }}</td>
                            <td>{{ $sc->creator?->name }}</td>
                            <td>
                                @if($sc->voided_at)
                                    <x-status tone="skip">{{ __('Voided') }}</x-status>
                                    <div class="small text-muted">{{ $sc->void_reason }}</div>
                                @else
                                    <x-status tone="done">{{ __('Current') }}</x-status>
                                @endif
                            </td>
                            <td class="text-end text-nowrap">
                                @foreach($sc->attachments as $scan)
                                    <a href="{{ route('attachments.download', $scan) }}" class="btn btn-sm btn-light" title="{{ __('Open the scan') }}"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i><span class="visually-hidden">{{ __('Open the scan') }}</span></a>
                                @endforeach
                                @if(! $sc->voided_at)
                                    @can('containers.edit')
                                        <details class="d-inline-block" @error('reason') open @enderror>
                                            <summary class="btn btn-sm btn-light text-danger">{{ __('Void the SC') }}</summary>
                                            <form method="POST" action="{{ route('containers.sc.void', $sc) }}" class="mt-2 d-flex gap-2">
                                                @csrf
                                                <label class="visually-hidden" for="sc-void-{{ $sc->id }}">{{ __('Why is it void?') }}</label>
                                                <input type="text" id="sc-void-{{ $sc->id }}" name="reason" class="form-control form-control-sm @error('reason') is-invalid @enderror" placeholder="{{ __('Why is it void?') }}" required maxlength="500">
                                                <button class="btn btn-sm btn-outline-danger">{{ __('Void the SC') }}</button>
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

    @if(! $live)
        @can('containers.edit')
            <div class="app-section__body @if($scs->isNotEmpty()) border-top @endif">
                {{-- Asking for the SC waits for the goods to match: the gate lists what is missing. --}}
                @if($certificateAgents->isNotEmpty())
                    <form method="POST" action="{{ route('containers.sc.request', $container) }}" class="mb-3">
                        @csrf
                        <x-gate :result="$scGate" go-on="sc-request" class="mb-2" />
                        <div class="row g-2 align-items-end">
                            <div class="col-sm-7">
                                <label class="form-label" for="sc-agent">{{ __('Ask a certificate agent for the SC') }}</label>
                                <select id="sc-agent" name="agent_id" class="form-select @error('agent_id') is-invalid @enderror" required>
                                    <option value="">{{ __('Choose…') }}</option>
                                    @foreach($certificateAgents as $agent)
                                        <option value="{{ $agent->id }}" @selected((string) old('agent_id') === (string) $agent->id)>{{ $agent->name }}</option>
                                    @endforeach
                                </select>
                                @error('agent_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            </div>
                            <div class="col-sm-5">
                                <button class="btn btn-outline-primary w-100" @disabled($scGate->blocking() !== [])><i class="bi bi-send" aria-hidden="true"></i>{{ __('Ask for the SC') }}</button>
                            </div>
                        </div>
                    </form>
                @else
                    <x-gate :result="$scGate" class="mb-3" />
                @endif

                <details @if($errors->hasAny(['number', 'issued_on', 'scan'])) open @endif>
                    <summary class="fw-semibold">{{ __('Record the SC') }}</summary>
                    <form method="POST" action="{{ route('containers.sc.store', $container) }}" enctype="multipart/form-data" class="row g-2 mt-1">
                        @csrf
                        <div class="col-md-4">
                            <label class="form-label" for="sc-number">{{ __('SC number') }} <span class="app-fu-req" aria-hidden="true">*</span></label>
                            <input type="text" name="number" id="sc-number" dir="ltr" class="form-control @error('number') is-invalid @enderror" value="{{ old('number') }}" required maxlength="60">
                            @error('number')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="sc-date">{{ __('Issued on') }} <span class="app-fu-req" aria-hidden="true">*</span></label>
                            <input type="date" name="issued_on" id="sc-date" max="{{ now()->toDateString() }}" class="form-control @error('issued_on') is-invalid @enderror" value="{{ old('issued_on', now()->toDateString()) }}" required>
                            @error('issued_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        @if($certificateAgents->isNotEmpty())
                            <div class="col-md-4">
                                <label class="form-label" for="sc-by">{{ __('Certificate agent') }}</label>
                                <select name="agent_id" id="sc-by" class="form-select">
                                    <option value="">—</option>
                                    @foreach($certificateAgents as $agent)
                                        <option value="{{ $agent->id }}">{{ $agent->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endif
                        <div class="col-md-6">
                            <label class="form-label" for="sc-scan">{{ __('The SC (scan or PDF)') }} <span class="app-fu-req" aria-hidden="true">*</span></label>
                            <input type="file" name="scan" id="sc-scan" class="form-control @error('scan') is-invalid @enderror" required>
                            @error('scan')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="sc-note">{{ __('Note') }}</label>
                            <input type="text" name="note" id="sc-note" class="form-control" maxlength="2000" value="{{ old('note') }}">
                        </div>
                        <div class="col-12"><button class="btn btn-primary"><i class="bi bi-check-lg" aria-hidden="true"></i>{{ __('Record the SC') }}</button></div>
                    </form>
                </details>
            </div>
        @endcan
    @endif
</x-section>
