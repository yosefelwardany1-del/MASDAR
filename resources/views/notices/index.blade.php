@extends('layouts.app')

@section('title', __('Notices to send'))

@php use App\Models\PartyNotice; @endphp

@section('content')
<x-page-header :title="__('Notices to send')" :subtitle="__('What the system wrote to tell a client, supplier or agent, in their language. Open it in WhatsApp or email, send it, then mark it sent.')" />
<nav class="app-doc-chips mb-3" aria-label="{{ __('Status') }}">
    <a class="app-doc-chip {{ $show === 'open' ? 'is-active' : '' }}" href="{{ route('notices.index') }}">{{ __('To send') }} <span class="app-num">{{ $openCount }}</span></a>
    <a class="app-doc-chip {{ $show === 'sent' ? 'is-active' : '' }}" href="{{ route('notices.index', ['show' => 'sent']) }}">{{ __('Sent') }}</a>
    <a class="app-doc-chip {{ $show === 'cancelled' ? 'is-active' : '' }}" href="{{ route('notices.index', ['show' => 'cancelled']) }}">{{ __('Cancelled') }}</a>
</nav>
<x-section :title="__('Notices')" icon="send" flush>
    @forelse($notices as $notice)
        @php $link = $links($notice); @endphp
        <article class="app-notice border-bottom p-3" id="notice-{{ $notice->id }}">
            <div class="d-flex flex-wrap gap-2 align-items-baseline mb-1">
                <x-status tone="info" icon="tag">{{ PartyNotice::eventLabel($notice->event) }}</x-status>
                <strong><bdi>{{ $notice->party->name }}</bdi></strong>
                <span class="app-doc-code">{{ $notice->party->code }}</span>
                <span class="text-muted small ms-auto app-num">{{ $notice->created_at->format('Y-m-d H:i') }}</span>
            </div>
            <p class="mb-2 app-notice__words" lang="{{ str_replace('_', '-', $notice->locale) }}" dir="{{ $notice->locale === 'ar' ? 'rtl' : 'ltr' }}">{!! nl2br(e($notice->words())) !!}</p>
            @if($notice->isOpen())
                @can('notices.edit')
                    <div class="d-flex flex-wrap gap-2 align-items-center">
                        @if($link['whatsapp'])<a href="{{ $link['whatsapp'] }}" target="_blank" rel="noopener" class="btn btn-sm btn-light"><i class="bi bi-whatsapp" aria-hidden="true"></i>{{ __('Open in WhatsApp') }}</a>@endif
                        @if($link['email'])<a href="{{ $link['email'] }}" class="btn btn-sm btn-light"><i class="bi bi-envelope" aria-hidden="true"></i>{{ __('Open in email') }}</a>@endif
                        @if(! $link['whatsapp'] && ! $link['email'])<span class="small text-muted">{{ __('No phone or email on the contacts: copy the words.') }}</span>@endif
                        <form method="POST" action="{{ route('notices.sent', $notice) }}" class="d-flex gap-2 ms-auto">
                            @csrf
                            <select name="channel" class="form-select form-select-sm" aria-label="{{ __('Sent by') }}">
                                <option value="whatsapp">WhatsApp</option>
                                <option value="email">{{ __('Email') }}</option>
                                <option value="wechat">WeChat</option>
                                <option value="other">{{ __('Other') }}</option>
                            </select>
                            <button class="btn btn-sm btn-primary"><i class="bi bi-check2" aria-hidden="true"></i>{{ __('Mark sent') }}</button>
                        </form>
                        <form method="POST" action="{{ route('notices.cancel', $notice) }}" onsubmit="return confirm(@js(__('Cancel this notice? It will not be sent.')));">
                            @csrf<button class="btn btn-sm btn-light text-danger">{{ __('Cancel') }}</button>
                        </form>
                    </div>
                @endcan
            @elseif($notice->sent_at)
                <div class="small text-muted">{{ __('Sent by :name on :date', ['name' => $notice->sender?->name ?? '—', 'date' => $notice->sent_at->format('Y-m-d H:i')]) }}</div>
            @endif
        </article>
    @empty
        <x-empty icon="send-check" :title="__('Nothing to send.')" />
    @endforelse
</x-section>
<div class="mt-3">{{ $notices->links() }}</div>
@endsection
