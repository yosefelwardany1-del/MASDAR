{{-- What a freight request asks. $freight (null when new), $clients, $client, $defaults, $types, $loadingPorts, $dischargePorts, $gate. --}}
@php
    $v = function (string $f) use ($freight, $defaults) {
        $value = old($f, $freight?->{$f} ?? ($defaults[$f] ?? null));
        if ($value instanceof \DateTimeInterface) { return $value->format('Y-m-d'); }
        return is_string($value) && preg_match('/^\d+\.\d+$/', $value) ? (rtrim(rtrim($value, '0'), '.') ?: '0') : $value;
    };
@endphp
<div class="row g-3">
    <div class="col-md-6">
        <label class="form-label" for="client_id">{{ __('Client') }}</label>
        <select id="client_id" name="client_id" class="form-select @error('client_id') is-invalid @enderror" required
            @if(! $freight) onchange="if (this.value) { window.location = @js(route('freight-requests.create')) + '?client_id=' + this.value; }" @endif>
            <option value="">{{ __('Choose…') }}</option>
            @foreach($clients as $c)<option value="{{ $c->id }}" @selected((int) $v('client_id') === $c->id || (! $freight && $client?->id === $c->id))>{{ $c->name }} ({{ $c->code }})</option>@endforeach
        </select>
        @if(! $freight)<div class="form-text">{{ __('Choosing the client fills in what of their goods is still to ship.') }}</div>@endif
        @error('client_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label" for="container_type">{{ __('Container type') }}</label>
        <select id="container_type" name="container_type" class="form-select @error('container_type') is-invalid @enderror" required>
            @foreach($types as $code => $label)<option value="{{ $code }}" @selected($v('container_type') === $code)>{{ $label }}</option>@endforeach
        </select>
        @error('container_type')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-6 col-md-3">
        <label class="form-label" for="containers">{{ __('How many') }}</label>
        <input id="containers" name="containers" type="number" min="1" max="99" value="{{ $v('containers') ?? 1 }}" class="form-control @error('containers') is-invalid @enderror" required>
        @error('containers')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="port_of_loading">{{ __('Port of loading') }}</label>
        <select id="port_of_loading" name="port_of_loading" class="form-select @error('port_of_loading') is-invalid @enderror">
            <option value="">{{ __('Any port in China') }}</option>
            @foreach($loadingPorts as $code => $label)<option value="{{ $code }}" @selected($v('port_of_loading') === $code)>{{ $label }}</option>@endforeach
        </select>
        @error('port_of_loading')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-6">
        <label class="form-label" for="port_of_discharge">{{ __('Port of discharge') }}</label>
        <select id="port_of_discharge" name="port_of_discharge" class="form-select @error('port_of_discharge') is-invalid @enderror" required>
            <option value="">{{ __('Choose…') }}</option>
            @foreach($dischargePorts as $code => $label)<option value="{{ $code }}" @selected($v('port_of_discharge') === $code)>{{ $label }}</option>@endforeach
        </select>
        @error('port_of_discharge')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-md-4">
        <label class="form-label" for="ready_on">{{ __('Goods all in by') }}</label>
        <input id="ready_on" name="ready_on" type="date" value="{{ $v('ready_on') }}" class="form-control @error('ready_on') is-invalid @enderror" required>
        <div class="form-text">{{ __('The day all the client\'s goods are expected in our warehouse; the client is told it with the offers.') }}</div>
        @error('ready_on')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-6 col-md-4">
        <label class="form-label" for="cbm">{{ __('CBM') }}</label>
        <input id="cbm" name="cbm" inputmode="decimal" value="{{ $v('cbm') }}" class="form-control @error('cbm') is-invalid @enderror">
        @error('cbm')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-6 col-md-4">
        <label class="form-label" for="kg">{{ __('KG') }}</label>
        <input id="kg" name="kg" inputmode="decimal" value="{{ $v('kg') }}" class="form-control @error('kg') is-invalid @enderror">
        @error('kg')<div class="invalid-feedback">{{ $message }}</div>@enderror
    </div>
    <div class="col-12">
        <label class="form-label" for="notes">{{ __('Notes') }}</label>
        <input id="notes" name="notes" value="{{ $v('notes') }}" class="form-control" dir="auto">
    </div>
    @if($gate && ($gate->items() !== [] || $errors->has('containers')))
        <div class="col-12">
            <x-gate :result="$gate" go-on="freight" />
            @error('containers')<div class="text-danger small mt-1">{{ $message }}</div>@enderror
        </div>
    @endif
</div>
