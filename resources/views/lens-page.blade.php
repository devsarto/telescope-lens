<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20' fill='none'%3E%3Crect width='20' height='20' rx='5' fill='%234f46e5'/%3E%3Ccircle cx='10' cy='10' r='5.8' stroke='white' stroke-width='1.5'/%3E%3Ccircle cx='10' cy='10' r='2.4' fill='white'/%3E%3C/svg%3E">
    <title>Telescope Lens{{ config('app.name') ? ' - ' . config('app.name') : '' }}</title>

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:300,400,500,600" rel="stylesheet">
    {{ Laravel\Telescope\Telescope::css() }}
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>

    <style>
        @include('telescope-lens::partials.head-styles')
        @include('telescope-lens::partials.issues-styles')
        @include('telescope-lens::partials.pages-styles')
    </style>
</head>
<body>

{{-- Alpine.data() is the v3 best-practice pattern for named reusable components.   --}}
{{-- x-data references the registered name (no () call). Alpine runs its init() itself: an x-init="init()" here would run it twice (every listener, fetch and poll doubled). --}}
<div class="ts-page" x-data="telescopeLensPage" :class="{ 'ts-dark': darkMode }">

    @include('telescope-lens::partials.header')

    {{-- ─── Body ───────────────────────────────────────────── --}}
    <div class="ts-page-body">
        <div class="ts-main">

        {{-- ─── Explore view: search and inspect Telescope batches ─────────── --}}
        <div class="ts-view" x-show="view === 'explore'">

            @include('telescope-lens::partials.toolbar')
            @include('telescope-lens::partials.filter-panel')

            {{-- ─── Two panels: results (left) and details (right) ────── --}}
            <div class="ts-panels" @mouseup="endResize()" @mouseleave="endResize()" @mousemove="onResize($event)">

                @include('telescope-lens::partials.results-panel')

                {{-- ─── Resize handle (draggable divider) ────────────── --}}
                <div class="ts-resize-handle" @mousedown="startResize($event)" title="Drag to resize"></div>

                @include('telescope-lens::partials.detail-panel')

            </div>
        </div>

        @include('telescope-lens::partials.overview-view')
        @include('telescope-lens::partials.issues-view')
        @include('telescope-lens::partials.releases-view')
        @include('telescope-lens::partials.performance-view')
        @include('telescope-lens::partials.jobs-view')
        @include('telescope-lens::partials.http-view')
        @include('telescope-lens::partials.queries-view')
        @include('telescope-lens::partials.alerts-view')

        </div>
    </div>
</div>

<script>
{{-- PHP-injected constants and utility functions (require Blade rendering) --}}
@include('telescope-lens::js.constants')
@include('telescope-lens::js.waterfall')

{{-- Alpine.data() registration — component object built from focused method partials --}}
document.addEventListener('alpine:init', () => {
    Alpine.data('telescopeLensPage', () => ({
        @include('telescope-lens::js.methods.core')
        @include('telescope-lens::js.methods.search')
        @include('telescope-lens::js.methods.issues')
        @include('telescope-lens::js.methods.performance')
        @include('telescope-lens::js.methods.pages')
        @include('telescope-lens::js.methods.jobs')
        @include('telescope-lens::js.methods.overview')
        @include('telescope-lens::js.methods.detail')
        @include('telescope-lens::js.methods.helpers')
        @include('telescope-lens::js.methods.entry-view')
    }));
});
</script>
</body>
</html>
