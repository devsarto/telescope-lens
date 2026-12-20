{{-- A report page's loading, error and not-recording states. $page: the key in `pages`;
     $off: what to say when its numbers are not recorded (null when they always are). --}}
<div class="ts-skel" x-show="pages.{{ $page }}.status === 'loading'" aria-label="Loading" role="status">
    <span></span><span></span><span></span><span></span>
</div>
<div class="ts-pg-note error" role="alert" x-show="pages.{{ $page }}.status === 'error'" x-cloak>
    <span x-text="`Couldn't load this page (${pages.{{ $page }}.error}).` + (pages.{{ $page }}.data ? ' What is shown is from the last load.' : '')"></span>
    <button type="button" @click="loadPage('{{ $page }}')">Try again</button>
</div>
@if (! empty($off))
    <div class="ts-pg-note" x-show="pages.{{ $page }}.data && pages.{{ $page }}.data.enabled === false" x-cloak>{!! $off !!}</div>
@endif
