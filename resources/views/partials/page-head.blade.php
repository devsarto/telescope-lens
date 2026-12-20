{{-- A report page's head: what it is, its period, when it was loaded and a refresh.
     $page: the key in `pages`; $title; $sub: one line saying what the page shows;
     $periods: [hours, label] pairs, or [] for a page without a period. --}}
@php($periods = $periods ?? [[1, '1 hour'], [24, '24 hours'], [168, '7 days']])
<header class="ts-pg-head">
    <div class="ts-pg-title">
        <h2>{{ $title }}</h2>
        <p>{{ $sub }}</p>
    </div>
    <div class="ts-pg-tools">
        @if ($periods)
            <div class="ts-seg" role="group" aria-label="Period">
                @foreach ($periods as [$hours, $label])
                    <button type="button" class="ts-seg-btn" :class="{ active: pageHours.{{ $page }} === {{ $hours }} }"
                        :aria-pressed="pageHours.{{ $page }} === {{ $hours }}" @click="setPeriod('{{ $page }}', {{ $hours }})">{{ $label }}</button>
                @endforeach
            </div>
        @endif
        <span class="ts-pg-updated" aria-live="polite" x-text="pageUpdated('{{ $page }}')"></span>
        <button type="button" class="ts-pg-refresh" :class="{ busy: pageBusy('{{ $page }}') }" :disabled="pageBusy('{{ $page }}')"
            @click="loadPage('{{ $page }}')" title="This page does not refresh by itself">
            <svg width="13" height="13" viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="M13.5 8a5.5 5.5 0 1 1-1.6-3.9M13.5 2.5v3h-3" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
            Refresh
        </button>
    </div>
</header>
