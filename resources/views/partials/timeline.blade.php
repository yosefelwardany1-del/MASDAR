{{-- S7 section 4: one file per order or container — its stages, documents, certificates, expenses
     and messages in time order (App\Services\Timeline\Timeline). Requires $timeline. --}}
@php $days = $timeline->groupBy(fn ($e) => $e->at->toDateString()); @endphp
<x-section :title="__('History')" icon="clock-history" flush class="mb-3" id="history"
           :subtitle="trans_choice('{0} Nothing yet|{1} One entry, oldest first|[2,*] :count entries, oldest first', $timeline->count(), ['count' => $timeline->count()])">
    @if($timeline->isEmpty())
        <x-empty icon="clock-history" :title="__('Nothing recorded yet.')" />
    @else
        <details class="app-timeline" @if($timeline->count() <= 12) open @endif>
            <summary class="app-timeline__toggle">{{ __('Show the whole history') }}</summary>
            @foreach($days as $day => $entries)
                <h3 class="app-timeline__day app-num">{{ $day }}</h3>
                <ol class="app-fu-events">
                    @foreach($entries as $entry)
                        <li class="app-fu-events__item">
                            <span class="app-fu-events__dot" aria-hidden="true"></span>
                            <div>
                                <div class="app-fu-events__head">
                                    <i class="bi bi-{{ $entry->icon }} text-muted" aria-hidden="true"></i>
                                    @if($entry->url)<a href="{{ $entry->url }}" class="app-fu-events__status">{{ $entry->title }}</a>@else<span class="app-fu-events__status">{{ $entry->title }}</span>@endif
                                    @unless($entry->dated)<span class="app-fu-events__when app-num">{{ $entry->at->format('H:i') }}</span>@endunless
                                </div>
                                @if($entry->detail)<div class="app-fu-events__note"><bdi>{{ $entry->detail }}</bdi></div>@endif
                                @if($entry->by)<div class="app-fu-events__meta">{{ $entry->by }}</div>@endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endforeach
        </details>
    @endif
</x-section>
