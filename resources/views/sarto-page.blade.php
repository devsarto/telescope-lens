<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>Telescope Sarto{{ config('app.name') ? ' - ' . config('app.name') : '' }}</title>

    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:300,400,500,600" rel="stylesheet">
    {{ Laravel\Telescope\Telescope::css() }}
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>

    <style>
        [x-cloak] { display: none !important; }

        /* ─── Page chrome ─────────────────────────────────────── */
        .ts-page { display: flex; flex-direction: column; height: 100vh; overflow: hidden; }
        .ts-page-body { display: flex; flex-direction: column; flex: 1; overflow: hidden; }

        /* ─── App header ────────────────────────────────────────── */
        .ts-app-header {
            border-bottom: 1px solid #e5e7eb;
            background: linear-gradient(180deg, #ffffff 0%, #f8fafc 100%);
            flex-shrink: 0;
        }
        .ts-app-header-inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            padding: 0.85rem 1rem;
        }
        .ts-brand {
            display: inline-flex;
            align-items: center;
            gap: 0.75rem;
            color: inherit;
            min-width: 0;
            text-decoration: none;
        }
        .ts-brand:hover { color: inherit; text-decoration: none; }
        .ts-brand-mark {
            display: inline-grid;
            place-items: center;
            width: 2.25rem;
            height: 2.25rem;
            border-radius: 0.75rem;
            color: #4f46e5;
            background: #eef2ff;
            border: 1px solid #dbe4ff;
            flex-shrink: 0;
        }
        .ts-brand-copy { min-width: 0; }
        .ts-brand-title {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            color: #111827;
            font-size: 0.98rem;
            font-weight: 600;
            letter-spacing: -0.01em;
            line-height: 1.2;
        }
        .ts-brand-subtitle {
            color: #6b7280;
            font-size: 0.76rem;
            line-height: 1.35;
            margin-top: 0.1rem;
        }
        .ts-header-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
            gap: 0.6rem;
            flex-wrap: wrap;
        }
        .ts-version-pill {
            color: #4338ca;
            background: #eef2ff;
            border: 1px solid #c7d2fe;
            border-radius: 999px;
            font-size: 0.68rem;
            font-weight: 600;
            line-height: 1;
            padding: 0.32rem 0.55rem;
            white-space: nowrap;
        }
        .ts-back-link {
            color: #4b5563;
            border: 1px solid #e0e3e8;
            border-radius: 999px;
            padding: 0.32rem 0.7rem;
            font-size: 0.78rem;
            font-weight: 500;
            text-decoration: none;
            white-space: nowrap;
            transition: background .15s, border-color .15s, color .15s;
        }
        .ts-back-link:hover {
            color: #111827;
            background: #f3f4f6;
            border-color: #d1d5db;
            text-decoration: none;
        }

        /* ─── Main content ─────────────────────────────────────── */
        .ts-main { flex: 1; display: flex; flex-direction: column; overflow: hidden; }

        /* ─── Top toolbar ──────────────────────────────────────── */
        .ts-toolbar {
            padding: 0.75rem 1rem;
            border-bottom: 1px solid #eaecef;
            display: flex;
            gap: 0.5rem;
            align-items: center;
            background: #fff;
            flex-shrink: 0;
            box-shadow: 0 1px 3px rgba(0,0,0,0.04);
        }
        /* ─── Search bar wrap (input + AI pill) ──────────────── */
        .ts-search-wrap {
            flex: 1;
            display: flex;
            align-items: center;
            border: 1.5px solid #e0e3e8;
            border-radius: 0.625rem;
            background: #f9fafb;
            padding: 0 0.625rem;
            gap: 0.5rem;
            transition: border-color 0.15s, box-shadow 0.15s, background 0.15s;
        }
        .ts-search-wrap:focus-within {
            border-color: #6366f1;
            background: #fff;
            box-shadow: 0 0 0 3px rgba(99,102,241,0.12);
        }
        .ts-search-input {
            flex: 1;
            border: 0;
            background: transparent;
            padding: 0.55rem 0.25rem;
            font-size: 0.9375rem;
            outline: none;
            color: #111827;
        }
        .ts-search-input::placeholder { color: #9ca3af; }
        /* AI toggle pill inside the search bar */
        .ts-ai-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            padding: 0.2rem 0.625rem;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 600;
            cursor: pointer;
            border: 1.5px solid #e0e3e8;
            background: #f3f4f6;
            color: #6b7280;
            white-space: nowrap;
            flex-shrink: 0;
            transition: all 0.15s;
            user-select: none;
        }
        .ts-ai-pill.active {
            background: linear-gradient(135deg, #6366f1, #7c3aed);
            color: #fff;
            border-color: transparent;
            box-shadow: 0 1px 4px rgba(99,102,241,0.35);
        }
        .ts-ai-pill:hover:not(.active) { background: #e5e7eb; border-color: #d1d5db; }
        .ts-btn {
            border: 0;
            border-radius: 0.5rem;
            font-size: 0.875rem;
            padding: 0.5rem 1rem;
            cursor: pointer;
            white-space: nowrap;
            font-weight: 600;
        }
        .ts-btn-primary { background: #6366f1; color: #fff; }
        .ts-btn-primary:hover { background: #4f46e5; }
        .ts-btn-muted { background: #f3f4f6; color: #374151; border: 1px solid #e5e7eb; }
        .ts-btn-muted:hover { background: #e5e7eb; }
        .ts-btn-sm { padding: 0.2rem 0.45rem; font-size: 0.75rem; font-weight: 500; }

        /* ─── Filter panel (now horizontal below toolbar) ────────── */
        .ts-filter-panel {
            border-bottom: 1px solid #eaecef;
            padding: 0.6rem 1rem;
            background: #f8f9fb;
            display: flex;
            gap: 1.5rem;
            overflow-x: auto;
            overflow-y: hidden;
            flex-shrink: 0;
            flex-wrap: wrap;
            align-items: center;
        }
        .ts-filter-group {
            display: flex;
            flex-direction: column;
            gap: 0.25rem;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .ts-filter-label { font-size: 0.7rem; font-weight: 600; color: #6b7280; text-transform: uppercase; letter-spacing: 0.05em; }
        .ts-filter-input, .ts-filter-select {
            border: 1px solid #e0e3e8;
            border-radius: 0.375rem;
            padding: 0.35rem 0.5rem;
            font-size: 0.875rem;
            background: #fff;
            outline: none;
            min-width: 120px;
            transition: border-color 0.12s;
        }
        .ts-filter-input:focus, .ts-filter-select:focus { border-color: #6366f1; box-shadow: 0 0 0 2px rgba(99,102,241,0.1); }

        /* ─── Main content with resizable panels ────────────────── */
        .ts-panels { display: flex; flex: 1; overflow: hidden; position: relative; }

        /* ─── Results panel (left/center) ──────────────────────── */
        .ts-results-panel { 
            flex: 1; 
            overflow-y: auto; 
            background: #fff; 
            border-right: 1px solid #eaecef;
            min-width: 0;
        }
        .ts-results-header {
            padding: 0.5rem 1rem;
            font-size: 0.75rem;
            color: #6b7280;
            border-bottom: 1px solid #f0f1f4;
            background: #f8f9fb;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.375rem;
        }
        .ts-load-more {
            width: 100%;
            padding: 0.75rem;
            text-align: center;
            border: 0;
            border-top: 1px solid #f0f1f4;
            background: #f8f9fb;
            color: #6366f1;
            font-size: 0.8125rem;
            font-weight: 500;
            cursor: pointer;
        }
        .ts-load-more:hover { background: #eef2ff; }
        .ts-entry-row {
            display: flex;
            align-items: flex-start;
            gap: 0.75rem;
            padding: 0.75rem 1rem;
            border: 1px solid #f0f1f4;
            cursor: pointer;
            transition: background 0.08s;
            width: 100%;
            text-align: left;
            background: transparent;
            border-left: 2px solid transparent;
        }
        .ts-entry-row:hover { background: #fafbff; }
        .ts-entry-row.selected { background: #eef2ff; border-left-color: #6366f1; }
        .ts-entry-meta { font-size: 0.72rem; color: #9ca3af; white-space: nowrap; }
        .ts-entry-title { font-size: 0.9375rem; font-weight: 500; color: #111827; word-break: break-all; }
        .ts-entry-sub { font-size: 0.8125rem; color: #6b7280; }

        /* ─── Type badges ──────────────────────────────────────── */
        .ts-badge {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            font-size: 0.65rem;
            font-weight: 600;
            padding: 0.15rem 0.4rem;
            border-radius: 0.25rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            white-space: nowrap;
        }
        /* Badge and chip colors are applied inline via typeBadgeStyle() for unified
           colors matching the timeline and correct dark-mode rendering. */

        /* ─── Resizable divider ────────────────────────────────────── */
        .ts-resize-handle {
            width: 4px;
            background: transparent;
            cursor: col-resize;
            transition: background 0.15s;
            flex-shrink: 0;
            user-select: none;
            position: relative;
        }
        .ts-resize-handle::after {
            content: '';
            position: absolute;
            inset: 0;
            background: #eaecef;
            transition: background 0.15s;
        }
        .ts-resize-handle:hover::after,
        .ts-resize-handle.dragging::after { background: #6366f1; }

        /* ─── Detail panel (right, resizable) ──────────────────────── */
        .ts-detail-panel {
            width: 60vw;
            min-width: 320px;
            max-width: calc(100vw - 200px);
            overflow-y: auto;
            background: #fff;
            display: flex;
            flex-direction: column;
        }
        .ts-detail-empty {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            height: 100%;
            color: #9ca3af;
            font-size: 0.875rem;
            gap: 0.5rem;
        }
        .ts-detail-tabs {
            display: flex;
            border-bottom: 1px solid #eaecef;
            background: #f8f9fb;
            flex-shrink: 0;
        }
        .ts-tab {
            border: 0;
            background: transparent;
            font-size: 0.8125rem;
            padding: 0.625rem 1rem;
            cursor: pointer;
            color: #6b7280;
            font-weight: 500;
            border-bottom: 2px solid transparent;
            transition: all 0.1s;
        }
        .ts-tab:hover { color: #374151; }
        .ts-tab.active { color: #6366f1; border-bottom-color: #6366f1; }
        .ts-tab-content { padding: 1rem; flex: 1; overflow-y: auto; }

        /* ─── Responsive design ───────────────────────────────────── */
        @media (max-width: 1024px) {
            .ts-filter-panel { gap: 1rem; padding: 0.5rem 1rem; }
            .ts-filter-group { min-width: 100px; }
            .ts-filter-input, .ts-filter-select { min-width: 80px; }
            .ts-detail-panel { width: 42vw; min-width: 280px; }
        }

        @media (max-width: 768px) {
            .ts-page { height: auto; }
            .ts-page-body { flex-direction: column; }
            .ts-panels { flex-direction: column; position: static; }
            .ts-results-panel { border-right: none; border-bottom: 1px solid #e5e7eb; flex: 0 1 auto; max-height: 50vh; }
            .ts-detail-panel { width: 100%; max-width: none; border-left: none; border-top: 1px solid #e5e7eb; flex: 0 1 auto; min-width: auto; }
            .ts-resize-handle { display: none; }
            .ts-filter-panel { flex-direction: column; align-items: stretch; gap: 0.75rem; }
            .ts-filter-group { flex-direction: row; align-items: center; gap: 0.5rem; }
            .ts-filter-label { min-width: 60px; }
            .ts-filter-input, .ts-filter-select { min-width: auto; flex: 1; }
        }

        @media (max-width: 480px) {
            .ts-toolbar { flex-wrap: wrap; gap: 0.35rem; }
            .ts-search-input { min-width: 100%; }
            .ts-mode-toggle { flex: 1; min-width: 100%; }
            .ts-btn { flex: 1; min-width: 100%; }
            .ts-filter-group { flex-direction: column; align-items: flex-start; }
        }


        /* ─── JSON content display ─────────────────────────────── */
        .ts-json {
            background: #1e293b;
            border-radius: 0.5rem;
            padding: 0.875rem;
            font-family: 'Fira Code', 'Consolas', monospace;
            font-size: 0.8rem;
            color: #e2e8f0;
            overflow-x: auto;
            white-space: pre;
            max-height: 400px;
            overflow-y: auto;
        }
        .ts-detail-link {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            font-size: 0.75rem;
            color: #6366f1;
            text-decoration: none;
        }
        .ts-detail-link:hover { text-decoration: underline; }
        .ts-detail-section-title {
            font-size: 0.785rem;
            font-weight: 600;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin: 1rem 0 0.4rem;
        }

        /* ─── Entry detail view: KV table, code blocks, badges ─── */
        .ts-kv-table {
            display: grid;
            grid-template-columns: max-content 1fr;
            gap: .15rem .875rem;
            font-size: .845rem;
            margin-bottom: .5rem;
        }
        .ts-kv-key {
            color: #6b7280;
            font-weight: 500;
            padding: .25rem 0;
            white-space: nowrap;
            align-self: start;
        }
        .ts-kv-val {
            color: #111827;
            padding: .25rem 0;
            word-break: break-word;
            font-family: 'Fira Code', 'Consolas', monospace;
            font-size: .8rem;
        }
        .ts-code-block { position: relative; margin-bottom: .75rem; }
        .ts-copy-btn {
            position: absolute;
            top: .55rem;
            right: .55rem;
            opacity: .85;
            background: rgba(255,255,255,0.08);
            border: 1px solid rgba(255,255,255,0.18);
            border-radius: .375rem;
            color: #cbd5e1;
            cursor: pointer;
            padding: .35rem .6rem;
            font-size: .72rem;
            font-weight: 600;
            line-height: 1;
            display: inline-flex;
            align-items: center;
            gap: .35rem;
            letter-spacing: .02em;
            transition: opacity .15s, background .15s, color .15s, border-color .15s, transform .12s;
            z-index: 1;
            font-family: inherit;
        }
        .ts-copy-btn:hover {
            background: rgba(255,255,255,0.18);
            border-color: rgba(255,255,255,0.32);
            color: #fff;
            opacity: 1;
        }
        .ts-copy-btn:active { transform: scale(.96); }
        .ts-copy-btn.copied {
            background: rgba(34,197,94,0.18);
            border-color: rgba(34,197,94,0.4);
            color: #86efac;
            opacity: 1;
        }
        .ts-copy-btn.copied svg { stroke: #86efac; }
        .ts-badge-list { display: flex; flex-wrap: wrap; gap: .3rem; margin-bottom: .5rem; }
        .ts-chip-plain {
            font-size: .78rem;
            padding: .22rem .55rem;
            border-radius: .25rem;
            background: #f3f4f6;
            color: #374151;
            border: 1px solid #e5e7eb;
        }
        .ts-preview-block {
            background: #1e293b;
            border-radius: .5rem;
            padding: .5rem 0;
            font-family: 'Fira Code', 'Consolas', monospace;
            font-size: .78rem;
            overflow-x: auto;
            margin-bottom: .75rem;
        }
        .ts-preview-line { display: flex; gap: .75rem; line-height: 1.8; padding: 0 .75rem; }
        .ts-preview-line-num { color: #4b5563; min-width: 2.5rem; text-align: right; user-select: none; flex-shrink: 0; }
        .ts-preview-line-code { color: #e2e8f0; white-space: pre; }
        .ts-preview-line.active { background: rgba(239,68,68,0.2); border-left: 2px solid #ef4444; padding-left: calc(.75rem - 2px); }
        .ts-preview-line.active .ts-preview-line-num { color: #f87171; }
        .ts-preview-line.active .ts-preview-line-code { color: #fca5a5; font-weight: 600; }

        /* ─── Log level alert banner ───────────────────────────── */
        .ts-log-alert {
            padding: .625rem .875rem;
            border-radius: .375rem;
            border-left: 3px solid;
            margin-bottom: .625rem;
            font-size: .87rem;
            word-break: break-word;
            line-height: 1.5;
        }
        .ts-log-alert-header {
            display: flex;
            align-items: center;
            gap: .5rem;
            margin-bottom: .35rem;
        }
        .ts-log-alert-label {
            font-size: .72rem;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            padding: .1rem .45rem;
            border-radius: .25rem;
            background: currentColor;
            color: inherit;
            opacity: .9;
            mix-blend-mode: normal;
            /* invert trick: use the border-color as bg, text stays readable */
            background: rgba(0,0,0,0.12);
            border: 1px solid currentColor;
        }
        .ts-log-alert-message { font-weight: 500; }
        .ts-log-debug   { background:rgba(156,163,175,.1); border-color:#9ca3af; color:#4b5563; }
        .ts-log-info    { background:rgba(59,130,246,.08); border-color:#3b82f6; color:#1d4ed8; }
        .ts-log-notice  { background:rgba(6,182,212,.08);  border-color:#06b6d4; color:#0e7490; }
        .ts-log-warning { background:rgba(245,158,11,.1);  border-color:#f59e0b; color:#92400e; }
        .ts-log-error   { background:rgba(239,68,68,.09);  border-color:#ef4444; color:#dc2626; }
        .ts-log-critical,.ts-log-alert-lvl,.ts-log-emergency { background:rgba(239,68,68,.13); border-color:#dc2626; color:#b91c1c; }

        /* ─── Log level pill (timeline card inline badge) ──────── */
        .ts-log-level-pill {
            display: inline-block;
            font-size: .68rem;
            font-weight: 700;
            letter-spacing: .07em;
            padding: .08rem .42rem;
            border-radius: .25rem;
            margin-bottom: .2rem;
            text-transform: uppercase;
        }
        .ts-log-pill-debug   { background:rgba(156,163,175,.15); color:#4b5563; }
        .ts-log-pill-info    { background:rgba(59,130,246,.12);  color:#1d4ed8; }
        .ts-log-pill-notice  { background:rgba(6,182,212,.12);   color:#0e7490; }
        .ts-log-pill-warning { background:rgba(245,158,11,.15);  color:#92400e; }
        .ts-log-pill-error   { background:rgba(239,68,68,.12);   color:#dc2626; }
        .ts-log-pill-critical,.ts-log-pill-alert,.ts-log-pill-alert-lvl,.ts-log-pill-emergency { background:rgba(239,68,68,.18); color:#b91c1c; }
        .ts-dark .ts-log-pill-debug   { background:rgba(156,163,175,.15); color:#9ca3af; }
        .ts-dark .ts-log-pill-info    { background:rgba(59,130,246,.18);  color:#93c5fd; }
        .ts-dark .ts-log-pill-notice  { background:rgba(6,182,212,.18);   color:#67e8f9; }
        .ts-dark .ts-log-pill-warning { background:rgba(245,158,11,.18);  color:#fcd34d; }
        .ts-dark .ts-log-pill-error   { background:rgba(239,68,68,.18);   color:#fca5a5; }
        .ts-dark .ts-log-pill-critical,.ts-dark .ts-log-pill-alert,.ts-dark .ts-log-pill-alert-lvl,.ts-dark .ts-log-pill-emergency { background:rgba(239,68,68,.22); color:#fca5a5; }

        /* ─── Batch Tree ───────────────────────────────────────── */
        .ts-tree-primary {
            padding: 0.75rem;
            background: #f8faff;
            border: 1px solid #c7d2fe;
            border-radius: 0.5rem;
            margin-bottom: 0.75rem;
        }
        .ts-tree-section {
            border: 1px solid #e5e7eb;
            border-radius: 0.375rem;
            overflow: hidden;
            margin-bottom: 0.5rem;
        }
        .ts-tree-section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.5rem 0.75rem;
            background: #f9fafb;
            cursor: pointer;
            font-size: 0.8125rem;
            font-weight: 500;
            color: #374151;
            border: 0;
            width: 100%;
            text-align: left;
        }
        .ts-tree-section-header:hover { background: #f3f4f6; }
        .ts-tree-row {
            padding: 0.55rem 0.85rem;
            border-top: 1px solid #f3f4f6;
            font-size: 0.78rem;
            color: #374151;
            display: flex;
            align-items: flex-start;
            gap: 0.6rem;
            line-height: 1.6;
        }
        .ts-tree-row:hover { background: #f9fafb; }
        .ts-tree-row-content { flex: 1; word-break: break-all; line-height: 1.45; }
        .ts-tree-row-meta { font-size: 0.7rem; color: #9ca3af; white-space: nowrap; }
        .ts-tree-expanded {
            background: #1e293b;
            padding: 1rem 1.15rem;
            font-family: 'SFMono-Regular', Menlo, Monaco, Consolas, monospace;
            font-size: 0.82rem;
            color: #e2e8f0;
            white-space: pre;
            overflow: auto;
            max-height: 70vh;
            line-height: 1.65;
            border-radius: .5rem;
            tab-size: 2;
        }

        /* ─── Timeline ─────────────────────────────────────────── */
        .ts-timeline { position: relative; }
        .ts-perf-summary {
            display: flex;
            flex-wrap: wrap;
            gap: 0.5rem;
            padding: 0.5rem 0;
            margin-bottom: 0.5rem;
            border-bottom: 1px solid #f0f1f4;
        }
        .ts-perf-pill {
            display: inline-flex;
            align-items: center;
            gap: 0.2rem;
            font-size: 0.7rem;
            font-weight: 600;
            padding: 0.2rem 0.5rem;
            border-radius: 999px;
            background: #f3f4f6;
            color: #374151;
        }
        .ts-perf-pill.warn  { background: #fef3c7; color: #92400e; }
        .ts-perf-pill.danger { background: #fee2e2; color: #991b1b; }
        .ts-dur-bar {
            display: inline-block;
            height: 3px;
            border-radius: 2px;
            vertical-align: middle;
            margin-left: 0.25rem;
            min-width: 2px;
        }
        .ts-badge-slow    { background:#fee2e2;color:#b91c1c;font-size:.6rem;padding:.1rem .35rem;border-radius:.25rem;font-weight:700; }
        .ts-badge-dup     { background:#fef3c7;color:#92400e;font-size:.6rem;padding:.1rem .35rem;border-radius:.25rem;font-weight:700; }
        .ts-badge-n1      { background:#fde8d8;color:#c2410c;font-size:.6rem;padding:.1rem .35rem;border-radius:.25rem;font-weight:700; }
        .ts-origin {
            font-size: 0.77rem;
            font-family: monospace;
            color: #6366f1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            cursor: pointer;
        }
        /* Two-line origin: primary (Class@method) above, file:line below */
        .ts-origin-stack {
            display: flex;
            flex-direction: column;
            gap: .12rem;
            margin-top: .3rem;
            line-height: 1.5;
            cursor: pointer;
            min-width: 0;
        }
        .ts-origin-primary {
            font-size: .85rem;
            font-weight: 500;
            color: #4f46e5;
            font-family: 'SFMono-Regular', Menlo, Monaco, Consolas, monospace;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            letter-spacing: -.01em;
        }
        .ts-origin-secondary {
            font-size: .72rem;
            color: #94a3b8;
            font-family: 'SFMono-Regular', Menlo, Monaco, Consolas, monospace;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .ts-timeline-item {
            display: flex;
            gap: 0.85rem;
            padding: 0.85rem 0;
            align-items: flex-start;
            cursor: pointer;
            line-height: 1.55;
        }
        .ts-timeline-item + .ts-timeline-item { border-top: 1px solid #f3f4f6; }
        .ts-timeline-item:hover .ts-timeline-summary { color: #111827; }
        .ts-timeline-delta {
            width: 52px;
            min-width: 52px;
            text-align: right;
            font-family: monospace;
            font-size: 0.7rem;
            color: #9ca3af;
            padding-top: 0.1rem;
        }
        .ts-timeline-dot {
            width: 2px;
            min-width: 2px;
            background: #e5e7eb;
            margin: 0 0.25rem;
            align-self: stretch;
        }
        .ts-timeline-body { flex: 1; min-width: 0; }
        .ts-timeline-summary { font-size: 0.92rem; color: #374151; word-break: break-all; line-height: 1.55; }
        /* Utility classes to replace hardcoded inline colors */
        .ts-timeline-dur  { color: #374151; font-weight: 600; }
        .ts-sub-text      { font-size: .75rem; color: #6b7280; }
        .ts-batch-id-line { font-size: .78rem; color: #6b7280; margin-top: .5rem; }
        .ts-timeline-inline-json {
            background: #1e293b;
            padding: 1rem 1.15rem;
            font-family: 'SFMono-Regular', Menlo, Monaco, Consolas, monospace;
            font-size: 0.82rem;
            color: #e2e8f0;
            white-space: pre;
            overflow: auto;
            max-height: 70vh;
            line-height: 1.65;
            border-radius: .5rem;
            margin-top: .5rem;
            tab-size: 2;
        }
        .ts-timeline-sep { height: 1px; background: #f3f4f6; margin: 0.125rem 0 0.125rem 76px; }
        /* Pinned root entry at top of timeline */
        .ts-timeline-root-item {
            background: #f8faff;
            border: 1.5px solid #c7d2fe;
            border-radius: 0.5rem;
            padding: 0.5rem 0.5rem 0.5rem 0;
            margin-bottom: 0.75rem;
        }
        .ts-timeline-root-label {
            font-size: 0.65rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: #6366f1;
            margin-bottom: 0.2rem;
        }
        /* Tree query row extras */
        .ts-tree-origin {
            font-size: 0.76rem;
            font-family: monospace;
            color: #6366f1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .ts-tree-badges { display: inline-flex; gap: .25rem; margin-left: .25rem; }

        /* ─── Batch cards (batch view) ─────────────────────────── */
        .ts-batch-card { flex-direction: column; align-items: stretch; gap: 0.42rem; }
        .ts-acc-top {
            display: flex;
            align-items: center;
            gap: 0.4rem;
            margin-bottom: 0.28rem;
        }
        .ts-acc-title {
            flex: 1;
            font-size: 0.9375rem;
            font-weight: 600;
            color: #111827;
            line-height: 1.35;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            min-width: 0;
        }
        .ts-acc-time {
            font-size: 0.72rem;
            color: #9ca3af;
            white-space: nowrap;
            flex-shrink: 0;
            padding-right: 0.25rem;
        }
        .ts-acc-sub {
            font-size: 0.8125rem;
            color: #6b7280;
            margin-bottom: 0.45rem;
            line-height: 1.45;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .ts-acc-chips { display: flex; flex-wrap: wrap; gap: 0.25rem; }
        .ts-chip {
            display: inline-flex;
            align-items: center;
            gap: 0.2rem;
            font-size: 0.65rem;
            font-weight: 600;
            padding: 0.15rem 0.4rem;
            border-radius: 0.25rem;
            letter-spacing: 0.03em;
        }
        /* Chip colors applied inline via typeBadgeStyle() — see badge note above. */

        .ts-empty { padding: 2rem; text-align: center; color: #9ca3af; font-size: 0.875rem; }
        .ts-loading { display: flex; gap: 0.375rem; align-items: center; padding: 1.5rem; color: #6b7280; font-size: 0.875rem; }
        .ts-spinner {
            width: 16px; height: 16px;
            border: 2px solid #e5e7eb;
            border-top-color: #6366f1;
            border-radius: 50%;
            animation: spin 0.7s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }

        /* ─── HTTP status badges ───────────────────────────────── */
        .ts-status { font-size: 0.7rem; font-weight: 600; padding: 0.1rem 0.35rem; border-radius: 0.25rem; }
        .ts-status-2xx { background: #dcfce7; color: #166534; }
        .ts-status-3xx { background: #fef9c3; color: #854d0e; }
        .ts-status-4xx { background: #fee2e2; color: #b91c1c; }
        .ts-status-5xx { background: #fee2e2; color: #7f1d1d; }

        /* ─── Timeline entry type-colored left bar ─────────────── */
        .ts-timeline-item {
            display: flex;
            gap: 0.85rem;
            padding: 0.7rem 0.5rem 0.7rem 0;
            align-items: stretch;
            cursor: pointer;
            border-radius: 0.375rem;
            transition: background 0.07s;
        }
        .ts-timeline-item > .ts-timeline-delta { flex: 0 0 64px; }
        .ts-timeline-item > .ts-timeline-body-col { flex: 1 1 auto; min-width: 0; }
        .ts-timeline-item > .ts-timeline-lane {
            flex: 0 0 clamp(240px, 38%, 520px);
            position: relative;
            display: flex;
            align-items: center;
            min-height: 100%;
            padding-left: 0.5rem;
            border-left: 1px dashed #e5e7eb;
        }
        .ts-timeline-lane .ts-wf-track {
            width: 100%;
            margin: 0;
        }
        .ts-wf-axis-row {
            display: flex;
            gap: 0.85rem;
            padding: 0 0.5rem 0 0;
            margin-bottom: 0.25rem;
        }
        .ts-wf-axis-row > .ts-wf-axis-spacer { flex: 1 1 auto; min-width: 0; }
        .ts-wf-axis-row > .ts-wf-axis-spacer-delta { flex: 0 0 64px; }
        .ts-wf-axis-row > .ts-wf-axis-lane {
            flex: 0 0 clamp(240px, 38%, 520px);
            padding-left: 0.5rem;
            border-left: 1px dashed #e5e7eb;
        }
        .ts-wf-axis-row .ts-wf-axis { margin: 0; }
        .ts-timeline-item:hover { background: #f8faff; }
        .ts-timeline-entry-wrap {
            display: flex;
            gap: 0;
            border-radius: 0.375rem;
            overflow: hidden;
            margin-bottom: 0.125rem;
        }
        .ts-timeline-type-bar {
            width: 3px;
            flex-shrink: 0;
            border-radius: 2px 0 0 2px;
        }

        /* ─── Waterfall (proper time-positioned bars) ──────────── */
        .ts-wf-axis {
            position: relative;
            height: 18px;
            margin: 0.25rem 0 0.5rem 0;
            border-bottom: 1px dashed #e5e7eb;
            font-family: 'Fira Code', 'Cascadia Code', monospace;
            font-size: 0.62rem;
            color: #9ca3af;
        }
        .ts-wf-tick {
            position: absolute;
            top: 0;
            transform: translateX(-50%);
            white-space: nowrap;
        }
        .ts-wf-tick::before {
            content: "";
            position: absolute;
            left: 50%;
            top: 12px;
            width: 1px;
            height: 6px;
            background: #d1d5db;
        }
        .ts-wf-track {
            position: relative;
            height: 14px;
            background: #f3f4f6;
            border: 1px solid #e5e7eb;
            border-radius: 3px;
            overflow: hidden;
            margin-top: 0.4rem;
        }
        .ts-wf-fill {
            position: absolute;
            top: 0;
            bottom: 0;
            border-radius: 3px;
            min-width: 2px;
            transition: opacity 0.15s;
        }
        .ts-wf-fill:hover { opacity: 1 !important; filter: brightness(1.1); }
        .ts-wf-fill.slow {
            box-shadow: 0 0 0 1px #b91c1c inset, 0 0 4px rgba(185,28,28,.4);
        }

        /* ─── Performance / bottleneck panel ───────────────────── */
        .ts-perf-panel {
            border: 1px solid #e2e8f0;
            border-radius: 0.75rem;
            background: #fff;
            margin: 0.5rem 0 1rem 0;
            overflow: hidden;
            box-shadow: 0 1px 2px rgba(15,23,42,0.04);
        }
        .ts-perf-panel-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0.75rem 0.9rem;
            background: #f8fafc;
            border-bottom: 1px solid #e2e8f0;
            font-size: 0.78rem;
            font-weight: 500;
            color: #374151;
            letter-spacing: 0.02em;
        }
        .ts-perf-panel-head .ts-perf-status {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            font-weight: 600;
            font-size: 0.72rem;
        }
        .ts-perf-status-dot {
            width: 8px; height: 8px;
            border-radius: 50%;
            display: inline-block;
        }
        .ts-perf-status-dot.ok    { background: #16a34a; }
        .ts-perf-status-dot.warn  { background: #d97706; }
        .ts-perf-status-dot.high  { background: #dc2626; box-shadow: 0 0 0 3px rgba(220,38,38,.18); }

        .ts-perf-tiles {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(110px, 1fr));
            gap: 0.5rem;
            padding: 0.75rem 0.85rem;
            border-bottom: 1px solid #f1f3f5;
        }
        .ts-perf-tile {
            background: #f8fafc;
            border: 1px solid #eef2f7;
            border-radius: 0.5rem;
            padding: 0.5rem 0.65rem;
            line-height: 1.45;
        }
        .ts-perf-tile-label {
            font-size: 0.62rem;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            font-weight: 600;
        }
        .ts-perf-tile-value {
            font-size: 1rem;
            font-weight: 700;
            color: #111827;
            margin-top: 0.15rem;
            font-variant-numeric: tabular-nums;
        }
        .ts-perf-tile-value.danger { color: #b91c1c; }
        .ts-perf-tile-value.warn   { color: #b45309; }
        .ts-perf-tile-sub {
            font-size: 0.65rem;
            color: #9ca3af;
            margin-top: 0.1rem;
        }

        .ts-perf-section {
            padding: 0.65rem 0.85rem;
            border-bottom: 1px solid #f1f3f5;
        }
        .ts-perf-section:last-child { border-bottom: 0; }
        .ts-perf-section-title {
            font-size: 0.7rem;
            font-weight: 600;
            color: #6b7280;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            margin-bottom: 0.45rem;
        }
        .ts-perf-issue-row {
            display: grid;
            grid-template-columns: 16px 1fr auto;
            gap: 0.55rem;
            align-items: start;
            padding: 0.4rem 0;
            border-top: 1px solid #f3f4f6;
            font-size: 0.78rem;
            line-height: 1.55;
        }
        .ts-perf-issue-row:first-child { border-top: 0; }
        .ts-perf-issue-row .ts-perf-status-dot { margin-top: 0.45rem; }
        .ts-perf-issue-type {
            font-weight: 600;
            color: #111827;
            text-transform: capitalize;
        }
        .ts-perf-issue-msg { color: #4b5563; }
        .ts-perf-offender {
            display: grid;
            grid-template-columns: 60px 1fr auto;
            gap: 0.6rem;
            padding: 0.5rem 0;
            border-top: 1px solid #f3f4f6;
            align-items: start;
            font-size: 0.74rem;
            line-height: 1.55;
        }
        .ts-perf-offender:first-child { border-top: 0; }
        .ts-perf-offender-time {
            font-family: 'Fira Code', monospace;
            font-weight: 700;
            color: #b91c1c;
            font-variant-numeric: tabular-nums;
            text-align: right;
        }
        .ts-perf-offender-sql {
            font-family: 'Fira Code', monospace;
            color: #1f2937;
            white-space: pre-wrap;
            word-break: break-word;
            overflow: hidden;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
        }
        .ts-perf-offender-meta {
            font-size: 0.66rem;
            color: #6b7280;
            margin-top: 0.2rem;
            font-family: 'Fira Code', monospace;
        }
        .ts-perf-offender-jump {
            font-size: 0.7rem;
            color: #6366f1;
            background: none;
            border: 1px solid #e0e3e8;
            border-radius: 0.25rem;
            padding: 0.15rem 0.45rem;
            cursor: pointer;
            white-space: nowrap;
        }
        .ts-perf-offender-jump:hover { background: #eef2ff; border-color: #c7d2fe; }

        /* ─── Spacing pass: more breathing room ────────────────── */
        .ts-page { line-height: 1.6; }
        .ts-acc-card { padding: 0.85rem 1rem; }
        .ts-acc-chips { margin-top: 0.45rem; }
        .ts-detail-pane { line-height: 1.65; }
        .ts-detail-pane h4 { margin: 0.85rem 0 0.45rem; }
        .ts-detail-pane .ts-section { margin-bottom: 1rem; }
        .ts-stack-frame-body { padding: 0.5rem 0.65rem; line-height: 1.55; }
        .ts-timeline-sep { height: 0.5rem; }

        /* ─── Pretty exception/log stack trace ─────────────────── */
        .ts-stack-wrap {
            margin-top: 0.375rem;
            border: 1px solid #e5e7eb;
            border-radius: 0.375rem;
            overflow: hidden;
            font-family: 'Fira Code', 'Cascadia Code', 'Consolas', monospace;
        }
        .ts-stack-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 0.3rem 0.625rem;
            background: #f8f9fb;
            border-bottom: 1px solid #e5e7eb;
            font-size: 0.7rem;
            font-weight: 600;
            color: #6b7280;
            cursor: pointer;
            user-select: none;
        }
        .ts-stack-header:hover { background: #f0f1f5; }
        .ts-stack-frame {
            display: flex;
            gap: 0;
            border-top: 1px solid #f3f4f6;
        }
        .ts-stack-frame:first-child { border-top: 0; }
        .ts-stack-frame-gutter {
            width: 3px;
            flex-shrink: 0;
        }
        .ts-stack-frame.app .ts-stack-frame-gutter { background: #6366f1; }
        .ts-stack-frame.vendor .ts-stack-frame-gutter { background: #e5e7eb; }
        .ts-stack-frame-body {
            flex: 1;
            padding: 0.45rem 0.625rem;
            min-width: 0;
        }
        .ts-stack-frame.vendor .ts-stack-frame-body { opacity: 0.45; }
        /* App frame: prominent class name + method + location */
        .ts-stack-class-short {
            font-size: .93rem;
            font-weight: 500;
            color: #3730a3;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .ts-stack-method-row { display: flex; align-items: baseline; gap: .35rem; flex-wrap: wrap; margin-top: .05rem; }
        .ts-stack-method {
            font-size: .845rem;
            font-weight: 400;
            color: #1f2937;
            font-family: 'Fira Code', 'Consolas', monospace;
        }
        .ts-stack-ns { font-size: .75rem; color: #9ca3af; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ts-stack-location {
            font-size: .82rem;
            color: #6366f1;
            margin-top: .15rem;
            font-family: 'Fira Code', 'Consolas', monospace;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .ts-stack-line-badge { font-weight: 500; color: #4f46e5; font-size: .82rem; }
        /* Vendor frame: compact */
        .ts-stack-func {
            font-size: 0.8rem;
            font-weight: 500;
            color: #1e293b;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .ts-stack-frame.app .ts-stack-func { color: #3730a3; }
        .ts-stack-loc {
            font-size: 0.72rem;
            color: #6b7280;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .ts-stack-line-num {
            display: inline-block;
            background: #e0e7ff;
            color: #3730a3;
            border-radius: 0.2rem;
            padding: 0 0.25rem;
            font-size: 0.76rem;
            font-weight: 500;
            margin-left: 0.25rem;
        }
        .ts-stack-frame.vendor .ts-stack-line-num { background: #f3f4f6; color: #6b7280; }

        /* ─── Dark theme ───────────────────────────────────────── */
        .ts-dark {
            --ts-bg:         #0f172a;
            --ts-bg-2:       #1e293b;
            --ts-bg-3:       #273548;
            --ts-border:     #334155;
            --ts-border-2:   #475569;
            --ts-text:       #e2e8f0;
            --ts-text-muted: #94a3b8;
            --ts-text-dim:   #64748b;
            --ts-accent:     #818cf8;
            --ts-accent-bg:  rgba(99,102,241,0.15);
            --ts-hover:      rgba(255,255,255,0.04);
            --ts-selected:   rgba(99,102,241,0.18);
            background: var(--ts-bg);
            color: var(--ts-text);
        }
        .ts-dark .ts-toolbar,
        .ts-dark .ts-filter-panel,
        .ts-dark .ts-results-panel,
        .ts-dark .ts-detail-panel,
        .ts-dark .ts-results-header { background: var(--ts-bg-2); border-color: var(--ts-border); color: var(--ts-text); }
        .ts-dark .ts-app-header { background: linear-gradient(180deg, #111c31 0%, #0f172a 100%); border-color: var(--ts-border); color: var(--ts-text); }
        .ts-dark .ts-brand-title { color: var(--ts-text); }
        .ts-dark .ts-brand-subtitle { color: var(--ts-text-muted); }
        .ts-dark .ts-brand-mark { background: rgba(99,102,241,0.16); border-color: rgba(129,140,248,0.32); color: #a5b4fc; }
        .ts-dark .ts-version-pill { background: rgba(99,102,241,0.16); border-color: rgba(129,140,248,0.32); color: #c7d2fe; }
        .ts-dark .ts-back-link { background: transparent; border-color: var(--ts-border); color: var(--ts-text-muted); }
        .ts-dark .ts-back-link:hover { background: var(--ts-bg-3); border-color: var(--ts-border-2); color: var(--ts-text); }
        .ts-dark .ts-toolbar { box-shadow: 0 1px 3px rgba(0,0,0,0.3); border-bottom-color: var(--ts-border); }
        .ts-dark .ts-search-wrap { background: var(--ts-bg); border-color: var(--ts-border); }
        .ts-dark .ts-search-wrap:focus-within { border-color: var(--ts-accent); box-shadow: 0 0 0 3px rgba(129,140,248,0.15); }
        .ts-dark .ts-search-input { color: var(--ts-text); }
        .ts-dark .ts-search-input::placeholder { color: var(--ts-text-dim); }
        .ts-dark .ts-filter-input, .ts-dark .ts-filter-select { background: var(--ts-bg); border-color: var(--ts-border); color: var(--ts-text); }
        .ts-dark .ts-filter-input[type="date"] { color-scheme: dark; }
        .ts-dark .ts-filter-label { color: var(--ts-text-muted); }
        .ts-dark .ts-filter-input:focus, .ts-dark .ts-filter-select:focus { border-color: var(--ts-accent); }
        .ts-dark .ts-entry-row { border-color: var(--ts-border); background: transparent; }
        .ts-dark .ts-entry-row:hover { background: var(--ts-hover); }
        .ts-dark .ts-entry-row.selected { background: var(--ts-selected); border-left-color: var(--ts-accent); }
        .ts-dark .ts-acc-title, .ts-dark .ts-entry-title { color: var(--ts-text); }
        .ts-dark .ts-acc-sub, .ts-dark .ts-entry-sub, .ts-dark .ts-acc-time { color: var(--ts-text-muted); }
        .ts-dark .ts-load-more { background: var(--ts-bg-2); border-top-color: var(--ts-border); color: var(--ts-accent); }
        .ts-dark .ts-load-more:hover { background: var(--ts-bg-3); }
        .ts-dark .ts-detail-tabs { background: var(--ts-bg-2); border-bottom-color: var(--ts-border); }
        .ts-dark .ts-tab { color: var(--ts-text-muted); }
        .ts-dark .ts-tab:hover { color: var(--ts-text); }
        .ts-dark .ts-tab.active { color: var(--ts-accent); border-bottom-color: var(--ts-accent); }
        .ts-dark .ts-tab-content { background: var(--ts-bg); }
        .ts-dark .ts-detail-empty { color: var(--ts-text-dim); }
        .ts-dark .ts-tree-primary { background: rgba(99,102,241,0.1); border-color: rgba(99,102,241,0.3); }
        .ts-dark .ts-tree-section { border-color: var(--ts-border); }
        .ts-dark .ts-tree-section-header { background: var(--ts-bg-2); color: var(--ts-text); }
        .ts-dark .ts-tree-section-header:hover { background: var(--ts-bg-3); }
        .ts-dark .ts-tree-row { border-top-color: var(--ts-border); color: var(--ts-text); }
        .ts-dark .ts-tree-row:hover { background: var(--ts-hover); }
        .ts-dark .ts-tree-row-meta { color: var(--ts-text-dim); }
        .ts-dark .ts-timeline-item:hover { background: var(--ts-hover); }
        /* Fix specificity: light-mode hover darkens summary text; override for dark */
        .ts-dark .ts-timeline-item:hover .ts-timeline-summary { color: var(--ts-text); }
        .ts-dark .ts-timeline-root-item { background: rgba(99,102,241,0.1); border-color: rgba(99,102,241,0.3); }
        .ts-dark .ts-timeline-sep { background: var(--ts-border); }
        .ts-dark .ts-timeline-summary { color: var(--ts-text); }
        .ts-dark .ts-timeline-lane { border-left-color: var(--ts-border); }
        .ts-dark .ts-wf-axis { border-bottom-color: var(--ts-border-2); color: var(--ts-text-dim); }
        .ts-dark .ts-wf-tick::before { background: var(--ts-border-2); }
        .ts-dark .ts-wf-track { background: #0f172a; border-color: var(--ts-border); }
        /* Duration text (was inline #374151 — dark gray, invisible on dark bg) */
        .ts-dark .ts-timeline-dur  { color: var(--ts-text-muted) !important; }
        /* Sub-text utility (was inline #6b7280 / #9ca3af) */
        .ts-dark .ts-sub-text      { color: var(--ts-text-muted) !important; }
        /* Batch-id line in detail panel */
        .ts-dark .ts-batch-id-line { color: var(--ts-text-muted) !important; }
        /* Detail panel elements */
        .ts-dark .ts-detail-link { color: #a5b4fc; }
        .ts-dark .ts-detail-section-title { color: var(--ts-text-muted); }
        .ts-dark .ts-preview-line-num { color: var(--ts-text-dim); }
        .ts-dark .ts-code-block { background: #0d1829; border: 1px solid var(--ts-border); }
        .ts-dark .ts-copy-btn { background: rgba(255,255,255,0.06); color: var(--ts-text-muted); }
        .ts-dark .ts-copy-btn:hover { background: rgba(255,255,255,0.15); color: var(--ts-text); }
        .ts-dark .ts-perf-summary { border-bottom-color: var(--ts-border); }
        .ts-dark .ts-perf-pill { background: var(--ts-bg-3); color: var(--ts-text-muted); }
        .ts-dark .ts-perf-pill.warn { background: rgba(245,158,11,0.15); color: #fbbf24; }
        .ts-dark .ts-perf-pill.danger { background: rgba(239,68,68,0.15); color: #f87171; }
        .ts-dark .ts-origin, .ts-dark .ts-tree-origin { color: #a5b4fc; }
        .ts-dark .ts-origin-primary { color: #a5b4fc; }
        .ts-dark .ts-origin-secondary { color: #64748b; }
        .ts-dark .ts-timeline-item + .ts-timeline-item { border-top-color: var(--ts-border); }
        .ts-dark .ts-stack-wrap { border-color: var(--ts-border); }
        .ts-dark .ts-stack-header { background: var(--ts-bg-2); border-bottom-color: var(--ts-border); color: var(--ts-text-muted); }
        .ts-dark .ts-stack-header:hover { background: var(--ts-bg-3); }
        .ts-dark .ts-stack-frame { border-top-color: var(--ts-border); }
        .ts-dark .ts-stack-frame-body { background: var(--ts-bg); }
        .ts-dark .ts-stack-func { color: var(--ts-text); }
        .ts-dark .ts-stack-frame.app .ts-stack-func { color: #a5b4fc; }
        .ts-dark .ts-stack-loc { color: var(--ts-text-dim); }
        .ts-dark .ts-stack-line-num { background: rgba(99,102,241,0.2); color: #a5b4fc; }
        .ts-dark .ts-stack-frame.vendor .ts-stack-line-num { background: var(--ts-bg-3); color: var(--ts-text-dim); }
        .ts-dark .ts-btn-muted { background: var(--ts-bg-3); color: var(--ts-text); border-color: var(--ts-border); }
        .ts-dark .ts-btn-muted:hover { background: var(--ts-border); }
        .ts-dark .ts-ai-pill { background: var(--ts-bg-3); border-color: var(--ts-border); color: var(--ts-text-muted); }
        .ts-dark .ts-ai-pill:hover:not(.active) { background: var(--ts-border); }
        .ts-dark .ts-json { background: #0d1829; }
        .ts-dark .ts-timeline-inline-json { background: #0d1829; }
        .ts-dark .ts-tree-expanded { background: #0d1829; }
        /* Detail view dark */
        .ts-dark .ts-kv-key { color: var(--ts-text-muted); }
        .ts-dark .ts-kv-val { color: var(--ts-text); }
        .ts-dark .ts-chip-plain { background: var(--ts-bg-3); color: var(--ts-text-muted); border-color: var(--ts-border); }
        /* Log level dark */
        .ts-dark .ts-log-debug   { color: #9ca3af; }
        .ts-dark .ts-log-info    { color: #93c5fd; background: rgba(59,130,246,.1); }
        .ts-dark .ts-log-notice  { color: #67e8f9; background: rgba(6,182,212,.1); }
        .ts-dark .ts-log-warning { color: #fcd34d; background: rgba(245,158,11,.12); }
        .ts-dark .ts-log-error   { color: #fca5a5; background: rgba(239,68,68,.1); }
        .ts-dark .ts-log-critical,.ts-dark .ts-log-alert-lvl,.ts-dark .ts-log-emergency { color: #fca5a5; background: rgba(239,68,68,.15); }
        /* Stack trace dark */
        .ts-dark .ts-stack-class-short { color: #a5b4fc; }
        .ts-dark .ts-stack-method { color: var(--ts-text); }
        .ts-dark .ts-stack-ns { color: var(--ts-text-dim); }
        .ts-dark .ts-stack-location { color: #818cf8; }
        .ts-dark .ts-stack-line-badge { color: #a5b4fc; }
        .ts-dark .ts-empty { color: var(--ts-text-dim); }
        .ts-dark .ts-loading { color: var(--ts-text-muted); }
        .ts-dark .ts-spinner { border-color: var(--ts-border); border-top-color: var(--ts-accent); }

        /* Timeline order toggle button */
        .ts-timeline-order-btn {
            font-size: .7rem;
            padding: .15rem .45rem;
            border: 1px solid #e0e3e8;
            border-radius: .25rem;
            background: #f8f9fb;
            color: #4b5563;
            cursor: pointer;
            font-family: inherit;
        }
        .ts-timeline-order-btn:hover { background: #eef0f3; color: #111827; }
        .ts-dark .ts-timeline-order-btn { background: var(--ts-bg-3); color: var(--ts-text-muted); border-color: var(--ts-border); }
        .ts-dark .ts-timeline-order-btn:hover { background: var(--ts-border); color: var(--ts-text); }

        /* Performance tab — static (non-collapsible) header */
        .ts-perf-panel-tab { padding: 0; }
        .ts-perf-panel-head-static {
            display: flex; justify-content: space-between; align-items: center;
            padding: .75rem .9rem; gap: 1rem; flex-wrap: wrap;
        }
        .ts-perf-head-strong { font-weight: 700; color: #111827; }
        .ts-perf-head-muted  { color: #4b5563; }
        .ts-dark .ts-perf-head-strong { color: var(--ts-text); }
        .ts-dark .ts-perf-head-muted  { color: var(--ts-text-muted); }

        .ts-ai-explain-btn {
            background: #6366f1; color: #fff; border: 0;
            padding: .25rem .55rem; border-radius: .3rem; font-weight: 600;
            cursor: pointer;
        }
        .ts-ai-explain-btn:hover  { background: #4f46e5; }
        .ts-ai-explain-btn:disabled { opacity: .55; cursor: progress; }

        .ts-ai-explain-section { border-top: 1px solid #e5e7eb; margin-top: .4rem; padding-top: .7rem; }
        .ts-dark .ts-ai-explain-section { border-top-color: var(--ts-border); }

        .ts-ai-dismiss {
            margin-left: auto; background: transparent;
            border: 1px solid #d1d5db; color: #6b7280;
            border-radius: .3rem; padding: .15rem .4rem; cursor: pointer;
        }
        .ts-dark .ts-ai-dismiss { border-color: var(--ts-border); color: var(--ts-text-muted); }
        .ts-dark .ts-ai-dismiss:hover { background: var(--ts-bg-3); color: var(--ts-text); }

        /* ─── Performance panel — dark mode ──────────────────────── */
        .ts-dark .ts-perf-panel { background: var(--ts-bg-2); border-color: var(--ts-border); box-shadow: none; }
        .ts-dark .ts-perf-panel-head { background: var(--ts-bg-3); border-bottom-color: var(--ts-border); color: var(--ts-text); }
        .ts-dark .ts-perf-tiles { border-bottom-color: var(--ts-border); }
        .ts-dark .ts-perf-tile { background: #111c31; border-color: var(--ts-border); }
        .ts-dark .ts-perf-tile-label { color: var(--ts-text-muted); }
        .ts-dark .ts-perf-tile-value { color: var(--ts-text); }
        .ts-dark .ts-perf-tile-value.danger { color: #fca5a5; }
        .ts-dark .ts-perf-tile-value.warn   { color: #fcd34d; }
        .ts-dark .ts-perf-tile-sub { color: var(--ts-text-dim); }
        .ts-dark .ts-perf-section { border-bottom-color: var(--ts-border); }
        .ts-dark .ts-perf-section-title { color: var(--ts-text-muted); }
        .ts-dark .ts-perf-issue-row { border-top-color: var(--ts-border); }
        .ts-dark .ts-perf-issue-type { color: var(--ts-text); }
        .ts-dark .ts-perf-issue-msg  { color: var(--ts-text-muted); }
        .ts-dark .ts-perf-offender   { border-top-color: var(--ts-border); }
        .ts-dark .ts-perf-offender-time { color: #fca5a5; }
        .ts-dark .ts-perf-offender-sql  { color: var(--ts-text); }
        .ts-dark .ts-perf-offender-meta { color: var(--ts-text-muted); }
        .ts-dark .ts-perf-offender-jump { background: var(--ts-bg-3); border-color: var(--ts-border); color: var(--ts-text-muted); }
        .ts-dark .ts-perf-offender-jump:hover { background: var(--ts-border); color: var(--ts-text); }
        .ts-dark .ts-perf-pill { background: var(--ts-bg-3); color: var(--ts-text-muted); border-color: var(--ts-border); }
        /* Dark theme toggle button in header */
        .ts-theme-toggle {
            display: inline-flex;
            align-items: center;
            gap: 0.375rem;
            padding: 0.25rem 0.625rem;
            border: 1px solid #e0e3e8;
            border-radius: 999px;
            background: transparent;
            font-size: 0.775rem;
            font-weight: 500;
            cursor: pointer;
            color: #6b7280;
            transition: all 0.15s;
        }
        .ts-theme-toggle:hover { background: #f3f4f6; }
        .ts-dark .ts-theme-toggle { border-color: var(--ts-border); color: var(--ts-text-muted); }
        .ts-dark .ts-theme-toggle:hover { background: var(--ts-bg-3); }

        @media (max-width: 768px) {
            .ts-app-header-inner { align-items: flex-start; flex-direction: column; }
            .ts-header-actions { justify-content: flex-start; }
            .ts-brand-title { flex-wrap: wrap; }
        }
    </style>
</head>
<body>
<div class="ts-page" x-data="telescopeSartoPage()" x-init="init()" :class="{ 'ts-dark': darkMode }">

    {{-- ─── Header ───────────────────────────────────────────── --}}
    <header class="ts-app-header">
        <div class="ts-app-header-inner">
            <a href="{{ $telescope_path }}" class="ts-brand">
                <span class="ts-brand-mark" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 20 20" fill="currentColor">
                        <path d="M10 12.5a2.5 2.5 0 100-5 2.5 2.5 0 000 5z"/>
                        <path fill-rule="evenodd" d="M.664 10.59a1.651 1.651 0 010-1.186A10.004 10.004 0 0110 3c4.257 0 7.893 2.66 9.336 6.41.147.381.146.804 0 1.186A10.004 10.004 0 0110 17c-4.257 0-7.893-2.66-9.336-6.41zM14 10a4 4 0 11-8 0 4 4 0 018 0z" clip-rule="evenodd"/>
                    </svg>
                </span>
                <span class="ts-brand-copy">
                    <span class="ts-brand-title">
                        Telescope Sarto
                        <span class="ts-version-pill">v2.0</span>
                    </span>
                    <span class="ts-brand-subtitle">Search, trace, and inspect Telescope batches</span>
                </span>
            </a>

            <div class="ts-header-actions">
                <button class="ts-theme-toggle" @click="toggleDark()" type="button">
                    <template x-if="darkMode">
                        <svg width="13" height="13" fill="currentColor" viewBox="0 0 20 20"><path d="M10 2a1 1 0 011 1v1a1 1 0 11-2 0V3a1 1 0 011-1zm4.243 2.757a1 1 0 010 1.414l-.707.707a1 1 0 11-1.414-1.414l.707-.707a1 1 0 011.414 0zM18 9a1 1 0 110 2h-1a1 1 0 110-2h1zm-2.757 5.243a1 1 0 010-1.414l.707-.707a1 1 0 111.414 1.414l-.707.707a1 1 0 01-1.414 0zM10 17a1 1 0 01-1-1v-1a1 1 0 112 0v1a1 1 0 01-1 1zm-4.243-2.757a1 1 0 010-1.414l-.707-.707a1 1 0 011.414-1.414l.707.707a1 1 0 010 1.414zM3 11a1 1 0 110-2H2a1 1 0 110 2h1zm2.757-5.243a1 1 0 010 1.414l-.707.707A1 1 0 113.636 6.464l.707-.707a1 1 0 011.414 0zM10 7a3 3 0 100 6 3 3 0 000-6z"/></svg>
                    </template>
                    <template x-if="!darkMode">
                        <svg width="13" height="13" fill="currentColor" viewBox="0 0 20 20"><path d="M17.293 13.293A8 8 0 016.707 2.707a8.001 8.001 0 1010.586 10.586z"/></svg>
                    </template>
                    <span x-text="darkMode ? 'Light' : 'Dark'"></span>
                </button>
                <a href="{{ $telescope_path }}" class="ts-back-link">Back to Telescope</a>
            </div>
        </div>
    </header>

    {{-- ─── Body (main only, no sidebar) ────────────────────────── --}}
    <div class="ts-page-body">

        {{-- ─── Main content ────────────────────────────────── --}}
        <div class="ts-main">

            {{-- ─── Toolbar ──────────────────────────────────── --}}
            <div class="ts-toolbar">
                {{-- Search wrap: input + AI toggle pill --}}
                <div class="ts-search-wrap">
                    <input
                        class="ts-search-input"
                        x-model="query"
                        @keyup.enter="search()"
                        :placeholder="semanticMode ? '✨ Describe what you\'re looking for, e.g. payment errors for user 5 in last 24h…' : 'Search Telescope entries…'"
                        x-ref="searchInput"
                    />
                    <button
                        type="button"
                        class="ts-ai-pill"
                        :class="{ active: semanticMode, disabled: !aiAvailable }"
                        @click="aiAvailable ? (semanticMode = !semanticMode) : null"
                        :title="!aiAvailable ? 'AI search unavailable — no embedding provider configured. Set TELESCOPE_EMBEDDING_PROVIDER in your .env.' : (semanticMode ? 'AI semantic search active — click to switch to classic SQL search' : 'Enable AI semantic search')"
                        :style="!aiAvailable ? 'opacity:.45;cursor:not-allowed' : ''"
                    >✨ AI</button>
                </div>
                <button class="ts-btn ts-btn-primary" @click="search()">Search</button>
                <button class="ts-btn ts-btn-muted" @click="resetAll()">Reset</button>
            </div>

            {{-- ─── Filter panel (now horizontal below toolbar) ──────── --}}
            <aside class="ts-filter-panel">
                <div class="ts-filter-group">
                    <label class="ts-filter-label">Type</label>
                    <select class="ts-filter-select" x-model="filters.type" @change="onTypeChange()">
                        <option value="">All</option>
                        <template x-for="t in types" :key="t.type">
                            <option :value="t.type" x-text="`${t.type} (${t.count})`"></option>
                        </template>
                    </select>
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Range</label>
                    <select class="ts-filter-select" x-model="filters.time_range" @change="search()">
                        <option value="">All time</option>
                        <option value="15m">15 min</option>
                        <option value="1h">1 hour</option>
                        <option value="6h">6 hours</option>
                        <option value="24h">24 hours</option>
                        <option value="7d">7 days</option>
                    </select>
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">From</label>
                    <input class="ts-filter-input" type="date" x-model="filters.date_from" @change="search()" @click="$el.showPicker()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">To</label>
                    <input class="ts-filter-input" type="date" x-model="filters.date_to" @change="search()" @click="$el.showPicker()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">User ID</label>
                    <input class="ts-filter-input" placeholder="e.g. 42" x-model="filters.user_id" @keyup.enter="search()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Tag</label>
                    <input class="ts-filter-input" placeholder="e.g. Auth:1" x-model="filters.tag" @keyup.enter="search()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Status</label>
                    <input class="ts-filter-input" placeholder="200, 500…" x-model="filters.status" @keyup.enter="search()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Method</label>
                    <select class="ts-filter-select" x-model="filters.method" @change="search()">
                        <option value="">Any</option>
                        <option>GET</option><option>POST</option><option>PUT</option>
                        <option>PATCH</option><option>DELETE</option>
                    </select>
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Level</label>
                    <select class="ts-filter-select" x-model="filters.log_level" @change="search()">
                        <option value="">Any</option>
                        <option>debug</option><option>info</option><option>warning</option>
                        <option>error</option><option>critical</option>
                    </select>
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Limit</label>
                    <select class="ts-filter-select" x-model="filters.limit" @change="search()">
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                </div>
            </aside>

            {{-- ─── Two panels: results (left) and details (right) ────── --}}
            <div class="ts-panels" @mouseup="endResize()" @mouseleave="endResize()" @mousemove="onResize($event)">

                {{-- ─── Results list ───────────────────────────── --}}
                <section class="ts-results-panel" id="ts-results">
                    <div class="ts-results-header">
                        <span x-text="loading ? 'Loading…' : `${entries.length} result(s)`"></span>
                        <div style="display:flex;gap:.5rem;align-items:center">
                            <span x-show="resultType === 'classic_search'" style="font-size:.7rem;background:#fef9c3;color:#854d0e;padding:.1rem .5rem;border-radius:.25rem" title="SQL LIKE search — no AI or Qdrant">SQL search</span>
                            <span x-show="resultType === 'ai_search'" style="font-size:.7rem;background:#e0e7ff;color:#3730a3;padding:.1rem .5rem;border-radius:.25rem" title="AI vector search via Qdrant">✨ AI search</span>
                            <span x-show="resultType === 'fallback_search'" style="font-size:.7rem;background:#ffedd5;color:#9a3412;padding:.1rem .5rem;border-radius:.25rem" title="AI failed — fell back to SQL LIKE search">fallback</span>
                        </div>
                    </div>

                    <template x-if="loading && entries.length === 0">
                        <div class="ts-loading"><div class="ts-spinner"></div> Loading…</div>
                    </template>

                    <template x-if="!loading && entries.length === 0">
                        <div class="ts-empty" style="display:flex;flex-direction:column;align-items:center;gap:.5rem;padding:2rem">
                            <svg width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" style="opacity:.35"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z"/></svg>
                            <span style="color:#6b7280;font-size:.875rem">No entries found.</span>
                            <button class="ts-btn ts-btn-muted ts-btn-sm" @click="resetAll()" style="margin-top:.25rem">Clear filters &amp; reset</button>
                        </div>
                    </template>

                    {{-- ═══ BATCH CARDS ═══ --}}
                    <template x-for="entry in entries" :key="entry.uuid">
                        <button
                            class="ts-entry-row ts-batch-card"
                            :class="{ selected: selectedEntry && selectedEntry.uuid === entry.uuid }"
                            @click="selectEntry(entry)"
                        >
                             <div class="ts-acc-top">
                                <span class="ts-badge" :style="typeBadgeStyle(entry.type)" x-text="entry.type"></span>
                                <template x-if="entry.type === 'log' && entry.content?.level">
                                    <span class="ts-log-level-pill" :class="`ts-log-pill-${logLevelClass(entry.content.level)}`" x-text="(entry.content.level || '').toUpperCase()"></span>
                                </template>
                                <span class="ts-acc-title" x-text="entryTitle(entry)"></span>
                                <span class="ts-acc-time" x-text="relativeTime(entry.created_at)"></span>
                            </div>
                            <div class="ts-acc-sub" x-text="batchCardSub(entry)"></div>
                            <div class="ts-acc-chips" x-show="entry.batch_stats && Object.keys(entry.batch_stats).length > 0">
                                <template x-for="[type, count] in sortedBatchStats(entry.batch_stats || {}, entry.type)" :key="type">
                                    <span class="ts-chip" :style="typeBadgeStyle(type)" x-text="chipLabel(type, count)"></span>
                                </template>
                            </div>
                        </button>
                    </template>

                    {{-- Load more --}}
                    <template x-if="hasMore && !loading">
                        <button class="ts-load-more" @click="loadMore()">Load more…</button>
                    </template>
                    <template x-if="loadingMore">
                        <div class="ts-loading" style="justify-content:center"><div class="ts-spinner"></div> Loading more…</div>
                    </template>
                </section>

                {{-- ─── Resize handle (draggable divider) ────────────── --}}
                <div class="ts-resize-handle" @mousedown="startResize($event)" title="Drag to resize"></div>

                {{-- ─── Detail panel ───────────────────────────── --}}
                <aside class="ts-detail-panel" x-ref="detailPanel">
                    <template x-if="!selectedEntry">
                        <div class="ts-detail-empty">
                            <svg width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H8.25m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H12m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z"/>
                            </svg>
                            <span>Select an entry to inspect</span>
                        </div>
                    </template>

                    <template x-if="selectedEntry">
                        <div style="display:flex;flex-direction:column;height:100%">
                            {{-- Tabs --}}
                            <div class="ts-detail-tabs">
                                <button class="ts-tab" :class="{active: detailTab==='entry'}" @click="detailTab='entry'">Entry</button>
                                <button
                                    class="ts-tab"
                                    :class="{active: detailTab==='batch-tree'}"
                                    @click="loadBatchTree()"
                                    x-show="selectedEntry && selectedEntry.batch_id"
                                >Batch Tree</button>
                                <button
                                    class="ts-tab"
                                    :class="{active: detailTab==='timeline'}"
                                    @click="loadTimeline()"
                                    x-show="selectedEntry && selectedEntry.batch_id"
                                >Timeline</button>
                                <button
                                    class="ts-tab"
                                    :class="{active: detailTab==='performance'}"
                                    @click="loadPerformance()"
                                    x-show="selectedEntry && selectedEntry.batch_id"
                                >Performance</button>
                                <button
                                    class="ts-tab"
                                    :class="{active: detailTab==='similar'}"
                                    @click="loadSimilarBatches()"
                                    x-show="selectedEntry && selectedEntry.batch_id"
                                    :title="!aiAvailable ? 'Requires AI/vector search to be configured' : 'Find similar batches using semantic similarity'"
                                    :style="!aiAvailable ? 'opacity:.45;cursor:not-allowed' : ''"
                                >✨ Similar</button>
                            </div>

                            {{-- Entry tab --}}
                            <div class="ts-tab-content" x-show="detailTab === 'entry'">
                                <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:.75rem">
                                    <div>
                                        <span class="ts-badge" :style="typeBadgeStyle(selectedEntry.type)" x-text="selectedEntry.type"></span>
                                        <span x-show="selectedEntry.content && selectedEntry.content.response_status" class="ts-status" :class="statusClass(selectedEntry.content.response_status)" x-text="selectedEntry.content.response_status" style="margin-left:.375rem"></span>
                                    </div>
                                    <a :href="telescopeDetailUrl(selectedEntry)" target="_blank" class="ts-detail-link">
                                        Open in Telescope ↗
                                    </a>
                                </div>
                                {{-- Type-specific rich view --}}
                                <template x-for="(section, si) in entryView(selectedEntry)" :key="si">
                                    <div>
                                        <template x-if="section.type === 'kv'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-kv-table">
                                                    <template x-for="item in section.items" :key="item.key">
                                                        <div style="display:contents">
                                                            <span class="ts-kv-key" x-text="item.key"></span>
                                                            <span class="ts-kv-val" x-text="item.val"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                        <template x-if="section.type === 'code'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-code-block">
                                                    <button class="ts-copy-btn" @click.stop="copyToClipboard($el, section.val)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                                    <pre class="ts-json" style="max-height:280px" x-text="typeof section.val === 'string' ? section.val : JSON.stringify(section.val, null, 2)"></pre>
                                                </div>
                                            </div>
                                        </template>
                                        <template x-if="section.type === 'list'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-badge-list">
                                                    <template x-for="(item, li) in section.items" :key="li">
                                                        <span class="ts-chip-plain" x-text="item"></span>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                        <template x-if="section.type === 'preview'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-preview-block">
                                                    <template x-for="pair in Object.entries(section.val)" :key="pair[0]">
                                                        <div class="ts-preview-line" :class="{ active: parseInt(pair[0]) === section.highlight }">
                                                            <span class="ts-preview-line-num" x-text="pair[0]"></span>
                                                            <span class="ts-preview-line-code" x-text="pair[1]"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                        <template x-if="section.type === 'stack'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-stack-wrap">
                                                    <div class="ts-stack-header" @click.stop="entryStackExpanded = !entryStackExpanded">
                                                        <span>
                                                            <span x-text="entryStackExpanded ? '▼' : '▶'"></span>
                                                            Stack trace
                                                            <span x-text="`(${section.val.length} frames)`"></span>
                                                        </span>
                                                        <div style="display:flex;gap:.5rem">
                                                            <span x-text="`${section.val.filter(f=>f.is_app_code).length} app`" style="color:#6366f1;font-weight:700"></span>
                                                            <span x-text="`${section.val.filter(f=>!f.is_app_code).length} vendor`" style="color:#9ca3af"></span>
                                                        </div>
                                                    </div>
                                                    <template x-if="entryStackExpanded">
                                                        <div>
                                                            <template x-for="(frame, idx) in section.val" :key="idx">
                                                                <div class="ts-stack-frame" :class="frame.is_app_code ? 'app' : 'vendor'">
                                                                    <div class="ts-stack-frame-gutter"></div>
                                                                    <div class="ts-stack-frame-body">
                                                                        <template x-if="frame.is_app_code">
                                                                            <div>
                                                                                <div class="ts-stack-class-short" x-text="frame.class ? shortClassName(frame.class) : shortPath(frame.file)"></div>
                                                                                <div class="ts-stack-method-row">
                                                                                    <span class="ts-stack-method" x-show="frame.function" x-text="frame.function + '()'"></span>
                                                                                    <span class="ts-stack-ns" x-show="frame.class && namespaceOf(frame.class)" x-text="namespaceOf(frame.class)"></span>
                                                                                </div>
                                                                                <div class="ts-stack-location">
                                                                                    <span x-text="shortPath(frame.file)"></span><span x-show="frame.line" x-text="':' + frame.line" class="ts-stack-line-badge"></span>
                                                                                </div>
                                                                            </div>
                                                                        </template>
                                                                        <template x-if="!frame.is_app_code">
                                                                            <div>
                                                                                <div class="ts-stack-func" x-text="(frame.class ? shortClassName(frame.class) + '::' : '') + (frame.function || '')"></div>
                                                                                <div class="ts-stack-loc" x-text="vendorPackage(frame.file)"></div>
                                                                            </div>
                                                                        </template>
                                                                    </div>
                                                                </div>
                                                            </template>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                        {{-- Log level alert banner --}}
                                        <template x-if="section.type === 'alert'">
                                            <div class="ts-log-alert" :class="`ts-log-${section.level === 'alert' ? 'alert-lvl' : section.level}`">
                                                <div class="ts-log-alert-header">
                                                    <span class="ts-log-alert-label" x-text="section.levelLabel || (section.level || '').toUpperCase()"></span>
                                                </div>
                                                <div class="ts-log-alert-message" x-text="section.message"></div>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                                {{-- Raw JSON toggle --}}
                                <div style="margin-top:.75rem">
                                    <button class="ts-detail-link" style="background:none;border:none;cursor:pointer;padding:0;font-size:.78rem" @click.stop="showRawEntry=!showRawEntry" x-text="showRawEntry ? '▼ Hide raw JSON' : '▶ Show raw JSON'"></button>
                                    <template x-if="showRawEntry">
                                        <div class="ts-code-block" style="margin-top:.5rem">
                                            <button class="ts-copy-btn" @click.stop="copyToClipboard($el, selectedEntry.content)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                            <pre class="ts-json" x-text="JSON.stringify(selectedEntry.content, null, 2)"></pre>
                                        </div>
                                    </template>
                                </div>
                                <div x-show="selectedEntry.batch_id" class="ts-batch-id-line">
                                    Batch: <code style="font-size:.72rem" x-text="selectedEntry.batch_id"></code>
                                    &nbsp;·&nbsp;
                                    <a href="#" @click.prevent="filters.batch_id = selectedEntry.batch_id; search()" class="ts-detail-link">Filter batch</a>
                                </div>
                            </div>

                            {{-- Batch Tree tab --}}
                            <div class="ts-tab-content" x-show="detailTab === 'batch-tree'" x-cloak>
                                <template x-if="batchTreeLoading">
                                    <div class="ts-loading"><div class="ts-spinner"></div> Loading batch…</div>
                                </template>
                                <template x-if="!batchTreeLoading && batchTree">
                                    <div>
                                        {{-- Query performance summary --}}
                                        <template x-if="batchTree.query_summary && batchTree.query_summary.total_queries > 0">
                                            <div class="ts-perf-summary">
                                                <span class="ts-perf-pill" x-text="`${batchTree.query_summary.total_queries} queries`"></span>
                                                <span class="ts-perf-pill" x-text="`${batchTree.query_summary.total_db_ms}ms DB`"></span>
                                                <template x-if="batchTree.query_summary.slow_count > 0">
                                                    <span class="ts-perf-pill danger" x-text="`${batchTree.query_summary.slow_count} slow`"></span>
                                                </template>
                                                <template x-if="batchTree.query_summary.duplicate_groups > 0">
                                                    <span class="ts-perf-pill warn" x-text="`${batchTree.query_summary.duplicate_groups} dup group(s)`"></span>
                                                </template>
                                                <template x-if="batchTree.query_summary.n_plus_one > 0">
                                                    <span class="ts-perf-pill danger" x-text="`${batchTree.query_summary.n_plus_one} N+1`"></span>
                                                </template>
                                            </div>
                                        </template>

                                        {{-- Primary entry --}}
                                        <div class="ts-tree-primary">
                                            <div style="display:flex;justify-content:space-between;align-items:center">
                                                <div style="display:flex;align-items:center;gap:.5rem">
                                                    <span class="ts-badge" :style="typeBadgeStyle(batchTree.primary.type)" x-text="batchTree.primary.type"></span>
                                                    <span style="font-size:.8125rem;font-weight:500" x-text="entryTitle(batchTree.primary)"></span>
                                                </div>
                                                <a :href="telescopeDetailUrl(batchTree.primary)" target="_blank" class="ts-detail-link">↗</a>
                                            </div>
                                            <div class="ts-sub-text" style="margin-top:.25rem" x-text="entrySub(batchTree.primary)"></div>
                                            <div style="font-size:.7rem;color:#9ca3af;margin-top:.25rem" x-text="`${batchTree.total} entries in batch` + (batchTree.truncated ? ` (showing first ${batchTree.limit})` : '')"></div>
                                        </div>

                                        {{-- Grouped sections --}}
                                        <template x-for="[type, rows] in Object.entries(batchTree.grouped)" :key="type">
                                            <div class="ts-tree-section">
                                                <button
                                                    class="ts-tree-section-header"
                                                    @click="toggleTreeSection(type)"
                                                >
                                                    <div style="display:flex;align-items:center;gap:.5rem">
                                                        <span class="ts-badge" :style="typeBadgeStyle(type)" x-text="type"></span>
                                                        <span x-text="rows.length + ' ' + (rows.length === 1 ? 'entry' : 'entries')"></span>
                                                    </div>
                                                    <span x-text="openTreeSections.includes(type) ? '▲' : '▼'"></span>
                                                </button>
                                                <template x-if="openTreeSections.includes(type)">
                                                    <div>
                                                        <template x-for="row in rows" :key="row.uuid">
                                                            <div>
                                                                <div
                                                                    class="ts-tree-row"
                                                                    @click="toggleTreeRow(row.uuid)"
                                                                    style="cursor:pointer"
                                                                >
                                                                    <div class="ts-tree-row-content">
                                                                        <div style="display:flex;align-items:center;gap:.25rem;flex-wrap:wrap">
                                                                            <span x-text="treeRowSummary(row)"></span>
                                                                            <span class="ts-tree-badges">
                                                                                <template x-if="row.type === 'log' && row.content?.level">
                                                                                    <span class="ts-log-level-pill" :class="`ts-log-pill-${logLevelClass(row.content.level)}`" x-text="(row.content.level || '').toUpperCase()"></span>
                                                                                </template>
                                                                                <template x-if="row.is_slow"><span class="ts-badge-slow">SLOW</span></template>
                                                                                <template x-if="row.is_n_plus_one"><span class="ts-badge-n1">N+1</span></template>
                                                                                <template x-if="!row.is_n_plus_one && row.duplicate_count > 1">
                                                                                    <span class="ts-badge-dup" x-text="`DUP×${row.duplicate_count}`"></span>
                                                                                </template>
                                                                            </span>
                                                                        </div>
                                                                        <template x-if="row.origin">
                                                                            <div class="ts-origin-stack" :title="originLabel(row.origin)" x-data="{ op: originParts(row.origin) }">
                                                                                <div class="ts-origin-primary" x-show="op.primary" x-text="op.primary"></div>
                                                                                <div class="ts-origin-secondary" x-text="op.secondary"></div>
                                                                            </div>
                                                                        </template>
                                                                    </div>
                                                                    <div style="display:flex;gap:.375rem;align-items:center">
                                                                        <span class="ts-tree-row-meta" x-text="treeRowMeta(row)"></span>
                                                                        <a :href="telescopeDetailUrl(row)" target="_blank" class="ts-detail-link ts-btn-sm" @click.stop>↗</a>
                                                                    </div>
                                                                </div>
                                                                <template x-if="expandedTreeRows.includes(row.uuid)">
                                                                    <div class="ts-code-block" style="margin-top:.25rem" @click.stop>
                                                                        <button class="ts-copy-btn" @click.stop="copyToClipboard($el, row.content)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                                                        <pre class="ts-tree-expanded" x-text="JSON.stringify(row.content, null, 2)"></pre>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>

                            {{-- Timeline tab --}}
                            <div class="ts-tab-content" x-show="detailTab === 'timeline'" x-cloak>
                                <template x-if="timelineLoading">
                                    <div class="ts-loading"><div class="ts-spinner"></div> Loading timeline…</div>
                                </template>
                                <template x-if="!timelineLoading && timeline">
                                    <div class="ts-timeline">
                                        {{-- Header --}}
                                        <div class="ts-sub-text" style="margin-bottom:.375rem;display:flex;justify-content:space-between;align-items:center">
                                            <span x-text="`${timeline.total} events` + (timeline.truncated ? ` (showing first ${timeline.limit})` : '')"></span>
                                            <div style="display:flex;align-items:center;gap:.5rem">
                                                <span x-text="timeline.duration_ms > 0 ? `≥${timeline.duration_ms}ms total` : 'same second'"></span>
                                                <button
                                                    type="button"
                                                    class="ts-btn-link ts-timeline-order-btn"
                                                    @click="timelineOrder = timelineOrder === 'asc' ? 'desc' : 'asc'"
                                                    :title="timelineOrder === 'asc' ? 'Oldest first — click for newest first' : 'Newest first — click for oldest first'"
                                                    x-text="timelineOrder === 'asc' ? '↑ oldest' : '↓ newest'"
                                                ></button>
                                            </div>
                                        </div>

                                        {{-- ── Waterfall axis (aligned to per-row lane) ── --}}
                                        <template x-if="(timeline.duration_ms || 0) > 0">
                                            <div class="ts-wf-axis-row">
                                                <div class="ts-wf-axis-spacer-delta"></div>
                                                <div class="ts-wf-axis-spacer"></div>
                                                <div class="ts-wf-axis-lane">
                                                    <div class="ts-wf-axis">
                                                        <template x-for="t in waterfallTicks()" :key="t.pct">
                                                            <span class="ts-wf-tick" :style="`left:${t.pct}%`" x-text="t.label"></span>
                                                        </template>
                                                    </div>
                                                </div>
                                            </div>
                                        </template>

                                        {{-- Timeline items --}}
                                        <template x-for="(item, i) in sortedTimeline()" :key="item.uuid">
                                            <div>
                                                {{-- Root entry: pinned as "⚓ Root trigger" --}}
                                                <template x-if="timeline.primary_uuid && item.uuid === timeline.primary_uuid">
                                                    <div class="ts-timeline-root-item">
                                                        <div class="ts-timeline-root-label">⚓ Root trigger</div>
                                                        <div class="ts-timeline-item" @click="toggleTimelineRow(item.uuid)">
                                                            <div class="ts-timeline-delta">
                                                                <template x-if="item.duration_own_ms != null">
                                                                    <div x-text="formatDuration(item.duration_own_ms)" style="color:#6366f1;font-weight:700"></div>
                                                                </template>
                                                            </div>
                                                            <div style="flex:1;min-width:0">
                                                                <div style="display:flex;gap:0;border-radius:.375rem;overflow:hidden">
                                                                    <div class="ts-timeline-type-bar" :style="`background:${typeColor(item.type)}`"></div>
                                                                    <div class="ts-timeline-body" style="flex:1;padding-left:.5rem">
                                                                        <div style="display:flex;align-items:center;gap:.375rem;margin-bottom:.15rem;flex-wrap:wrap">
                                                                            <span class="ts-badge" :style="typeBadgeStyle(item.type)" x-text="item.type"></span>
                                                                            <template x-if="item.is_slow"><span class="ts-badge-slow">SLOW</span></template>
                                                                            <a :href="telescopeDetailUrl(item)" target="_blank" class="ts-detail-link ts-btn-sm" @click.stop>↗</a>
                                                                        </div>
                                                                        <div class="ts-timeline-summary" x-text="entryTitle(item)"></div>
                                                                        <template x-if="item.type === 'log' && item.content?.level">
                                                                            <span class="ts-log-level-pill" :class="`ts-log-pill-${logLevelClass(item.content.level)}`" x-text="(item.content.level || '').toUpperCase()"></span>
                                                                        </template>
                                                                        <div class="ts-sub-text" x-text="entrySub(item)"></div>
                                                                        {{-- Phase 6 diagnostic chips --}}
                                                                        <div x-show="item.memory_kb || item.queue_wait_ms != null || item.traceparent" style="display:flex;flex-wrap:wrap;gap:.3rem;margin-top:.25rem">
                                                                            <template x-if="item.memory_kb">
                                                                                <span class="ts-perf-pill" x-text="`${(item.memory_kb/1024).toFixed(1)}MB`"></span>
                                                                            </template>
                                                                            <template x-if="item.queue_wait_ms != null">
                                                                                <span class="ts-perf-pill" x-text="`wait ${fmtMs(item.queue_wait_ms)}`"></span>
                                                                            </template>
                                                                            <template x-if="item.traceparent">
                                                                                <span class="ts-perf-pill" style="cursor:pointer;font-family:monospace" :title="item.traceparent" x-text="`trace:${String(item.traceparent).slice(3,11)}`"></span>
                                                                            </template>
                                                                        </div>
                                                                        {{-- Waterfall lives in the dedicated lane (3rd column of .ts-timeline-item) --}}
                                                                    </div>
                                                                </div>
                                                                <template x-if="expandedTimelineRows.includes(item.uuid)">
                                                                    <div class="ts-code-block" style="margin-top:.5rem" @click.stop>
                                                                        <button class="ts-copy-btn" @click.stop="copyToClipboard($el, item.content)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                                                        <pre class="ts-timeline-inline-json" x-text="JSON.stringify(item.content, null, 2)"></pre>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                            {{-- Lane: aligned waterfall track --}}
                                                            <div class="ts-timeline-lane">
                                                                <template x-if="(timeline.duration_ms||0) > 0">
                                                                    <div class="ts-wf-track" :id="`wf-${item.uuid}`">
                                                                        <div class="ts-wf-fill"
                                                                             :class="{ slow: item.is_slow }"
                                                                             :style="`left:${waterfallPos(item).left}%;width:${waterfallPos(item).width}%;background:${typeColor(item.type)};opacity:.85`"
                                                                             :title="`+${item.delta_ms||0}ms · ${formatDuration(item.duration_own_ms||0)}`"></div>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                            {{-- /lane --}}
                                                        </div>
                                                    </div>
                                                </template>

                                                {{-- Regular (non-root) entry --}}
                                                <template x-if="!timeline.primary_uuid || item.uuid !== timeline.primary_uuid">
                                                    <div>
                                                        <div class="ts-timeline-item" @click="toggleTimelineRow(item.uuid)">
                                                            <div class="ts-timeline-delta">
                                                                <div x-text="item.delta_ms > 0 ? `+${item.delta_ms}ms` : '0ms'" style="color:#9ca3af"></div>
                                                                <template x-if="item.duration_own_ms != null">
                                                                    <div x-text="formatDuration(item.duration_own_ms)" class="ts-timeline-dur"></div>
                                                                </template>
                                                            </div>
                                                            <div style="flex:1;min-width:0">
                                                                <div style="display:flex;gap:0;border-radius:.375rem;overflow:hidden">
                                                                    <div class="ts-timeline-type-bar" :style="`background:${typeColor(item.type)}`"></div>
                                                                    <div class="ts-timeline-body" style="flex:1;padding-left:.5rem">
                                                                        <div style="display:flex;align-items:center;gap:.375rem;margin-bottom:.15rem;flex-wrap:wrap">
                                                                            <span class="ts-badge" :style="typeBadgeStyle(item.type)" x-text="item.type"></span>
                                                                            <template x-if="item.is_slow"><span class="ts-badge-slow">SLOW</span></template>
                                                                            <template x-if="item.is_n_plus_one"><span class="ts-badge-n1">N+1</span></template>
                                                                            <template x-if="!item.is_n_plus_one && item.duplicate_count > 1">
                                                                                <span class="ts-badge-dup" x-text="`DUP×${item.duplicate_count}`"></span>
                                                                            </template>
                                                                            <a :href="telescopeDetailUrl(item)" target="_blank" class="ts-detail-link ts-btn-sm" @click.stop>↗</a>
                                                                        </div>
                                                                        <div class="ts-timeline-summary" x-text="entryTitle(item)"></div>
                                                                        <template x-if="item.type === 'log' && item.content?.level">
                                                                            <span class="ts-log-level-pill" :class="`ts-log-pill-${logLevelClass(item.content.level)}`" x-text="(item.content.level || '').toUpperCase()"></span>
                                                                        </template>
                                                                        {{-- Origin: callable label above file:line for fast debugging --}}
                                                                        <template x-if="item.origin">
                                                                            <div class="ts-origin-stack" :title="originLabel(item.origin)" x-data="{ op: originParts(item.origin) }">
                                                                                <div class="ts-origin-primary" x-show="op.primary" x-text="op.primary"></div>
                                                                                <div class="ts-origin-secondary" x-text="op.secondary"></div>
                                                                            </div>
                                                                        </template>
                                                                        <template x-if="!item.origin && item.type === 'log'">
                                                                            <div class="ts-origin" style="opacity:.4;font-style:italic">call site not captured</div>
                                                                        </template>
                                                                        <div class="ts-sub-text" x-text="entrySub(item)"></div>
                                                                        {{-- Phase 6 diagnostic chips --}}
                                                                        <div x-show="item.memory_kb || item.queue_wait_ms != null || item.traceparent" style="display:flex;flex-wrap:wrap;gap:.3rem;margin-top:.25rem">
                                                                            <template x-if="item.memory_kb">
                                                                                <span class="ts-perf-pill" x-text="`${(item.memory_kb/1024).toFixed(1)}MB`"></span>
                                                                            </template>
                                                                            <template x-if="item.queue_wait_ms != null">
                                                                                <span class="ts-perf-pill" x-text="`wait ${fmtMs(item.queue_wait_ms)}`"></span>
                                                                            </template>
                                                                            <template x-if="item.traceparent">
                                                                                <span class="ts-perf-pill" style="cursor:pointer;font-family:monospace" :title="item.traceparent" x-text="`trace:${String(item.traceparent).slice(3,11)}`"></span>
                                                                            </template>
                                                                        </div>
                                                                        {{-- Waterfall lives in the dedicated lane (3rd column of .ts-timeline-item) --}}
                                                                        {{-- Pretty stack trace --}}
                                                                        <template x-if="item.stack && item.stack.length > 0">
                                                                            <div class="ts-stack-wrap" style="margin-top:.375rem" @click.stop>
                                                                                <div class="ts-stack-header" @click="toggleStackExpand(item.uuid)">
                                                                                    <span>
                                                                                        <span x-text="expandedStacks.includes(item.uuid) ? '▼' : '▶'"></span>
                                                                                        Stack trace
                                                                                        <span x-text="`(${item.stack.length} frames)`"></span>
                                                                                    </span>
                                                                                    <span x-text="`${item.stack.filter(f => f.is_app_code).length} app`" style="color:#6366f1;font-weight:600"></span>
                                                                                </div>
                                                                                <template x-if="expandedStacks.includes(item.uuid)">
                                                                                    <div>
                                                                                        <template x-for="(frame, idx) in item.stack" :key="idx">
                                                                                            <div class="ts-stack-frame" :class="frame.is_app_code ? 'app' : 'vendor'">
                                                                                                <div class="ts-stack-frame-gutter"></div>
                                                                                                <div class="ts-stack-frame-body">
                                                                                                    <template x-if="frame.is_app_code">
                                                                                                        <div>
                                                                                                            <div class="ts-stack-class-short" x-text="frame.class ? shortClassName(frame.class) : shortPath(frame.file)"></div>
                                                                                                            <div class="ts-stack-method-row">
                                                                                                                <span class="ts-stack-method" x-show="frame.function" x-text="frame.function + '()'"></span>
                                                                                                                <span class="ts-stack-ns" x-show="frame.class && namespaceOf(frame.class)" x-text="namespaceOf(frame.class)"></span>
                                                                                                            </div>
                                                                                                            <div class="ts-stack-location">
                                                                                                                <span x-text="shortPath(frame.file)"></span><span x-show="frame.line" x-text="':' + frame.line" class="ts-stack-line-badge"></span>
                                                                                                            </div>
                                                                                                        </div>
                                                                                                    </template>
                                                                                                    <template x-if="!frame.is_app_code">
                                                                                                        <div>
                                                                                                            <div class="ts-stack-func" x-text="(frame.class ? shortClassName(frame.class) + '::' : '') + (frame.function || '')"></div>
                                                                                                            <div class="ts-stack-loc" x-text="vendorPackage(frame.file)"></div>
                                                                                                        </div>
                                                                                                    </template>
                                                                                                </div>
                                                                                            </div>
                                                                                        </template>
                                                                                    </div>
                                                                                </template>
                                                                            </div>
                                                                        </template>
                                                                    </div>
                                                                </div>
                                                                <template x-if="expandedTimelineRows.includes(item.uuid)">
                                                                    <div class="ts-code-block" style="margin-top:.5rem" @click.stop>
                                                                        <button class="ts-copy-btn" @click.stop="copyToClipboard($el, item.content)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                                                        <pre class="ts-timeline-inline-json" x-text="JSON.stringify(item.content, null, 2)"></pre>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                            {{-- Lane: aligned waterfall track --}}
                                                            <div class="ts-timeline-lane">
                                                                <template x-if="(timeline.duration_ms||0) > 0">
                                                                    <div class="ts-wf-track" :id="`wf-${item.uuid}`">
                                                                        <div class="ts-wf-fill"
                                                                             :class="{ slow: item.is_slow }"
                                                                             :style="`left:${waterfallPos(item).left}%;width:${waterfallPos(item).width}%;background:${typeColor(item.type)};opacity:.85`"
                                                                             :title="`+${item.delta_ms||0}ms · ${formatDuration(item.duration_own_ms||0)}`"></div>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </div>
                                                        <div class="ts-timeline-sep" x-show="i < sortedTimeline().length - 1"></div>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>

                            {{-- Performance tab --}}
                            <div class="ts-tab-content" x-show="detailTab === 'performance'" x-cloak>
                                <template x-if="timelineLoading">
                                    <div class="ts-loading"><div class="ts-spinner"></div> Loading performance data…</div>
                                </template>
                                <template x-if="!timelineLoading && timeline && timeline.summary">
                                    <div class="ts-perf-panel ts-perf-panel-tab">
                                        {{-- Status header --}}
                                        <div class="ts-perf-panel-head ts-perf-panel-head-static">
                                            <span style="display:flex;align-items:center;gap:.5rem">
                                                <span style="font-weight:700;font-size:.95rem">Performance</span>
                                                <span class="ts-perf-status">
                                                    <span class="ts-perf-status-dot" :class="perfStatus().level"></span>
                                                    <span x-text="perfStatus().label"></span>
                                                </span>
                                            </span>
                                            <span style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;font-size:.78rem">
                                                <span class="ts-perf-head-strong" x-text="`${fmtMs(timeline.duration_ms||0)}`"></span>
                                                <span class="ts-perf-head-muted" x-text="`${timeline.summary.total_queries||0}q · ${fmtMs(timeline.summary.total_db_ms||0)} db`"></span>
                                                <template x-if="(timeline.summary.slow_count||0)+(timeline.summary.n_plus_one||0) > 0">
                                                    <span style="color:#dc2626;font-weight:600" x-text="`${(timeline.summary.slow_count||0)+(timeline.summary.n_plus_one||0)} issue${((timeline.summary.slow_count||0)+(timeline.summary.n_plus_one||0))>1?'s':''}`"></span>
                                                </template>
                                                <template x-if="aiExplainAvailable">
                                                    <button class="ts-btn-sm ts-ai-explain-btn"
                                                            @click="loadAiExplain()"
                                                            :disabled="aiExplainLoading"
                                                            x-text="aiExplainLoading ? '✨ analysing…' : '✨ AI Explain'"></button>
                                                </template>
                                            </span>
                                        </div>

                                        {{-- Tiles --}}
                                        <div class="ts-perf-tiles">
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">Duration</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.duration_ms||0) > 2000 ? 'danger' : ((timeline.duration_ms||0) > 800 ? 'warn' : '')" x-text="fmtMs(timeline.duration_ms || 0)"></div>
                                                <div class="ts-perf-tile-sub" x-text="`${timeline.total} events`"></div>
                                            </div>
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">DB time</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.summary.total_db_ms||0) > 500 ? 'warn' : ''" x-text="fmtMs(timeline.summary.total_db_ms || 0)"></div>
                                                <div class="ts-perf-tile-sub" x-text="`${timeline.summary.total_queries||0} queries`"></div>
                                            </div>
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">Slow queries</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.summary.slow_count||0) > 0 ? 'danger' : ''" x-text="timeline.summary.slow_count || 0"></div>
                                                <div class="ts-perf-tile-sub">≥ slow threshold</div>
                                            </div>
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">N+1 groups</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.summary.n_plus_one||0) > 0 ? 'danger' : ''" x-text="timeline.summary.n_plus_one || 0"></div>
                                                <div class="ts-perf-tile-sub">repeated patterns</div>
                                            </div>
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">Duplicates</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.summary.duplicate_groups||0) > 0 ? 'warn' : ''" x-text="timeline.summary.duplicate_groups || 0"></div>
                                                <div class="ts-perf-tile-sub">distinct groups</div>
                                            </div>
                                            <template x-if="timeline.summary.peak_memory_kb">
                                                <div class="ts-perf-tile">
                                                    <div class="ts-perf-tile-label">Peak memory</div>
                                                    <div class="ts-perf-tile-value" x-text="`${(timeline.summary.peak_memory_kb/1024).toFixed(1)} MB`"></div>
                                                    <div class="ts-perf-tile-sub">across batch</div>
                                                </div>
                                            </template>
                                        </div>

                                        {{-- Issues --}}
                                        <template x-if="timelineIssues.length > 0 && !(timelineIssues.length === 1 && timelineIssues[0].type === 'ok')">
                                            <div class="ts-perf-section">
                                                <div class="ts-perf-section-title">Issues detected</div>
                                                <template x-for="issue in timelineIssues" :key="issue.type + (issue.message || issue.description)">
                                                    <div class="ts-perf-issue-row">
                                                        <span class="ts-perf-status-dot" :class="issue.severity === 'high' ? 'high' : (issue.severity === 'medium' ? 'warn' : 'ok')"></span>
                                                        <div>
                                                            <div class="ts-perf-issue-type" x-text="(issue.type||'').replace(/_/g,' ')"></div>
                                                            <div class="ts-perf-issue-msg" x-text="issue.message || issue.description"></div>
                                                        </div>
                                                        <div></div>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>

                                        {{-- Top slow queries --}}
                                        <template x-if="topSlowQueries().length > 0">
                                            <div class="ts-perf-section">
                                                <div class="ts-perf-section-title" x-text="`Slowest queries (top ${topSlowQueries().length})`"></div>
                                                <template x-for="q in topSlowQueries()" :key="q.uuid">
                                                    <div class="ts-perf-offender">
                                                        <div class="ts-perf-offender-time" x-text="fmtMs(q.duration_own_ms)"></div>
                                                        <div>
                                                            <div class="ts-perf-offender-sql" x-text="(q.content && (q.content.sql || q.content.query)) || entryTitle(q)"></div>
                                                            <div class="ts-perf-offender-meta">
                                                                <span x-show="q.origin" x-text="originLabel(q.origin)"></span>
                                                                <span x-show="q.content && q.content.connection" x-text="` · ${q.content && q.content.connection}`"></span>
                                                            </div>
                                                        </div>
                                                        <button class="ts-perf-offender-jump" @click.stop="detailTab='timeline'; loadTimeline(); $nextTick(() => jumpToTimelineRow(q.uuid))">go to timeline ↗</button>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>

                                        {{-- Top duplicate groups --}}
                                        <template x-if="topDuplicateGroups().length > 0">
                                            <div class="ts-perf-section">
                                                <div class="ts-perf-section-title" x-text="`Duplicate query groups (top ${topDuplicateGroups().length})`"></div>
                                                <template x-for="g in topDuplicateGroups()" :key="g.key">
                                                    <div class="ts-perf-offender">
                                                        <div class="ts-perf-offender-time" :style="g.is_n_plus_one ? '' : 'color:#b45309'" x-text="`×${g.count}`"></div>
                                                        <div>
                                                            <div class="ts-perf-offender-sql" x-text="g.sample"></div>
                                                            <div class="ts-perf-offender-meta">
                                                                <span x-text="`${fmtMs(g.total_ms)} total`"></span>
                                                                <span x-show="g.is_n_plus_one" style="color:#dc2626;font-weight:700"> · N+1</span>
                                                                <span x-show="g.origin" x-text="` · ${originLabel(g.origin)}`"></span>
                                                            </div>
                                                        </div>
                                                        <button class="ts-perf-offender-jump" @click.stop="detailTab='timeline'; loadTimeline(); $nextTick(() => jumpToTimelineRow(g.first_uuid))">go to timeline ↗</button>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>

                                        {{-- AI Explain output --}}
                                        <template x-if="aiExplain">
                                            <div class="ts-perf-section ts-ai-explain-section">
                                                <div class="ts-perf-section-title" style="display:flex;align-items:center;gap:.4rem">
                                                    <span>✨ AI analysis</span>
                                                    <button class="ts-btn-sm ts-ai-dismiss" @click="aiExplain = null">dismiss</button>
                                                </div>
                                                <template x-if="aiExplain.available">
                                                    <div class="ts-ai-explain-body" x-html="renderMarkdown(aiExplain.explanation || '')"></div>
                                                </template>
                                                <template x-if="!aiExplain.available">
                                                    <div class="ts-perf-issue-msg" x-text="aiExplain.reason || 'AI explain unavailable.'"></div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="!timelineLoading && timeline && !timeline.summary">
                                    <div class="ts-empty" style="padding:1.5rem;text-align:center">
                                        No performance data for this batch.
                                    </div>
                                </template>
                            </div>

                            {{-- Similar Batches tab --}}
                            <div class="ts-tab-content" x-show="detailTab === 'similar'" x-cloak>
                                <template x-if="similarLoading">
                                    <div class="ts-loading"><div class="ts-spinner"></div> Finding similar batches…</div>
                                </template>
                                <template x-if="!similarLoading && similarBatches.length === 0 && similarLoaded">
                                    <div class="ts-empty" style="padding:1.5rem;text-align:center;color:#6b7280;font-size:.875rem">
                                        No similar batches found — or AI vector search is not configured.
                                    </div>
                                </template>
                                <template x-if="!similarLoading && similarBatches.length > 0">
                                    <div>
                                        <div style="font-size:.72rem;color:#6b7280;margin-bottom:.75rem">
                                            Batches most similar to this one (semantic search)
                                        </div>
                                        <template x-for="(similar, si) in similarBatches" :key="si">
                                            <button
                                                class="ts-entry-row"
                                                style="width:100%;text-align:left"
                                                @click="selectEntry(similar)"
                                            >
                                                <div class="ts-acc-top">
                                                    <span class="ts-badge" :style="typeBadgeStyle(similar.type)" x-text="similar.type"></span>
                                                    <span class="ts-acc-title" x-text="entryTitle(similar)"></span>
                                                    <span class="ts-acc-time" x-text="relativeTime(similar.created_at)"></span>
                                                </div>
                                                <div class="ts-acc-sub" x-text="entrySub(similar)"></div>
                                            </button>
                                        </template>
                                    </div>
                                </template>
                            </div>

                        </div>
                    </template>
                </aside>
            </div>
        </div>
    </div>
</div>

<script>
const SARTO_PREFIX    = '{{ $sarto_prefix }}';
const TELESCOPE_PATH  = '{{ $telescope_path }}';
const AI_AVAILABLE    = {{ $ai_available ? 'true' : 'false' }};

const TYPE_ROUTES = {
    request:        'requests',
    query:          'queries',
    exception:      'exceptions',
    job:            'jobs',
    log:            'logs',
    cache:          'cache',
    command:        'commands',
    gate:           'gates',
    model:          'models',
    notification:   'notifications',
    event:          'events',
    mail:           'mail',
    schedule:       'schedule',
    redis:          'redis',
    client_request: 'client-requests',
    view:           'views',
};

const TYPE_COLORS = {
    request:        '#3b82f6',
    exception:      '#ef4444',
    query:          '#f59e0b',
    model:          '#22c55e',
    cache:          '#a855f7',
    log:            '#9ca3af',
    gate:           '#f97316',
    job:            '#14b8a6',
    event:          '#6366f1',
    command:        '#64748b',
    notification:   '#ec4899',
    schedule:       '#10b981',
    mail:           '#f97316',
    redis:          '#ef4444',
    client_request: '#0ea5e9',
    view:           '#16a34a',
};

// ─── Utility: format milliseconds ───────────────────────────────────────
function fmtMs(ms) {
    if (ms == null || ms === '') return '';
    const n = parseFloat(ms);
    if (isNaN(n)) return '';
    if (n === 0) return '< 1ms';
    return n < 1    ? `${(n * 1000).toFixed(0)}µs`
         : n < 1000 ? `${n % 1 === 0 ? n : n.toFixed(2)}ms`
         : `${(n / 1000).toFixed(2)}s`;
}

function telescopeSartoPage() {
    return {
        // ─── State ────────────────────────────────────────
        query:        '',
        semanticMode: false,
        aiAvailable:  AI_AVAILABLE,
        darkMode:     false,
        loading:      false,
        loadingMore:  false,
        hasMore:      false,
        lastSequence: null,
        entries:      [],
        resultType:   '',
        types:        [],

        filters: {
            type:           '',
            date_from:      '',
            date_to:        '',
            time_range:     '',
            user_id:        '',
            tag:            '',
            status:         '',
            method:         '',
            log_level:      '',
            batch_id:       '',
            limit:          '50',
        },

        // ─── Detail panel ──────────────────────────────────
        selectedEntry:       null,
        detailTab:           'entry',
        batchTree:           null,
        batchTreeLoading:    false,
        openTreeSections:    [],
        expandedTreeRows:    [],
        timeline:            null,
        timelineLoading:     false,
        timelineIssues:      [],
        timelineOrder:       'asc',
        expandedTimelineRows:[],
        perfPanelOpen:       false,
        aiExplain:           null,
        aiExplainLoading:    false,
        aiExplainAvailable:  true,
        expandedStacks:      [],
        entryStackExpanded:  false,
        showRawEntry:        false,
        similarBatches:      [],
        similarLoading:      false,
        similarLoaded:       false,

        // ─── Resize state ──────────────────────────────────
        isResizing:       false,
        startX:           0,
        startWidth:       0,

        // ─── Init ──────────────────────────────────────────
        init() {
            this.darkMode = localStorage.getItem('ts-dark-mode') === '1';
            this._restoreFromUrl();
            this.loadTypes();
            this.search();
            this.$nextTick(() => this.$refs.searchInput && this.$refs.searchInput.focus());

            document.addEventListener('mousemove', (e) => this.onResize(e));
            document.addEventListener('mouseup', () => this.endResize());
            document.addEventListener('mouseleave', () => this.endResize());

            // Keyboard shortcuts
            document.addEventListener('keydown', (e) => {
                const tag = (e.target?.tagName || '').toLowerCase();
                const isInput = tag === 'input' || tag === 'textarea' || tag === 'select';

                // / — focus search
                if (e.key === '/' && !isInput && !e.metaKey && !e.ctrlKey) {
                    e.preventDefault();
                    this.$refs.searchInput && this.$refs.searchInput.focus();
                }
                // Escape — close detail / blur search
                if (e.key === 'Escape') {
                    if (isInput) { e.target.blur(); return; }
                    this.selectedEntry = null;
                }
                // j — next entry
                if (e.key === 'j' && !isInput) {
                    e.preventDefault();
                    const idx = this.entries.findIndex(en => en.uuid === this.selectedEntry?.uuid);
                    const next = this.entries[idx + 1];
                    if (next) this.selectEntry(next);
                }
                // k — previous entry
                if (e.key === 'k' && !isInput) {
                    e.preventDefault();
                    const idx = this.entries.findIndex(en => en.uuid === this.selectedEntry?.uuid);
                    const prev = this.entries[idx - 1];
                    if (prev) this.selectEntry(prev);
                }
            });

            // Restore URL state on browser back/forward
            window.addEventListener('popstate', () => {
                this._restoreFromUrl();
                this.search();
            });
        },

        // ─── Dark mode ─────────────────────────────────────
        toggleDark() {
            this.darkMode = !this.darkMode;
            localStorage.setItem('ts-dark-mode', this.darkMode ? '1' : '0');
        },

        // ─── Resize methods ────────────────────────────────
        startResize(e) {
            e.preventDefault();
            this.isResizing = true;
            this.startX = e.clientX;
            const panel = this.$refs.detailPanel;
            this.startWidth = panel ? panel.offsetWidth : Math.round(window.innerWidth * 0.4);
            document.body.style.userSelect = 'none';
            document.body.style.cursor = 'col-resize';
        },

        onResize(e) {
            if (!this.isResizing) return;
            e.preventDefault();
            const delta = e.clientX - this.startX;
            const panel = this.$refs.detailPanel;
            if (!panel) return;
            
            const newWidth = Math.max(300, Math.min(this.startWidth - delta, window.innerWidth - 200));
            panel.style.width = newWidth + 'px';
            panel.style.maxWidth = newWidth + 'px';
        },

        endResize() {
            if (this.isResizing) {
                document.body.style.userSelect = '';
                document.body.style.cursor = '';
            }
            this.isResizing = false;
        },

        // ─── Types ─────────────────────────────────────────
        loadTypes() {
            const ORDER = [
                'request', 'exception', 'job', 'command',
                'mail', 'notification', 'schedule', 'event', 'client_request',
            ];

            fetch(`${SARTO_PREFIX}/types`)
                .then(r => r.json())
                .then(d => {
                    const fromDb = d.types || [];
                    const dbMap  = Object.fromEntries(fromDb.map(t => [t.type, t.count]));

                    // Known types in priority order, then any unknown custom types appended
                    const ordered = ORDER.filter(t => t in dbMap).map(t => ({ type: t, count: dbMap[t] }));
                    const custom  = fromDb.filter(t => !ORDER.includes(t.type));

                    this.types = [...ordered, ...custom];
                });
        },

        // ─── Type filter change ────────────────────────────
        onTypeChange() {
            this.search();
        },

        // ─── Search ────────────────────────────────────────
        _buildParams(beforeSequence = null) {
            const params = new URLSearchParams();
            if (this.query) params.set('q', this.query);
            params.set('limit', this.filters.limit || '50');
            params.set('index_only', '1');

            const filterMap = {
                type:           'type',
                date_from:      'date_from',
                date_to:        'date_to',
                time_range:     'time_range',
                user_id:        'user_id',
                tag:            'tag',
                status:         'status',
                method:         'method',
                log_level:      'log_level',
                batch_id:       'batch_id',
            };
            for (const [k, param] of Object.entries(filterMap)) {
                if (this.filters[k]) params.set(param, this.filters[k]);
            }

            if (beforeSequence) params.set('before_sequence', beforeSequence);
            return params;
        },

        search() {
            this.loading       = true;
            this.hasMore       = false;
            this.lastSequence  = null;
            this.entries       = [];
            this.selectedEntry = null;
            this.batchTree     = null;
            this.timeline      = null;

            const params   = this._buildParams();
            const endpoint = (this.semanticMode && this.query) ? '/search' : '/entries';
            fetch(`${SARTO_PREFIX}${endpoint}?${params}`)
                .then(r => r.json())
                .then(d => {
                    this.entries    = d.entries || [];
                    this.resultType = d.type || '';
                    this.loading    = false;
                    this._updatePagination(d);
                    this._pushUrl();
                })
                .catch(() => { this.loading = false; });
        },

        loadMore() {
            if (this.loadingMore || !this.lastSequence) return;
            this.loadingMore = true;

            const params   = this._buildParams(this.lastSequence);
            const endpoint = (this.semanticMode && this.query) ? '/search' : '/entries';
            fetch(`${SARTO_PREFIX}${endpoint}?${params}`)
                .then(r => r.json())
                .then(d => {
                    const more   = d.entries || [];
                    this.entries = [...this.entries, ...more];
                    this.loadingMore = false;
                    this._updatePagination(d);
                })
                .catch(() => { this.loadingMore = false; });
        },

        _updatePagination(responseData) {
            // Use server-sent has_more when available (batch view provides it)
            if (responseData && responseData.has_more !== undefined) {
                this.hasMore = !!responseData.has_more;
            } else {
                const limit    = parseInt(this.filters.limit || '50');
                const lastPage = this.entries.slice(-limit);
                this.hasMore   = lastPage.length >= limit;
            }
            const last = this.entries[this.entries.length - 1];
            // _batch_cursor is the min sequence across all index entries of shown batches
            // (server sets it on the last entry to prevent duplicate batches on load-more)
            this.lastSequence = last ? (last._batch_cursor ?? last.sequence) : null;
            if (!this.lastSequence) this.hasMore = false;
        },

        _resetAccordion() {},

        // ─── URL state sync ────────────────────────────────
        _pushUrl() {
            const params = new URLSearchParams();
            if (this.query) params.set('q', this.query);
            if (this.semanticMode) params.set('ai', '1');
            for (const [k, v] of Object.entries(this.filters)) {
                if (v && v !== '' && !(k === 'limit' && v === '50')) params.set(k, v);
            }
            const qs = params.toString();
            const url = qs ? `?${qs}` : window.location.pathname;
            window.history.replaceState({}, '', url);
        },

        _restoreFromUrl() {
            const params = new URLSearchParams(window.location.search);
            if (params.has('q'))           this.query = params.get('q');
            if (params.get('ai') === '1')  this.semanticMode = true;
            for (const k of Object.keys(this.filters)) {
                if (params.has(k)) this.filters[k] = params.get(k);
            }
        },

        resetAll() {
            this.query        = '';
            this.semanticMode = false;
            this.hasMore      = false;
            this.lastSequence = null;
            for (const k of Object.keys(this.filters)) {
                this.filters[k] = k === 'limit' ? '50' : '';
            }
            this.search();
        },

        // ─── Entry selection (detail panel) ───────────────
        selectEntry(entry) {
            this.selectedEntry        = entry;
            this.detailTab            = 'entry';
            this.batchTree            = null;
            this.timeline             = null;
            this.timelineOrder        = 'asc';
            this.openTreeSections     = [];
            this.expandedTreeRows     = [];
            this.expandedTimelineRows = [];
            this.aiExplain            = null;
            this.aiExplainLoading     = false;
            this.perfPanelOpen        = false;
            this.expandedStacks       = [];
            this.entryStackExpanded   = false;
            this.showRawEntry         = false;
            this.similarBatches       = [];
            this.similarLoaded        = false;
        },

        // ─── Batch tree (right panel, All-entries view) ───
        loadBatchTree() {
            if (this.detailTab === 'batch-tree' && this.batchTree) return;
            this.detailTab        = 'batch-tree';
            this.batchTreeLoading = true;
            this.batchTree        = null;
            this.openTreeSections = [];

            fetch(`${SARTO_PREFIX}/batch-tree?batch_id=${encodeURIComponent(this.selectedEntry.batch_id)}`)
                .then(r => r.json())
                .then(d => {
                    this.batchTree        = d;
                    this.batchTreeLoading = false;
                    // Batch tree starts fully collapsed by user request.
                    this.openTreeSections = [];
                })
                .catch(() => { this.batchTreeLoading = false; });
        },

        toggleTreeSection(type) {
            if (this.openTreeSections.includes(type)) {
                this.openTreeSections = this.openTreeSections.filter(t => t !== type);
            } else {
                this.openTreeSections.push(type);
            }
        },

        toggleTreeRow(uuid) {
            if (this.expandedTreeRows.includes(uuid)) {
                this.expandedTreeRows = this.expandedTreeRows.filter(u => u !== uuid);
            } else {
                this.expandedTreeRows.push(uuid);
            }
        },

        // ─── Timeline ──────────────────────────────────────
        loadTimeline() {
            const had = !!this.timeline;
            this.detailTab = 'timeline';
            if (had) return;
            this._fetchTimeline();
        },

        loadPerformance() {
            const had = !!this.timeline;
            this.detailTab = 'performance';
            if (had) return;
            this._fetchTimeline();
        },

        _fetchTimeline() {
            this.timelineLoading = true;
            this.timeline        = null;

            fetch(`${SARTO_PREFIX}/sequence?batch_id=${encodeURIComponent(this.selectedEntry.batch_id)}`)
                .then(r => r.json())
                .then(d => {
                    // Compute max duration for waterfall bars per-type group so that
                    // short query bars (< 1ms) aren't dwarfed by a 3s request bar.
                    // Root request/job/command gets its own scale; everything else scales together.
                    const root    = d.primary_uuid ? (d.entries || []).find(e => e.uuid === d.primary_uuid) : null;
                    const rootMs  = root?.duration_own_ms || 0;
                    const childMs = (d.entries || [])
                        .filter(e => e.uuid !== d.primary_uuid && e.duration_own_ms != null)
                        .map(e => e.duration_own_ms);
                    d.max_ms       = Math.max(...childMs, 1);   // scale for non-root entries
                    d.root_max_ms  = Math.max(rootMs, 1);       // scale for root entry only
                    this.timeline        = d;
                    this.timelineLoading = false;

                    // Fetch explain issues in the background (non-blocking)
                    this.timelineIssues = [];
                    const batchIdForExplain = this.selectedEntry?.batch_id;
                    if (batchIdForExplain) {
                        fetch(`${SARTO_PREFIX}/batches/${encodeURIComponent(batchIdForExplain)}/explain`)
                            .then(r => r.ok ? r.json() : null)
                            .then(ed => { if (ed?.issues) this.timelineIssues = ed.issues; })
                            .catch(() => {});
                    }
                })
                .catch(() => { this.timelineLoading = false; });
        },

        // ─── Similar batches (AI vector search) ───────────
        loadSimilarBatches() {
            if (!this.aiAvailable) return;
            if (this.detailTab === 'similar' && this.similarLoaded) return;
            this.detailTab      = 'similar';
            this.similarLoading = true;
            this.similarBatches = [];
            this.similarLoaded  = false;

            const batchId = this.selectedEntry?.batch_id;
            if (!batchId) { this.similarLoading = false; return; }

            fetch(`${SARTO_PREFIX}/search/similar?batch_id=${encodeURIComponent(batchId)}&limit=5`)
                .then(r => r.json())
                .then(d => {
                    this.similarBatches = d.entries || [];
                    this.similarLoading = false;
                    this.similarLoaded  = true;
                })
                .catch(() => {
                    this.similarLoading = false;
                    this.similarLoaded  = true;
                });
        },

        toggleTimelineRow(uuid) {
            if (this.expandedTimelineRows.includes(uuid)) {
                this.expandedTimelineRows = this.expandedTimelineRows.filter(u => u !== uuid);
            } else {
                this.expandedTimelineRows.push(uuid);
            }
        },

        toggleStackExpand(uuid) {
            if (this.expandedStacks.includes(uuid)) {
                this.expandedStacks = this.expandedStacks.filter(u => u !== uuid);
            } else {
                this.expandedStacks.push(uuid);
            }
        },

        sortedTimeline() {
            if (!this.timeline || !this.timeline.entries) return [];
            // Pin root trigger first, then sort remaining entries by time
            const primaryUuid = this.timeline.primary_uuid;
            const root = primaryUuid
                ? this.timeline.entries.find(e => e.uuid === primaryUuid)
                : null;
            const children = primaryUuid
                ? this.timeline.entries.filter(e => e.uuid !== primaryUuid)
                : this.timeline.entries;
            const sorted = this.timelineOrder === 'desc' ? [...children].reverse() : [...children];
            return root ? [root, ...sorted] : sorted;
        },

        // ─── Waterfall helpers ─────────────────────────────
        waterfallPos(item) {
            const total = (this.timeline && this.timeline.duration_ms) || 0;
            if (!total) return { left: 0, width: 100 };
            const start = Math.max(0, Math.min(total, item.delta_ms || 0));
            const dur   = Math.max(0, item.duration_own_ms || 0);
            const left  = (start / total) * 100;
            // Always reserve a couple of px so zero-duration events remain visible
            const widthPct = Math.max(0.6, (dur / total) * 100);
            const right = Math.min(100, left + widthPct);
            return { left: Number(left.toFixed(2)), width: Number((right - left).toFixed(2)) };
        },

        waterfallTicks() {
            const total = (this.timeline && this.timeline.duration_ms) || 0;
            if (!total) return [];
            return [0, 0.25, 0.5, 0.75, 1].map(p => ({
                pct: p * 100,
                label: fmtMs(Math.round(total * p)),
            }));
        },

        // ─── Performance / bottleneck derivations ──────────
        perfStatus() {
            const s = (this.timeline && this.timeline.summary) || {};
            const issues = this.timelineIssues || [];
            const high = issues.some(i => i.severity === 'high');
            const med  = issues.some(i => i.severity === 'medium');
            if (high || (s.n_plus_one || 0) > 0 || (s.slow_count || 0) > 0) {
                return { level: 'high', label: 'Issues found' };
            }
            if (med || (s.duplicate_groups || 0) > 0 || ((this.timeline && this.timeline.duration_ms) || 0) > 800) {
                return { level: 'warn', label: 'Watch closely' };
            }
            return { level: 'ok', label: 'Healthy' };
        },

        topSlowQueries() {
            const entries = (this.timeline && this.timeline.entries) || [];
            return entries
                .filter(e => e.type === 'query' && e.is_slow && e.duration_own_ms != null)
                .sort((a, b) => (b.duration_own_ms || 0) - (a.duration_own_ms || 0))
                .slice(0, 5);
        },

        topDuplicateGroups() {
            const entries = (this.timeline && this.timeline.entries) || [];
            const groups  = new Map();
            for (const e of entries) {
                if (e.type !== 'query') continue;
                if (!(e.duplicate_count > 1 || e.is_n_plus_one)) continue;
                const key = e.family_hash || ((e.content && (e.content.sql || e.content.query)) || e.uuid);
                if (!groups.has(key)) {
                    groups.set(key, {
                        key,
                        count: 0,
                        total_ms: 0,
                        sample: (e.content && (e.content.sql || e.content.query)) || '(unknown query)',
                        origin: e.origin || null,
                        is_n_plus_one: !!e.is_n_plus_one,
                        first_uuid: e.uuid,
                    });
                }
                const g = groups.get(key);
                g.count    += 1;
                g.total_ms += (e.duration_own_ms || 0);
                if (e.is_n_plus_one) g.is_n_plus_one = true;
            }
            return [...groups.values()]
                .sort((a, b) => b.count - a.count || b.total_ms - a.total_ms)
                .slice(0, 3);
        },

        jumpToTimelineRow(uuid) {
            if (!uuid) return;
            if (!this.expandedTimelineRows.includes(uuid)) {
                this.expandedTimelineRows.push(uuid);
            }
            this.$nextTick(() => {
                const el = document.getElementById(`wf-${uuid}`);
                if (el && el.scrollIntoView) {
                    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    el.style.outline = '2px solid #6366f1';
                    setTimeout(() => { el.style.outline = ''; }, 1400);
                }
            });
        },

        loadAiExplain() {
            if (this.aiExplainLoading) return;
            const batchId = this.timeline?.batch_id;
            if (!batchId) return;
            this.aiExplainLoading = true;
            this.aiExplain = null;
            const url = `${SARTO_PREFIX}/batches/${encodeURIComponent(batchId)}/ai-explain`;
            fetch(url, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                },
                credentials: 'same-origin',
            })
            .then(r => {
                if (r.status === 429) { this.aiExplain = { available: false, reason: 'Rate limit exceeded — try again in a minute.' }; return null; }
                if (!r.ok)            { this.aiExplain = { available: false, reason: `Server returned ${r.status}.` }; return null; }
                return r.json();
            })
            .then(data => { if (data) this.aiExplain = data; })
            .catch(err => { this.aiExplain = { available: false, reason: `Network error: ${err && err.message || err}` }; })
            .finally(() => { this.aiExplainLoading = false; });
        },

        // Tiny safe markdown renderer for AI Explain output.
        // Supports: **bold**, `code`, headings (# / ##), simple paragraphs, "- " lists.
        renderMarkdown(src) {
            if (!src) return '';
            const esc = (s) => String(s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            const lines = String(src).split(/\r?\n/);
            const out = []; let inList = false;
            const flushList = () => { if (inList) { out.push('</ul>'); inList = false; } };
            for (let raw of lines) {
                const line = raw.replace(/\s+$/, '');
                if (!line.trim()) { flushList(); continue; }
                let m;
                if ((m = line.match(/^#{1,3}\s+(.*)$/))) {
                    flushList();
                    const lvl = (line.match(/^#+/) || ['#'])[0].length;
                    out.push(`<h${lvl + 3} style="margin:.4rem 0 .2rem;font-size:.95rem">${esc(m[1])}</h${lvl + 3}>`);
                    continue;
                }
                if (line.match(/^\s*[-*]\s+/)) {
                    if (!inList) { out.push('<ul style="margin:.2rem 0 .4rem 1.1rem;padding:0">'); inList = true; }
                    out.push(`<li>${this.inlineMd(line.replace(/^\s*[-*]\s+/, ''))}</li>`);
                    continue;
                }
                flushList();
                out.push(`<p style="margin:.3rem 0">${this.inlineMd(line)}</p>`);
            }
            flushList();
            return out.join('');
        },
        inlineMd(s) {
            const esc = (x) => String(x).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
            return esc(s)
                .replace(/`([^`]+)`/g, '<code style="background:#f3f4f6;padding:0 .25rem;border-radius:.2rem;font-family:ui-monospace,monospace;font-size:.85rem">$1</code>')
                .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        },

        // ─── Helpers ───────────────────────────────────────
        entryTitle(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'request':        return `${c.method || '?'} ${c.uri || c.path || ''}`;
                case 'exception':      return c.class || c.exception || 'Exception';
                case 'query':          return (c.sql || '').substring(0, 120);
                case 'job':            return c.name || c.job || 'Job';
                case 'log':            return (c.message || '').substring(0, 120);
                case 'cache':          return `${(c.type || 'cache').toUpperCase()} ${c.key || ''}`;
                case 'command':        return c.command || 'Artisan command';
                case 'schedule':       return c.command || 'Scheduled task';
                case 'gate':           return `${c.result ? c.result.toUpperCase() : '?'}: ${c.ability || ''}`;
                case 'model':          return `${c.model || c.table || 'Model'} ${c.action || ''}`;
                case 'notification':   return c.notification || c.class || 'Notification';
                case 'event':          return c.name || c.event || 'Event';
                case 'mail':           return c.subject || c.mailable || 'Mail';
                case 'redis':          return c.command || 'Redis';
                case 'client_request': return `${c.method || '?'} ${c.uri || c.url || ''}`;
                case 'view':           return c.name || c.view || 'View';
                default:               return entry.type;
            }
        },

        entrySub(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'request':
                    return [
                        c.response_status,
                        c.duration != null ? fmtMs(c.duration) : null,
                        c.controller_action || null,
                    ].filter(Boolean).join(' · ');
                case 'exception':
                    return (c.message || '').substring(0, 100);
                case 'query':
                    return [
                        c.connection || null,
                        c.time != null ? fmtMs(c.time) : null,
                        c.slow ? '⚠ SLOW' : null,
                    ].filter(Boolean).join(' · ');
                case 'job':
                    return [c.status || null, c.queue || null, c.connection || null].filter(Boolean).join(' · ');
                case 'log': {
                    const cf = c.context?.file;
                    if (cf) {
                        const short = cf.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
                        return short + (c.context?.line ? `:${c.context.line}` : '');
                    }
                    return '';
                }
                case 'cache':
                    return [c.type ? c.type.toUpperCase() : null, c.key ? `"${String(c.key).substring(0,40)}"` : null].filter(Boolean).join(' ');
                case 'command':
                    return c.exit_code != null ? `exit: ${c.exit_code}` : '';
                case 'schedule':
                    return c.expression || '';
                case 'model':
                    return [c.action || null, (c.model || '').split('\\').pop() || null].filter(Boolean).join(' on ');
                case 'event':
                    return (c.name || '').split('\\').pop() || '';
                case 'gate':
                    return [c.result ? c.result.toUpperCase() : null, c.ability || null].filter(Boolean).join(': ');
                case 'redis':
                    return c.time != null ? fmtMs(c.time) : '';
                case 'client_request':
                    return [c.response_status || null, c.duration != null ? fmtMs(c.duration) : null].filter(Boolean).join(' · ');
                case 'mail':
                    if (!c.to) return '';
                    return (Array.isArray(c.to) ? c.to.map(t => t.address || t).join(', ') : String(c.to)).substring(0, 60);
                case 'notification':
                    return c.channel || '';
                case 'view':
                    return c.name || '';
                default:
                    return '';
            }
        },

        // ─── Batch card helpers ────────────────────────────────
        batchCardSub(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'request':
                    return [
                        c.duration != null ? fmtMs(c.duration) : null,
                        c.controller_action || null,
                        c.ip_address || null,
                    ].filter(Boolean).join(' · ');
                case 'exception':
                    return (c.message || '').substring(0, 80);
                case 'job':
                    return [
                        c.status ? c.status.toUpperCase() : null,
                        c.queue ? `queue:${c.queue}` : null,
                        c.tries != null ? `attempt ${c.tries}` : null,
                    ].filter(Boolean).join(' · ');
                case 'command':
                    return c.exit_code != null ? `exit: ${c.exit_code}` : '';
                case 'log': {
                    const cf = c.context?.file;
                    if (cf) {
                        const short = cf.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
                        return short + (c.context?.line ? `:${c.context.line}` : '');
                    }
                    return (c.level || '').toUpperCase();
                }
                case 'schedule':
                    return [c.expression || null, c.description || null].filter(Boolean).join(' — ');
                default:
                    return this.entrySub(entry);
            }
        },

        // ─── Right-side meta on each row (timing, status) ──────
        accRowMeta(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'query':
                    return c.time != null
                        ? (c.slow ? '⚠ ' : '') + fmtMs(c.time)
                        : '';
                case 'request':
                    return [
                        c.response_status || null,
                        c.duration != null ? fmtMs(c.duration) : null,
                    ].filter(Boolean).join(' ');
                case 'client_request':
                    return [
                        c.response_status || null,
                        c.duration != null ? fmtMs(c.duration) : null,
                    ].filter(Boolean).join(' ');
                case 'redis':
                    return c.time != null ? fmtMs(c.time) : '';
                case 'job':
                    return c.status || '';
                case 'gate':
                    return c.result ? c.result.toUpperCase() : '';
                case 'cache':
                    return c.type ? c.type.toUpperCase() : '';
                case 'model':
                    return c.action || '';
                case 'log':
                    return c.level ? c.level.toUpperCase() : '';
                case 'exception':
                    return c.line ? `line ${c.line}` : '';
                default:
                    return '';
            }
        },

        sortedBatchStats(stats, ownType = null) {
            const HIDDEN = new Set(['gate', 'model', 'cache', 'redis', 'view', 'dump']);
            return Object.entries(stats)
                .filter(([type]) => !HIDDEN.has(type) && type !== ownType)
                .sort(([, a], [, b]) => b - a);
        },

        chipLabel(type, count) {
            return `${type} ×${count}`;
        },

        treeRowSummary(row) {
            return this.entryTitle(row);
        },

        treeRowMeta(row) {
            const c = row.content || {};
            if (row.type === 'query') return c.time ? `${c.time}ms` : '';
            if (row.type === 'request') return c.response_status || '';
            if (row.type === 'gate') return c.result || '';
            if (row.type === 'cache') return c.type || '';
            return row.sequence ? `#${row.sequence}` : '';
        },

        originLabel(origin) {
            if (!origin) return '';
            const file = (origin.file || '').replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
            const fileLine = origin.line ? `${file}:${origin.line}` : file;

            // Prefer Class@method for max debuggability when the backtrace gave us them.
            if (origin.class && origin.function) {
                const shortClass = String(origin.class).split('\\').pop();
                return `${shortClass}@${origin.function} · ${fileLine}`;
            }
            if (origin.function) {
                return `${origin.function}() · ${fileLine}`;
            }

            // Fallback: derive a class-ish name from the filename for readability.
            const m = file.match(/([A-Za-z0-9_]+)\.php$/);
            if (m) return `${m[1]} · ${fileLine}`;

            return fileLine;
        },

        /**
         * Split origin metadata into the two visual rows the timeline renders:
         *   primary   = "Class@method"      — the operation you debug
         *   secondary = "app/.../X.php:42"  — the location you open
         * primary may be empty when only file/line are known; the SPA hides it.
         */
        originParts(origin) {
            if (!origin) return { primary: '', secondary: '' };
            const file = (origin.file || '').replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
            const secondary = origin.line ? `${file}:${origin.line}` : file;
            let primary = '';
            if (origin.class && origin.function) {
                primary = `${String(origin.class).split('\\').pop()}@${origin.function}`;
            } else if (origin.function) {
                primary = `${origin.function}()`;
            } else if (origin.class) {
                primary = String(origin.class).split('\\').pop();
            } else {
                const m = file.match(/([A-Za-z0-9_]+)\.php$/);
                if (m) primary = m[1];
            }
            return { primary, secondary };
        },

        /** Trim absolute path to show from app/ or vendor/ */
        shortPath(filePath) {
            if (!filePath) return '';
            return filePath.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
        },

        /** Human-readable milliseconds */
        formatDuration(ms) {
            return fmtMs(ms);
        },

        telescopeDetailUrl(entry) {
            const route = TYPE_ROUTES[entry.type] || entry.type + 's';
            return `${TELESCOPE_PATH}/${route}/${entry.uuid}`;
        },

        typeColor(type) {
            return TYPE_COLORS[type] || '#9ca3af';
        },

        /** Inline style for type badges and chips — unified with timeline colors. */
        typeBadgeStyle(type) {
            const c = this.typeColor(type);
            return `background:${c}22;color:${c};border:1px solid ${c}44`;
        },

        statusClass(status) {
            if (!status) return '';
            const s = parseInt(status);
            if (s < 300) return 'ts-status-2xx';
            if (s < 400) return 'ts-status-3xx';
            if (s < 500) return 'ts-status-4xx';
            return 'ts-status-5xx';
        },

        relativeTime(ts) {
            if (!ts) return '';
            const d = new Date(ts);
            const diff = (Date.now() - d.getTime()) / 1000;
            if (diff < 60)    return `${Math.floor(diff)}s ago`;
            if (diff < 3600)  return `${Math.floor(diff / 60)}m ago`;
            if (diff < 86400) return `${Math.floor(diff / 3600)}h ago`;
            return d.toLocaleDateString();
        },

        // ─── Stack trace helpers ───────────────────────────

        /** Last segment of a fully-qualified class name. */
        shortClassName(fqcn) {
            if (!fqcn) return '';
            return fqcn.split('\\').pop();
        },

        /** Everything before the last backslash. */
        namespaceOf(fqcn) {
            if (!fqcn) return '';
            const parts = fqcn.split('\\');
            return parts.length > 1 ? parts.slice(0, -1).join('\\') : '';
        },

        /** Extract vendor/package from an absolute file path. */
        vendorPackage(filePath) {
            if (!filePath) return 'vendor';
            const m = (filePath || '').match(/vendor\/([^/]+\/[^/]+)/);
            return m ? m[1] : 'vendor';
        },

        /**
         * Parse a raw PHP string trace (format: "#N /abs/path(line): Class->method()")
         * into the same frame shape used by parsed Telescope stacks.
         * Skips pure Illuminate/Symfony frames; marks app code by /app/ not in /vendor/.
         */
        parseRawTrace(traceStr) {
            if (!traceStr || typeof traceStr !== 'string') return [];
            const frames = [];
            for (const line of traceStr.split('\n')) {
                const m = line.match(/^#\d+\s+(.+?)\((\d+)\):\s+(.+)$/);
                if (!m) continue;
                const file    = m[1];
                const lineNum = parseInt(m[2]);
                const call    = m[3]; // "Class->method()" or "Class::method()"

                // Skip pure framework internals to reduce noise
                if (file.includes('/Illuminate/Pipeline/') || file.includes('/Symfony/')) continue;

                let cls = null, fn = null;
                const arrow  = call.match(/^(.+)->([^(]+)/);
                const static_ = call.match(/^(.+)::([^(]+)/);
                if (arrow)   { cls = arrow[1];   fn = arrow[2]; }
                else if (static_) { cls = static_[1]; fn = static_[2]; }

                const isApp = file.includes('/app/') && !file.includes('/vendor/');
                frames.push({
                    file:        file.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/'),
                    line:        lineNum,
                    function:    fn,
                    class:       cls,
                    is_app_code: isApp,
                });
            }
            return frames.slice(0, 25);
        },

        /** CSS class suffix for a log level. */
        logLevelClass(level) {
            const l = (level || '').toLowerCase();
            if (l === 'alert') return 'alert-lvl';
            return l || 'info';
        },

        // ─── Type-specific entry view ──────────────────────

        /**
         * Build an array of display sections for the Entry detail panel.
         * Each section: { type: 'kv'|'code'|'list'|'preview'|'stack'|'alert', title, ... }
         */
        entryView(entry) {
            if (!entry) return [];
            const c = entry.content || {};
            const sections = [];

            const kv = (title, rows) => {
                const items = rows.filter(r => r.val != null && r.val !== '' && r.val !== undefined);
                if (items.length) sections.push({ type: 'kv', title, items });
            };
            const code = (title, val) => {
                if (val == null) return;
                if (typeof val === 'object' && !Array.isArray(val) && !Object.keys(val).length) return;
                if (val === '' || val === '[]') return;
                sections.push({ type: 'code', title, val });
            };
            const list = (title, items) => {
                if (Array.isArray(items) && items.length) sections.push({ type: 'list', title, items });
            };
            const stack = (title, frames) => {
                if (frames && frames.length) sections.push({ type: 'stack', title, val: frames });
            };

            switch (entry.type) {
                case 'request':
                    kv('Request', [
                        { key: 'Method',     val: c.method },
                        { key: 'URI',        val: c.uri },
                        { key: 'Status',     val: c.response_status },
                        { key: 'Duration',   val: c.duration != null ? `${c.duration}ms` : null },
                        { key: 'Memory',     val: c.memory   != null ? `${c.memory}MB`   : null },
                        { key: 'Controller', val: c.controller_action },
                        { key: 'IP',         val: c.ip_address },
                        { key: 'Hostname',   val: c.hostname },
                    ]);
                    if (c.user?.id) kv('User', [
                        { key: 'ID',    val: c.user.id },
                        { key: 'Name',  val: c.user.name },
                        { key: 'Email', val: c.user.email },
                    ]);
                    list('Middleware', c.middleware);
                    code('Request Headers',  c.headers);
                    if (c.payload && c.payload !== '[]') code('Payload', c.payload);
                    if (c.session && Object.keys(c.session || {}).length) code('Session', c.session);
                    code('Response Headers', c.response_headers);
                    code('Response',         c.response);
                    break;

                case 'exception':
                    kv('Exception', [
                        { key: 'Class',       val: c.class },
                        { key: 'Message',     val: c.message },
                        { key: 'File',        val: c.file },
                        { key: 'Line',        val: c.line },
                        { key: 'Occurrences', val: c.occurrences },
                        { key: 'Hostname',    val: c.hostname },
                    ]);
                    if (c.user?.id) kv('User', [
                        { key: 'ID',    val: c.user.id },
                        { key: 'Name',  val: c.user.name },
                        { key: 'Email', val: c.user.email },
                    ]);
                    if (c.context && Object.keys(c.context || {}).length) code('Context', c.context);
                    if (c.line_preview && Object.keys(c.line_preview || {}).length)
                        sections.push({ type: 'preview', title: 'Line Preview', val: c.line_preview, highlight: c.line });
                    stack('Stack Trace', entry.stack);
                    break;

                case 'log': {
                    // Prominent level-colored message banner
                    sections.push({ type: 'alert', level: this.logLevelClass(c.level), levelLabel: (c.level || '').toUpperCase(), message: c.message });

                    kv('Log', [
                        { key: 'Level',    val: (c.level || '').toUpperCase() },
                        { key: 'Hostname', val: c.hostname },
                    ]);
                    if (c.user?.id) kv('User', [
                        { key: 'ID',    val: c.user.id },
                        { key: 'Name',  val: c.user.name },
                        { key: 'Email', val: c.user.email },
                    ]);

                    const ctx = c.context || {};
                    if (typeof ctx === 'object' && Object.keys(ctx).length) {
                        // User nested in context
                        if (ctx.user?.id && !c.user?.id) kv('User', [
                            { key: 'ID',    val: ctx.user.id },
                            { key: 'Name',  val: ctx.user.name },
                            { key: 'Email', val: ctx.user.email },
                        ]);

                        // Error details embedded in context (e.g. caught exception re-logged)
                        if (ctx.message || ctx.file) kv('Error Context', [
                            { key: 'Message', val: ctx.message },
                            { key: 'File',    val: ctx.file ? ctx.file.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/') : null },
                            { key: 'Line',    val: ctx.line },
                            { key: 'Code',    val: ctx.code },
                        ]);

                        // Raw string trace in context → parse into beautiful stack
                        if (typeof ctx.trace === 'string') {
                            const parsed = this.parseRawTrace(ctx.trace);
                            stack('Stack Trace', parsed);
                        }

                        // Other interesting context fields (exclude already-shown meta)
                        const skip = new Set(['user', 'trace', 'message', 'file', 'line', 'code', 'previous']);
                        const remaining = Object.fromEntries(Object.entries(ctx).filter(([k]) => !skip.has(k)));
                        if (Object.keys(remaining).length) code('Context', remaining);
                    } else if (typeof ctx === 'string' || (ctx && !Object.keys(ctx).length)) {
                        // Scalar context
                        code('Context', ctx);
                    }
                    break;
                }

                case 'query':
                    kv('Query', [
                        { key: 'Connection', val: c.connection || c.driver },
                        { key: 'Time',       val: c.time != null ? `${c.time}ms` : null },
                        { key: 'Slow',       val: c.slow ? 'Yes ⚠' : null },
                        { key: 'File',       val: entry.origin?.file },
                        { key: 'Line',       val: entry.origin?.line },
                    ]);
                    code('SQL', c.sql || c.query);
                    if (Array.isArray(c.bindings) && c.bindings.length) code('Bindings', c.bindings);
                    break;

                case 'job':
                    kv('Job', [
                        { key: 'Name',       val: c.name || c.displayName },
                        { key: 'Status',     val: c.status },
                        { key: 'Queue',      val: c.queue },
                        { key: 'Connection', val: c.connection },
                        { key: 'Tries',      val: c.tries },
                        { key: 'Timeout',    val: c.timeout },
                        { key: 'Max Tries',  val: c.maxTries },
                    ]);
                    if (c.exception) kv('Failure', [{ key: 'Error', val: c.exception }]);
                    if (c.data) code('Data', c.data);
                    break;

                case 'event':
                    kv('Event', [{ key: 'Name', val: c.name }]);
                    if (c.data != null)        code('Payload',   c.data);
                    if (c.listeners?.length)   code('Listeners', c.listeners);
                    break;

                case 'cache':
                    kv('Cache', [
                        { key: 'Type',       val: c.type },
                        { key: 'Key',        val: c.key },
                        { key: 'Expiration', val: c.expiration },
                    ]);
                    if (c.value != null) code('Value', c.value);
                    break;

                case 'gate':
                    kv('Gate', [
                        { key: 'Ability',   val: c.ability },
                        { key: 'Result',    val: c.result },
                        { key: 'Arguments', val: c.arguments ? JSON.stringify(c.arguments) : null },
                    ]);
                    if (c.user?.id) kv('User', [
                        { key: 'ID',   val: c.user.id },
                        { key: 'Name', val: c.user.name },
                    ]);
                    break;

                case 'model':
                    kv('Model', [
                        { key: 'Model',  val: c.model },
                        { key: 'Action', val: c.action },
                    ]);
                    if (c.changes    && Object.keys(c.changes    || {}).length) code('Changes',    c.changes);
                    if (c.properties && Object.keys(c.properties || {}).length) code('Properties', c.properties);
                    break;

                case 'notification':
                    kv('Notification', [
                        { key: 'Class',      val: c.notification },
                        { key: 'Notifiable', val: c.notifiable },
                        { key: 'Channel',    val: c.channel },
                        { key: 'Queued',     val: c.queued != null ? (c.queued ? 'Yes' : 'No') : null },
                    ]);
                    break;

                case 'mail':
                    kv('Mail', [
                        { key: 'Subject', val: c.subject },
                        { key: 'Mailer',  val: c.mailer },
                        { key: 'From',    val: Array.isArray(c.from) ? c.from.map(f => f.name ? `${f.name} <${f.address}>` : f.address).join(', ') : c.from },
                        { key: 'To',      val: Array.isArray(c.to)   ? c.to.map(f   => f.name ? `${f.name} <${f.address}>` : f.address).join(', ') : c.to },
                        { key: 'Queued',  val: c.queued != null ? (c.queued ? 'Yes' : 'No') : null },
                    ]);
                    if (c.html) code('Preview (HTML)', c.html);
                    break;

                case 'redis':
                    code('Command', [c.command, ...(Array.isArray(c.parameters) ? c.parameters : [])].join(' '));
                    break;

                case 'client_request':
                    kv('HTTP Client', [
                        { key: 'Method',   val: c.method },
                        { key: 'URI',      val: c.uri },
                        { key: 'Status',   val: c.response_status },
                        { key: 'Duration', val: c.duration != null ? `${c.duration}ms` : null },
                    ]);
                    code('Request Headers',  c.request_headers || c.headers);
                    if (c.payload) code('Request Body', c.payload);
                    code('Response Headers', c.response_headers);
                    code('Response',         c.response);
                    break;

                case 'command':
                    kv('Artisan Command', [
                        { key: 'Command',   val: c.command },
                        { key: 'Exit Code', val: c.exit_code },
                    ]);
                    if (c.arguments && Object.keys(c.arguments || {}).length) code('Arguments', c.arguments);
                    if (c.options   && Object.keys(c.options   || {}).length) code('Options',   c.options);
                    if (c.output) code('Output', c.output);
                    break;

                case 'schedule':
                    kv('Scheduled Task', [
                        { key: 'Command',     val: c.command },
                        { key: 'Expression',  val: c.expression },
                        { key: 'Description', val: c.description },
                        { key: 'Timezone',    val: c.timezone },
                    ]);
                    if (c.output) code('Output', c.output);
                    break;

                case 'view':
                    kv('View', [
                        { key: 'Name',   val: c.name },
                        { key: 'Path',   val: c.path },
                        { key: 'Locale', val: c.locale },
                    ]);
                    if (c.data && Object.keys(c.data || {}).length) code('Data', c.data);
                    break;

                default:
                    code('Content', c);
            }
            return sections;
        },

        /**
         * Copy a value to the clipboard with non-destructive button feedback.
         * Stores the original innerHTML on the element so the icon survives
         * the temporary "Copied" swap (the previous version overwrote
         * textContent and erased the SVG permanently).
         */
        async copyToClipboard(btn, val) {
            const text = typeof val === 'string' ? val : JSON.stringify(val, null, 2);
            try {
                await navigator.clipboard.writeText(text);
            } catch (_) { return; }
            if (btn._tsCopyTimer) {
                clearTimeout(btn._tsCopyTimer);
            } else {
                btn._tsOrigHtml = btn.innerHTML;
            }
            btn.classList.add('copied');
            btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg><span>Copied</span>';
            btn._tsCopyTimer = setTimeout(() => {
                btn.classList.remove('copied');
                btn.innerHTML = btn._tsOrigHtml;
                btn._tsCopyTimer = null;
            }, 1400);
        },
    };
}
</script>
</body>
</html>
