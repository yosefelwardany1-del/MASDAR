{{-- What a PI line's item needs (S7 2.3), and for a PC its state for the line's factory.
     $line, $pcStates (line id => ['state', 'certificate']). --}}
@php
    $needs = ['needs_pc' => null, 'sample_before' => __('Sample before production'), 'sample_after' => __('Sample after production'),
        'needs_design' => __('Design'), 'needs_marks' => __('Shipping marks')];
    $shown = array_filter(array_keys($needs), fn ($f) => $line->{$f});
@endphp
@if($shown !== [])
    <div class="app-doc-lines__needs">
        @foreach($shown as $field)
            @if($field === 'needs_pc')
                @php
                    $pc = $pcStates[$line->id] ?? ['state' => 'missing', 'certificate' => null];
                    $date = $pc['certificate']?->expires_on?->toDateString();
                    [$tone, $words] = match ($pc['state']) {
                        'valid' => ['done', __('PC valid until :date', ['date' => $date])],
                        'expiring' => ['due', __('PC expires on :date', ['date' => $date])],
                        'expired' => ['late', __('PC expired on :date', ['date' => $date])],
                        default => ['late', __('No PC for this factory')],
                    };
                @endphp
                <x-status :tone="$tone" icon="patch-check">{{ $words }}</x-status>
            @else
                <x-status tone="info">{{ $needs[$field] }}</x-status>
            @endif
        @endforeach
    </div>
@endif
