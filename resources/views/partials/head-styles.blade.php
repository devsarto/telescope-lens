        [x-cloak] { display: none !important; }

        /* ─── Page chrome ─────────────────────────────────────── */
        body { height: 100vh; height: 100dvh; margin: 0; overflow: hidden; }
        .ts-page { display: flex; flex-direction: column; height: 100vh; height: 100dvh; overflow: hidden; }
        .ts-page-body { display: flex; flex-direction: column; flex: 1; overflow: hidden; }

        /* ─── Global thin scrollbar (all scrollable areas in the SPA) ─── */
        .ts-page ::-webkit-scrollbar { width: 5px; height: 5px; }
        .ts-page ::-webkit-scrollbar-track { background: transparent; }
        .ts-page ::-webkit-scrollbar-thumb { background: rgba(0,0,0,0.15); border-radius: 4px; }
        .ts-page ::-webkit-scrollbar-thumb:hover { background: rgba(0,0,0,0.28); }
        .ts-page ::-webkit-scrollbar-corner { background: transparent; }
        .ts-page * { scrollbar-width: thin; scrollbar-color: rgba(0,0,0,0.15) transparent; }
        /* Dark mode — lighter thumb on dark surfaces */
        .ts-dark ::-webkit-scrollbar-thumb { background: rgba(255,255,255,0.14); }
        .ts-dark ::-webkit-scrollbar-thumb:hover { background: rgba(255,255,255,0.28); }
        .ts-dark * { scrollbar-color: rgba(255,255,255,0.14) transparent; }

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
        .ts-search-clear {
            border: 0; background: transparent; color: #6b7280; cursor: pointer;
            font-size: 1.125rem; line-height: 1; padding: 0.25rem 0.375rem; border-radius: 0.375rem; flex-shrink: 0;
        }
        .ts-search-clear:hover { background: #e5e7eb; color: #111827; }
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
            gap: 0.75rem 1rem;
            overflow-x: auto;
            overflow-y: hidden;
            flex-shrink: 0;
            flex-wrap: wrap;
            /* Bottom-aligned, so labels line up although date inputs are taller. */
            align-items: flex-end;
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
        /* Text fields default to 20 characters wide; ids, tags and status codes are short. */
        .ts-filter-panel .ts-filter-input:where(:not([type="date"])) { width: 7.5rem; min-width: 0; }
        .ts-filter-panel .ts-filter-select { min-width: 6.5rem; }
        /* One height for selects, text and date fields, so labels and controls line up. */
        .ts-filter-panel .ts-filter-input, .ts-filter-panel .ts-filter-select { height: 2.125rem; box-sizing: border-box; }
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
            overflow-x: auto;
            scrollbar-width: thin;
        }
        @media (max-width: 1100px) { .ts-tab { padding: 0.625rem 0.75rem; } }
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
            white-space: nowrap;
            flex-shrink: 0;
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
            /* Two columns of fields, so ten stacked rows do not push the results off screen. */
            .ts-filter-panel { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.5rem 0.75rem; }
            .ts-filter-group { min-width: 0; }
            .ts-filter-panel .ts-filter-group > * { min-width: 0; width: 100%; }
        }

        @media (max-width: 480px) {
            .ts-toolbar { flex-wrap: wrap; gap: 0.35rem; }
            .ts-search-wrap { min-width: 100%; }
            .ts-search-input { min-width: 0; }
            .ts-mode-toggle { flex: 1; min-width: 100%; }
            .ts-toolbar .ts-btn { flex: 1; min-width: 100%; }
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
        /* Two-line origin: method row above, file path below */
        .ts-origin-stack {
            display: flex;
            flex-direction: column;
            gap: .1rem;
            margin-top: .3rem;
            line-height: 1.45;
            cursor: pointer;
            min-width: 0;
        }
        .ts-origin-primary-row {
            display: flex;
            align-items: baseline;
            gap: 0;
            flex-wrap: nowrap;
            overflow: hidden;
            max-width: 100%;
        }
        .ts-origin-class {
            font-size: .82rem;
            font-weight: 600;
            color: #4f46e5;
            font-family: 'SFMono-Regular', Menlo, Monaco, Consolas, monospace;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            letter-spacing: -.01em;
            flex-shrink: 1;
            min-width: 0;
        }
        .ts-origin-at {
            font-size: .78rem;
            color: #94a3b8;
            font-family: 'SFMono-Regular', Menlo, Monaco, Consolas, monospace;
            flex-shrink: 0;
            padding: 0 .05rem;
        }
        .ts-origin-method {
            font-size: .82rem;
            font-weight: 500;
            color: #0891b2;
            font-family: 'SFMono-Regular', Menlo, Monaco, Consolas, monospace;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .ts-origin-lineno {
            font-size: .72rem;
            color: #d97706;
            font-family: 'SFMono-Regular', Menlo, Monaco, Consolas, monospace;
            flex-shrink: 0;
            margin-left: .1rem;
        }
        .ts-origin-secondary {
            font-size: .71rem;
            color: #94a3b8;
            font-family: 'SFMono-Regular', Menlo, Monaco, Consolas, monospace;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            margin-top: .05rem;
        }
        /* Utility classes to replace hardcoded inline colors — keep for compat */
        .ts-origin-primary { display: none; }
        /* Not an inline style: Alpine's :style (nesting indent) would replace it. */
        .ts-tl-content { flex: 1 1 0%; min-width: 0; }
        /* The application's totals on Performance: the existing tile, a little roomier. Its own class: `.ts-perf-summary` is the pill row of a batch. */
        .ts-perf-overview .ts-perf-tile { padding: .8rem .95rem; }
        .ts-perf-overview .ts-perf-tile-value { font-size: 1.45rem; letter-spacing: -.01em; }
        .ts-route-link { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .72rem; color: #4f46e5; background: #eef2ff; border: 1px solid #c7d2fe; border-radius: 6px; padding: .2rem .55rem; cursor: pointer; max-width: 100%; overflow-wrap: anywhere; text-align: left; }
        .ts-route-link:hover { background: #e0e7ff; }
        .ts-dark .ts-route-link { color: #a5b4fc; background: var(--ts-bg-3); border-color: var(--ts-border); }
        .ts-dark .ts-route-link:hover { background: var(--ts-border); }
        /* Duration lane under each timeline entry: how long, from the left edge, on one scale. Not a clock. */
        .ts-wf { position: relative; height: 6px; margin: .4rem 0 .15rem; border-radius: 3px; background: rgba(100, 116, 139, .12); }
        .ts-wf-bar { position: absolute; top: 0; bottom: 0; left: 0; min-width: 2px; border-radius: 3px; background: var(--wf, #6366f1); }
        .ts-wf-bar.span { opacity: .55; }
        .ts-wf-bar.zero { opacity: .45; }
        .ts-wf-bar.failed { background: #dc2626; opacity: 1; }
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
        .ts-sub-text      { font-size: .77rem; color: #6b7280; line-height: 1.5; }
        .ts-origin-stack + .ts-sub-text { margin-top: .25rem; }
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
        .ts-empty-text { color: #6b7280; font-size: 0.875rem; }
        .ts-search-error { display: flex; flex-direction: column; align-items: center; gap: 0.625rem; color: #b91c1c; }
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
        .ts-timeline-item:hover { background: #f8faff; }
        /* Entries that ran inside a span (TelescopeLens::span), indented under it */
        .ts-tl-nested { border-left: 2px solid #ddd6fe; padding-left: 0.6rem; }
        .ts-span-toggle { border: 1px solid #ddd6fe; background: #f5f3ff; color: #6d28d9; border-radius: 999px; padding: 0 0.5rem; font-size: 0.7rem; line-height: 1.25rem; cursor: pointer; }
        .ts-span-toggle:hover { background: #ede9fe; }
        .ts-span-toggle:focus-visible { outline: 2px solid #8b5cf6; outline-offset: 1px; }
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
        .ts-dark .ts-tl-nested { border-left-color: #4c1d95; }
        .ts-dark .ts-span-toggle { background: #2e1065; border-color: #4c1d95; color: #ddd6fe; }
        .ts-dark .ts-span-toggle:hover { background: #3b0764; }
        /* Fix specificity: light-mode hover darkens summary text; override for dark */
        .ts-dark .ts-timeline-item:hover .ts-timeline-summary { color: var(--ts-text); }
        .ts-dark .ts-timeline-root-item { background: rgba(99,102,241,0.1); border-color: rgba(99,102,241,0.3); }
        .ts-dark .ts-timeline-sep { background: var(--ts-border); }
        .ts-dark .ts-timeline-summary { color: var(--ts-text); }
        /* Duration text (was inline #374151 — dark gray, invisible on dark bg) */
        .ts-dark .ts-timeline-dur  { color: var(--ts-text-muted) !important; }
        /* Sub-text utility (was inline #6b7280 / #9ca3af) */
        .ts-dark .ts-sub-text      { color: #cbd5e1 !important; }
        /* Batch-id line in detail panel */
        .ts-dark .ts-batch-id-line { color: #cbd5e1 !important; }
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
        .ts-dark .ts-origin-class   { color: #a5b4fc; }
        .ts-dark .ts-origin-at      { color: #64748b; }
        .ts-dark .ts-origin-method  { color: #2dd4bf; }
        .ts-dark .ts-origin-lineno  { color: #fbbf24; }
        .ts-dark .ts-origin-secondary { color: #94a3b8; }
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
        .ts-dark .ts-ai-pill {
            background: var(--ts-bg-3);
            color: var(--ts-text-muted);
            border-color: var(--ts-border);
        }
        .ts-dark .ts-ai-pill.active {
            background: linear-gradient(135deg, #6366f1, #7c3aed);
            color: #fff;
            border-color: transparent;
            box-shadow: 0 1px 6px rgba(99,102,241,0.55), 0 0 0 1px rgba(99,102,241,0.3);
        }
        .ts-dark .ts-ai-pill:hover:not(.active) { background: var(--ts-border); color: var(--ts-text); }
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
        .ts-dark .ts-empty-text { color: var(--ts-text-muted); }
        .ts-dark .ts-search-error { color: #fca5a5; }
        .ts-dark .ts-search-clear { color: var(--ts-text-muted); }
        .ts-dark .ts-search-clear:hover { background: var(--ts-bg-3); color: var(--ts-text); }
        .ts-dark .ts-loading { color: var(--ts-text-muted); }
        .ts-dark .ts-spinner { border-color: var(--ts-border); border-top-color: var(--ts-accent); }

        /* Timeline order toggle button */
        .ts-timeline-order-btn {
            font-size: .72rem;
            font-weight: 600;
            padding: .15rem .5rem;
            border: 1px solid #c7d2fe;
            border-radius: .375rem;
            background: #eef2ff;
            color: #4f46e5;
            cursor: pointer;
            font-family: inherit;
            transition: background .12s, border-color .12s;
        }
        .ts-timeline-order-btn:hover { background: #e0e7ff; border-color: #a5b4fc; }
        .ts-dark .ts-timeline-order-btn { background: rgba(99,102,241,0.12); color: #a5b4fc; border-color: rgba(99,102,241,0.3); }
        .ts-dark .ts-timeline-order-btn:hover { background: rgba(99,102,241,0.22); border-color: #818cf8; }

        /* Timeline sequence header bar */
        .ts-tl-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: .5rem;
            gap: .5rem;
            padding: .35rem .6rem;
            background: #f8f9fb;
            border-radius: .4rem;
            border: 1px solid #e5e7eb;
        }
        .ts-tl-header-left { display: flex; align-items: center; gap: .4rem; }
        .ts-tl-event-count { font-size: .8rem; font-weight: 600; color: #374151; }
        .ts-tl-truncated { font-size: .71rem; color: #9ca3af; }
        .ts-tl-header-right { display: flex; align-items: center; gap: .45rem; }
        .ts-tl-duration-pill {
            font-size: .72rem;
            font-weight: 600;
            font-family: 'Fira Code', 'Cascadia Code', monospace;
            background: #f3f4f6;
            color: #374151;
            padding: .15rem .5rem;
            border-radius: .375rem;
            border: 1px solid #e5e7eb;
        }
        .ts-tl-duration-pill.warn  { background: #fef3c7; color: #92400e; border-color: #fde68a; }
        .ts-tl-duration-pill.danger { background: #fee2e2; color: #b91c1c; border-color: #fecaca; }
        .ts-dark .ts-tl-header { background: var(--ts-bg-2); border-color: var(--ts-border); }
        .ts-dark .ts-tl-event-count { color: var(--ts-text); }
        .ts-dark .ts-tl-truncated { color: var(--ts-text-dim); }
        .ts-dark .ts-tl-duration-pill { background: var(--ts-bg-3); color: var(--ts-text-muted); border-color: var(--ts-border); }
        .ts-dark .ts-tl-duration-pill.warn   { background: rgba(245,158,11,0.15); color: #fbbf24; border-color: rgba(245,158,11,0.3); }
        .ts-dark .ts-tl-duration-pill.danger { background: rgba(239,68,68,0.15);  color: #f87171; border-color: rgba(239,68,68,0.3); }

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
