        /* ═══ Report pages: Overview, Releases, Jobs, Outbound HTTP, Queries, Alerts ═══════════════
           One page shape for all of them: a head (title, period, when it was loaded), a summary bar
           whose figures sort the table under it, a dense table whose rows open in place, and a
           "how this is measured" note folded away. Tokens come from the shared --ts-* variables. */

        /* Shared fixes the Jobs critique found on the tables these pages reuse. */
        .ts-perf-sort { min-height: 24px; display: inline-flex; align-items: center; border-radius: 4px; }
        .ts-perf-sort:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: 2px; }
        .ts-perf-sort.active { color: var(--ts-accent-strong, #4f46e5); }
        .ts-perf-sort.active.asc::after { content: ' ↑'; }
        .ts-perf-row:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: -2px; }
        .ts-perf-tile-label { font-size: 11px; color: #4b5563; }
        .ts-perf-tile-sub { font-size: 12px; color: var(--ts-text-muted, #64748b); }
        .ts-view-btn { color: #4b5563; }
        .ts-view-count, .ts-version-pill { font-size: 11px; }
        .ts-dark { --ts-accent-strong: #a5b4fc; }

        /* Header: one tab per page, scrolling sideways when the window is narrow. */
        .ts-view-switch { overflow-x: auto; scrollbar-width: none; max-width: 100%; }
        .ts-view-switch::-webkit-scrollbar { display: none; }
        .ts-view-btn { flex-shrink: 0; }
        .ts-view-btn:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: 1px; }
        @media (max-width: 1500px) { .ts-brand-subtitle { display: none; } }

        /* ─── Page head ─────────────────────────────────────── */
        .ts-pg { display: flex; flex-direction: column; min-height: 0; flex: 1; }
        .ts-pg-head { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 16px; padding: 14px 20px;
            background: var(--ts-bg-2, #f8fafc); border-bottom: 1px solid var(--ts-border, #e2e8f0); }
        .ts-pg-title { display: flex; flex-direction: column; gap: 2px; margin-right: auto; min-width: 0; }
        .ts-pg-title h2 { margin: 0; font-size: 15px; font-weight: 650; color: var(--ts-text, #0f172a); letter-spacing: -0.01em; }
        .ts-pg-title p { margin: 0; font-size: 12.5px; color: var(--ts-text-muted, #64748b); }
        .ts-pg-tools { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .ts-pg-updated { font-size: 12px; color: var(--ts-text-muted, #64748b); font-variant-numeric: tabular-nums; }
        .ts-pg-refresh { display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 10px; font: inherit; font-size: 12.5px; font-weight: 600;
            color: var(--ts-text, #0f172a); background: var(--ts-bg, #fff); border: 1px solid var(--ts-border, #e2e8f0); border-radius: 6px; cursor: pointer; }
        .ts-pg-refresh:hover { border-color: var(--ts-border-2, #cbd5e1); }
        .ts-pg-refresh:disabled { cursor: progress; opacity: .7; }
        .ts-pg-refresh:focus-visible, .ts-seg-btn:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: 1px; }
        .ts-pg-refresh svg { transition: transform .6s cubic-bezier(.16, 1, .3, 1); }
        .ts-pg-refresh.busy svg { animation: ts-pg-spin .9s linear infinite; }
        @keyframes ts-pg-spin { to { transform: rotate(360deg); } }
        .ts-pg-body { padding: 16px 20px 40px; overflow: auto; flex: 1; min-height: 0; display: flex; flex-direction: column; gap: 16px; }
        .ts-pg-body code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }

        /* ─── States: loading, error, recording off, empty ──── */
        .ts-pg-note { font-size: 13px; line-height: 1.5; color: var(--ts-text, #0f172a); background: var(--ts-bg-2, #f8fafc);
            border: 1px solid var(--ts-border, #e2e8f0); border-radius: 8px; padding: 10px 14px; max-width: 72ch; }
        .ts-pg-note.error { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; max-width: none; background: #fef2f2; border-color: #fecaca; color: #991b1b; }
        .ts-pg-note.error button { font: inherit; font-size: 12.5px; font-weight: 600; color: #991b1b; background: #fff; border: 1px solid #fca5a5; border-radius: 6px; padding: 3px 10px; cursor: pointer; }
        .ts-pg-empty { font-size: 13px; color: var(--ts-text-muted, #64748b); padding: 4px 0; }
        .ts-skel { display: flex; flex-direction: column; gap: 10px; padding: 4px 0; }
        .ts-skel span { display: block; height: 14px; border-radius: 4px; background: var(--ts-border, #e2e8f0); animation: ts-skel 1.4s ease-in-out infinite; }
        .ts-skel span:nth-child(2) { width: 86%; } .ts-skel span:nth-child(3) { width: 72%; } .ts-skel span:nth-child(4) { width: 80%; }
        @keyframes ts-skel { 50% { opacity: .45; } }
        @media (prefers-reduced-motion: reduce) { .ts-skel span, .ts-pg-refresh.busy svg { animation: none; } }

        /* ─── Summary bar: each figure sorts the table by it ─── */
        .ts-pg-summary { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); border: 1px solid var(--ts-border, #e2e8f0);
            border-radius: 8px; background: var(--ts-bg, #fff); overflow: hidden; }
        .ts-pg-stat { all: unset; box-sizing: border-box; display: flex; flex-direction: column; gap: 2px; padding: 10px 14px; cursor: pointer;
            border-right: 1px solid var(--ts-border, #e2e8f0); position: relative; }
        .ts-pg-stat:last-child { border-right: 0; }
        .ts-pg-stat:hover { background: var(--ts-bg-2, #f8fafc); }
        .ts-pg-stat:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: -2px; }
        .ts-pg-stat[aria-pressed="true"] { box-shadow: inset 0 -2px 0 var(--ts-accent-strong, #4f46e5); }
        .ts-pg-stat-label { font-size: 12px; font-weight: 600; color: #4b5563; }
        .ts-pg-stat-value { font-size: 20px; font-weight: 650; color: var(--ts-text, #0f172a); font-variant-numeric: tabular-nums; letter-spacing: -0.01em; line-height: 1.25; }
        .ts-pg-stat-value.danger { color: #b91c1c; }
        .ts-pg-stat-value.warn { color: #b45309; }
        .ts-pg-stat-sub { font-size: 12px; color: var(--ts-text-muted, #64748b); }

        /* ─── Tables ────────────────────────────────────────── */
        .ts-pg-table th.ts-pg-group { text-align: center; font-size: 11px; border-bottom: 1px solid var(--ts-border, #e2e8f0); padding-bottom: 4px; }
        .ts-pg-table th.ts-pg-group + th.ts-pg-group, .ts-pg-table .ts-pg-sep { border-left: 1px solid var(--ts-border, #e2e8f0); }
        .ts-pg-table tbody.open > tr.ts-perf-row td { background: var(--ts-selected, #eef2ff); }
        .ts-pg-table tr.ts-perf-row { cursor: pointer; }
        .ts-pg-table tr.ts-perf-row:hover td { background: var(--ts-hover, #f8fafc); }
        .ts-pg-rowbtn { all: unset; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; max-width: 100%; }
        .ts-pg-rowbtn:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: 3px; border-radius: 3px; }
        .ts-pg-chev { flex: none; color: var(--ts-text-muted, #64748b); transition: transform .18s cubic-bezier(.16, 1, .3, 1); }
        tbody.open .ts-pg-chev { transform: rotate(90deg); }
        .ts-pg-name { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12.5px; color: var(--ts-text, #0f172a); overflow: hidden; text-overflow: ellipsis; }
        .ts-pg-meta { font-size: 12px; color: var(--ts-text-muted, #64748b); }
        .ts-pg-cellsub { display: block; font-size: 11.5px; color: var(--ts-text-muted, #64748b); }
        .ts-pg-sql { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; white-space: normal; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical;
            overflow: hidden; max-width: 64ch; text-align: left; overflow-wrap: anywhere; color: var(--ts-text, #0f172a); }
        .ts-pg-detail > td { background: var(--ts-bg-2, #f8fafc); padding: 12px 16px 16px 36px !important; text-align: left; white-space: normal; }
        .ts-pg-detail .ts-perf-table-wrap { background: var(--ts-bg, #fff); }
        .ts-pg-detail-head { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 14px; margin-bottom: 8px; font-size: 12.5px; color: var(--ts-text-muted, #64748b); }
        .ts-pg-detail-head strong { color: var(--ts-text, #0f172a); font-weight: 600; }
        .ts-pg-toggle { display: inline-flex; align-items: center; gap: 6px; font-size: 12.5px; color: var(--ts-text, #0f172a); cursor: pointer; }
        .ts-pg-err { color: var(--ts-text, #0f172a); max-width: 52ch; overflow: hidden; text-overflow: ellipsis; }
        .ts-pg-dim { color: var(--ts-text-muted, #64748b); }
        @media (max-width: 760px) {
            .ts-pg-head, .ts-pg-body { padding-left: 12px; padding-right: 12px; }
            .ts-pg-summary { grid-template-columns: repeat(2, 1fr); }
            .ts-pg-stat { border-bottom: 1px solid var(--ts-border, #e2e8f0); }
            .ts-pg-stat-value { font-size: 17px; }
            .ts-col-wide, .ts-pg-grouprow .ts-pg-group { display: none; }
            .ts-pg-detail > td { padding-left: 12px !important; }
        }

        /* ─── Small pieces ──────────────────────────────────── */
        .ts-ichip { all: unset; display: inline-flex; align-items: center; gap: 4px; font-size: 11.5px; font-weight: 600; line-height: 1; padding: 4px 7px; border-radius: 999px;
            cursor: pointer; white-space: nowrap; background: #eef2ff; color: #3730a3; }
        .ts-ichip:hover { background: #e0e7ff; }
        .ts-ichip:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: 1px; }
        .ts-ichip.danger { background: #fee2e2; color: #991b1b; }
        .ts-ichip.warn { background: #fef3c7; color: #92400e; }
        .ts-ichip.muted { background: #f1f5f9; color: #475569; }
        .ts-outcome { display: inline-block; font-size: 11.5px; font-weight: 600; padding: 2px 7px; border-radius: 4px; }
        .ts-outcome.processed { background: #dcfce7; color: #166534; }
        .ts-outcome.failed { background: #fee2e2; color: #991b1b; }
        .ts-outcome.released, .ts-outcome.timed_out { background: #fef3c7; color: #92400e; }
        .ts-outcome.running { background: #f1f5f9; color: #475569; }
        .ts-legend { font-size: 12.5px; color: var(--ts-text-muted, #64748b); max-width: 80ch; }
        .ts-legend summary { cursor: pointer; font-weight: 600; color: var(--ts-text, #0f172a); width: fit-content; }
        .ts-legend summary:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: 2px; border-radius: 3px; }
        .ts-legend dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 14px; margin: 8px 0 0; }
        .ts-legend dt { font-weight: 600; color: var(--ts-text, #0f172a); }
        .ts-legend dd { margin: 0; }
        .ts-link { all: unset; cursor: pointer; color: var(--ts-accent-strong, #4f46e5); font-weight: 600; font-size: 12.5px; }
        .ts-link:hover { text-decoration: underline; text-underline-offset: 2px; }
        .ts-link:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: 2px; border-radius: 3px; }
        .ts-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

        /* ─── Overview: one sentence, then only what needs attention ── */
        .ts-ov { max-width: 1080px; width: 100%; }
        .ts-ov-status { display: flex; align-items: baseline; gap: 12px; flex-wrap: wrap; margin: 4px 0 2px; }
        .ts-ov-status h3 { margin: 0; font-size: 22px; font-weight: 650; letter-spacing: -0.015em; color: var(--ts-text, #0f172a); }
        .ts-ov-status.quiet h3 { color: #166534; }
        .ts-ov-status p { margin: 0; font-size: 13px; color: var(--ts-text-muted, #64748b); }
        .ts-attn { display: flex; flex-direction: column; border: 1px solid var(--ts-border, #e2e8f0); border-radius: 8px; background: var(--ts-bg, #fff); overflow: hidden; }
        .ts-attn-group + .ts-attn-group { border-top: 1px solid var(--ts-border, #e2e8f0); }
        .ts-attn-head { display: flex; align-items: center; gap: 10px; padding: 10px 14px 6px; }
        .ts-attn-head h4 { margin: 0; font-size: 13px; font-weight: 650; color: var(--ts-text, #0f172a); }
        .ts-attn-count { font-size: 12px; font-weight: 650; font-variant-numeric: tabular-nums; padding: 1px 7px; border-radius: 999px; background: #fee2e2; color: #991b1b; }
        .ts-attn-group.warn .ts-attn-count { background: #fef3c7; color: #92400e; }
        .ts-attn-head .ts-link { margin-left: auto; }
        .ts-attn-row { all: unset; box-sizing: border-box; display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 2px 16px; align-items: baseline;
            padding: 7px 14px; cursor: pointer; width: 100%; }
        .ts-attn-row:last-child { padding-bottom: 12px; }
        .ts-attn-row:hover { background: var(--ts-bg-2, #f8fafc); }
        .ts-attn-row:focus-visible { outline: 2px solid var(--ts-accent-strong, #4f46e5); outline-offset: -2px; }
        .ts-attn-main { font-size: 13px; color: var(--ts-text, #0f172a); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ts-attn-main b { font-weight: 600; }
        .ts-attn-fig { font-size: 12.5px; font-weight: 600; font-variant-numeric: tabular-nums; color: var(--ts-text, #0f172a); white-space: nowrap; text-align: right; }
        .ts-attn-fig.danger { color: #b91c1c; }
        .ts-attn-sub { grid-column: 1 / -1; font-size: 12px; color: var(--ts-text-muted, #64748b); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ts-ov-release { display: flex; flex-wrap: wrap; align-items: baseline; gap: 6px 18px; padding: 12px 14px; border: 1px solid var(--ts-border, #e2e8f0); border-radius: 8px; background: var(--ts-bg, #fff); font-size: 13px; }
        .ts-ov-release strong { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px; }
        .ts-ov-health { display: flex; flex-wrap: wrap; gap: 6px 22px; font-size: 12.5px; color: var(--ts-text-muted, #64748b); font-variant-numeric: tabular-nums; }
        .ts-ov-health b { color: var(--ts-text, #0f172a); font-weight: 600; }
        .ts-ov-section-title { margin: 6px 0 -6px; font-size: 12px; font-weight: 650; color: #4b5563; }

        /* ─── Explore: where a drill-down came from, and the way back ── */
        .ts-xctx { display: flex; align-items: center; flex-wrap: wrap; gap: 6px 12px; padding: 8px 12px; font-size: 12.5px;
            background: #eef2ff; border-bottom: 1px solid #c7d2fe; color: #312e81; }
        .ts-xctx strong { font-weight: 650; }
        .ts-xctx .ts-link { color: #3730a3; }
        .ts-xctx-actions { display: flex; gap: 14px; margin-left: auto; }

        /* ─── Dark ──────────────────────────────────────────── */
        .ts-dark .ts-view-btn { color: var(--ts-text-muted); }
        .ts-dark .ts-perf-tile-label, .ts-dark .ts-pg-stat-label, .ts-dark .ts-ov-section-title { color: var(--ts-text-muted); }
        .ts-dark .ts-pg-note.error { background: rgba(239,68,68,.12); border-color: rgba(239,68,68,.35); color: #fca5a5; }
        .ts-dark .ts-pg-note.error button { background: transparent; color: #fca5a5; border-color: rgba(239,68,68,.45); }
        .ts-dark .ts-pg-stat-value.danger, .ts-dark .ts-attn-fig.danger { color: #fca5a5; }
        .ts-dark .ts-pg-stat-value.warn { color: #fcd34d; }
        .ts-dark .ts-ichip { background: rgba(99,102,241,.22); color: #c7d2fe; }
        .ts-dark .ts-ichip.danger, .ts-dark .ts-outcome.failed, .ts-dark .ts-attn-count { background: rgba(239,68,68,.2); color: #fca5a5; }
        .ts-dark .ts-ichip.warn, .ts-dark .ts-outcome.released, .ts-dark .ts-outcome.timed_out, .ts-dark .ts-attn-group.warn .ts-attn-count { background: rgba(245,158,11,.18); color: #fcd34d; }
        .ts-dark .ts-ichip.muted, .ts-dark .ts-outcome.running { background: var(--ts-bg-3); color: var(--ts-text-muted); }
        .ts-dark .ts-outcome.processed { background: rgba(34,197,94,.15); color: #86efac; }
        .ts-dark .ts-ov-status.quiet h3 { color: #86efac; }
        .ts-dark .ts-xctx { background: rgba(99,102,241,.14); border-color: rgba(129,140,248,.35); color: #c7d2fe; }
        .ts-dark .ts-xctx .ts-link { color: #c7d2fe; }
        .ts-dark .ts-pg-table tbody.open > tr.ts-perf-row td { background: var(--ts-selected); }
