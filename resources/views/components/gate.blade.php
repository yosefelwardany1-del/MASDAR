{{-- What is missing before a record moves on (spec §5.10, S7). <x-gate :result="$gate" />
     Each item says what is missing and links to where it is put right; a block stops the step,
     a warning asks the person to look. With warnings and a form (go-on), a box lets the person
     go on anyway after reading them. Shown next to the button the gate guards. --}}
@props(['result', 'goOn' => false])
@php
    $items = $result->items();
    $blocking = $result->blocking();
    $warnings = $result->warnings();
    $refused = $errors->get('gate');
@endphp
<div {{ $attributes->class(['app-gate', 'app-gate--clear' => $items === [], 'app-gate--blocked' => $blocking !== []]) }}>
    <div class="app-gate__title">
        @if($items === [])
            <i class="bi bi-check-circle" aria-hidden="true"></i>{{ $result->title->render() }}: {{ __('nothing is missing') }}
        @elseif($blocking !== [])
            <i class="bi bi-x-octagon" aria-hidden="true"></i>{{ $result->title->render() }}: {{ trans_choice('{1} one thing is missing|[2,*] :count things are missing', count($blocking), ['count' => count($blocking)]) }}
        @else
            <i class="bi bi-exclamation-triangle" aria-hidden="true"></i>{{ $result->title->render() }}: {{ __('check before going on') }}
        @endif
    </div>
    @if($items !== [])
        <ul class="app-gate__list">
            @foreach($items as $item)
                <li class="app-gate__item {{ $item->blocks ? 'app-gate__item--block' : 'app-gate__item--warn' }}">
                    <i class="bi bi-{{ $item->blocks ? 'x-circle' : 'exclamation-circle' }}" aria-hidden="true"></i>
                    <span>{{ $item->message->render() }}</span>
                    @if($item->url)<a href="{{ $item->url }}" class="app-gate__fix">{{ __('Put it right') }}</a>@endif
                    @if($item->actionUrl)<a href="{{ $item->actionUrl }}" class="app-gate__fix">{{ $item->actionLabel->render() }}</a>@endif
                </li>
            @endforeach
        </ul>
    @endif
    @if($goOn && $blocking === [] && $warnings !== [])
        <div class="form-check app-gate__go-on">
            <input class="form-check-input" type="checkbox" name="warnings_seen" value="1" id="{{ $goOn }}-warnings-seen">
            <label class="form-check-label" for="{{ $goOn }}-warnings-seen">{{ __('I have read the warnings; go on anyway') }}</label>
        </div>
    @endif
    @if($refused !== [] && $items === [])
        <ul class="app-gate__list">
            @foreach($refused as $message)
                <li class="app-gate__item app-gate__item--block"><i class="bi bi-x-circle" aria-hidden="true"></i><span>{{ $message }}</span></li>
            @endforeach
        </ul>
    @endif
</div>
