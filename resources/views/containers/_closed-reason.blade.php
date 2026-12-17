{{-- S7 section 6: a container on board changes only with a reason (and containers.approve).
     $id: a unique id for the field; $small: compact form controls; $required: false where only some
     changes need it (the edit form: notes stay free). --}}
@php $small = $small ?? false; $required = $required ?? true; @endphp
<div class="app-closed-reason">
    <label class="form-label" for="{{ $id }}"><i class="bi bi-lock" aria-hidden="true"></i> {{ __('Reason for changing a container on board') }}@if($required) <span class="app-fu-req" aria-hidden="true">*</span>@endif</label>
    <textarea id="{{ $id }}" name="change_reason" rows="2" @if($required) required @endif
        class="form-control {{ $small ? 'form-control-sm' : '' }} @error('change_reason') is-invalid @enderror"
        @error('change_reason') aria-describedby="{{ $id }}-error" @enderror>{{ old('change_reason') }}</textarea>
    @error('change_reason')<div class="invalid-feedback" id="{{ $id }}-error">{{ $message }}</div>@enderror
    @unless($required)<div class="form-text">{{ __('Needed when the number, type, seal or client changes.') }}</div>@endunless
</div>
