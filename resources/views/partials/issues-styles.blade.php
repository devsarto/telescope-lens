        /* ═══ Views (Explore / Issues) ═══════════════════════════ */
        .ts-view { display: flex; flex-direction: column; flex: 1; min-height: 0; overflow: hidden; }

        .ts-view-switch {
            display: inline-flex;
            gap: 2px;
            padding: 3px;
            border-radius: 0.6rem;
            background: #f1f3f7;
            border: 1px solid #e5e7eb;
        }
        .ts-view-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.4rem;
            border: 0;
            background: transparent;
            border-radius: 0.45rem;
            padding: 0.35rem 0.8rem;
            font-size: 0.82rem;
            font-weight: 600;
            color: #6b7280;
            cursor: pointer;
        }
        .ts-view-btn:hover { color: #111827; }
        .ts-view-btn.active { background: #fff; color: #111827; box-shadow: 0 1px 2px rgba(0,0,0,0.08); }
        .ts-view-count {
            min-width: 1.25rem;
            padding: 0.05rem 0.35rem;
            border-radius: 999px;
            background: #fee2e2;
            color: #b91c1c;
            font-size: 0.68rem;
            font-weight: 700;
            text-align: center;
        }
        .ts-view-count.zero { background: #e5e7eb; color: #6b7280; }

        /* ─── Segmented control ───────────────────────────────── */
        .ts-seg { display: inline-flex; border: 1px solid #e0e3e8; border-radius: 0.5rem; overflow: hidden; flex-shrink: 0; }
        .ts-seg-btn {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            border: 0;
            border-left: 1px solid #e0e3e8;
            background: #fff;
            padding: 0.45rem 0.7rem;
            font-size: 0.8rem;
            font-weight: 500;
            color: #4b5563;
            cursor: pointer;
            white-space: nowrap;
        }
        .ts-seg-btn:first-child { border-left: 0; }
        .ts-seg-btn:hover { background: #f8f9fb; }
        .ts-seg-btn.active { background: #eef2ff; color: #4338ca; font-weight: 600; }
        .ts-seg-count { font-size: 0.7rem; color: #9ca3af; font-variant-numeric: tabular-nums; }
        .ts-seg-btn.active .ts-seg-count { color: #6366f1; }
        .ts-seg-sm .ts-seg-btn { padding: 0.2rem 0.5rem; font-size: 0.72rem; }
        .ts-issue-sort { width: auto; flex-shrink: 0; }

        /* ─── Issue list rows ─────────────────────────────────── */
        .ts-issue-legend { font-size: 0.7rem; color: #9ca3af; }
        .ts-issue-row { align-items: center; gap: 1rem; }
        .ts-issue-main { flex: 1; min-width: 0; }
        .ts-issue-head { display: flex; align-items: center; gap: 0.4rem; flex-wrap: wrap; }
        .ts-issue-class { font-size: 0.92rem; font-weight: 600; color: #111827; overflow-wrap: anywhere; }
        .ts-issue-message {
            margin-top: 0.15rem;
            font-size: 0.82rem;
            color: #374151;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .ts-issue-meta {
            margin-top: 0.2rem;
            display: flex;
            gap: 0.35rem;
            font-size: 0.74rem;
            color: #6b7280;
            overflow: hidden;
            white-space: nowrap;
        }
        .ts-issue-meta > span { overflow: hidden; text-overflow: ellipsis; }
        .ts-issue-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.92em; }
        .ts-issue-badge {
            font-size: 0.62rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 0.1rem 0.4rem;
            border-radius: 0.25rem;
            white-space: nowrap;
        }
        .ts-issue-badge.accent { background: #e0e7ff; color: #3730a3; }
        .ts-issue-badge.danger { background: #fee2e2; color: #b91c1c; }
        .ts-issue-badge.ok     { background: #dcfce7; color: #166534; }
        .ts-issue-badge.muted  { background: #f3f4f6; color: #4b5563; }

        .ts-issue-side { display: flex; align-items: center; gap: 0.9rem; flex-shrink: 0; }
        .ts-issue-numbers { display: flex; flex-direction: column; align-items: flex-end; min-width: 3.4rem; }
        .ts-issue-count { font-size: 0.95rem; font-weight: 700; color: #111827; font-variant-numeric: tabular-nums; }
        .ts-issue-users { font-size: 0.7rem; color: #6b7280; white-space: nowrap; }
        .ts-issue-side .ts-acc-time { min-width: 3.6rem; text-align: right; }

        /* Sparkline: 24 hourly bars in a quiet tone, the current hour in the accent. */
        .ts-spark { display: flex; align-items: flex-end; gap: 1px; width: 96px; height: 24px; border-bottom: 1px solid #e5e7eb; }
        .ts-spark-bar { flex: 1; background: #c7cbd4; border-radius: 1px 1px 0 0; min-width: 2px; }
        .ts-spark-bar.now { background: #6366f1; }

        /* ─── Issue detail ────────────────────────────────────── */
        .ts-issue-detail { padding: 1.1rem 1.25rem 2rem; display: flex; flex-direction: column; gap: 1.1rem; }
        .ts-issue-detail-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; }
        .ts-issue-title { margin: 0.4rem 0 0; font-size: 1.1rem; font-weight: 600; color: #111827; overflow-wrap: anywhere; line-height: 1.3; }
        .ts-issue-detail-message { margin: 0.3rem 0 0; font-size: 0.88rem; color: #374151; white-space: pre-wrap; word-break: break-word; max-height: 9rem; overflow-y: auto; }
        .ts-issue-id { font-size: 0.72rem; color: #9ca3af; }
        .ts-issue-status {
            font-size: 0.65rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 0.15rem 0.5rem;
            border-radius: 999px;
            background: #fee2e2;
            color: #b91c1c;
        }
        .ts-issue-status.resolved { background: #dcfce7; color: #166534; }
        .ts-issue-status.ignored  { background: #f3f4f6; color: #4b5563; }
        .ts-issue-actions { display: flex; gap: 0.4rem; flex-shrink: 0; }
        .ts-issue-actions .ts-btn { padding: 0.4rem 0.8rem; font-size: 0.8rem; }
        .ts-issue-actions .ts-btn:disabled { opacity: 0.55; cursor: progress; }

        .ts-issue-tiles { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 0.6rem; }
        .ts-issue-tile { border: 1px solid #e5e7eb; border-radius: 0.5rem; padding: 0.6rem 0.75rem; background: #fafbfc; min-width: 0; }
        .ts-issue-tile-label { font-size: 0.68rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: #6b7280; }
        .ts-issue-tile-value { margin-top: 0.15rem; font-size: 1.3rem; font-weight: 700; color: #111827; font-variant-numeric: tabular-nums; }
        .ts-issue-tile-value.small { font-size: 1rem; }
        .ts-issue-tile-sub { margin-top: 0.15rem; font-size: 0.72rem; color: #6b7280; overflow: hidden; text-overflow: ellipsis; }

        .ts-issue-note { font-size: 0.8rem; color: #374151; background: #f8f9fb; border: 1px solid #e5e7eb; border-radius: 0.45rem; padding: 0.5rem 0.7rem; }
        .ts-issue-note.danger { background: #fef2f2; border-color: #fecaca; color: #991b1b; }

        .ts-issue-section-head { display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; margin-bottom: 0.5rem; }
        .ts-issue-analysis { font-size: 0.86rem; line-height: 1.5; color: #1f2937; }

        /* ─── Occurrences chart ───────────────────────────────── */
        .ts-ichart { position: relative; }
        .ts-ichart-max { font-size: 0.7rem; color: #6b7280; margin-bottom: 0.25rem; }
        .ts-ichart-plot {
            display: flex;
            align-items: stretch;
            gap: 2px;
            height: 110px;
            border-bottom: 1px solid #d1d5db;
        }
        /* The whole column is the hover / focus target, not just the bar. */
        .ts-ichart-col { position: relative; flex: 1; display: flex; align-items: flex-end; justify-content: center; outline: none; cursor: default; }
        .ts-ichart-bar { width: 100%; max-width: 24px; background: #6366f1; border-radius: 4px 4px 0 0; }
        .ts-ichart-col:hover, .ts-ichart-col:focus-visible { background: rgba(99,102,241,0.08); }
        .ts-ichart-col:hover .ts-ichart-bar, .ts-ichart-col:focus-visible .ts-ichart-bar { background: #4338ca; }
        .ts-ichart-col:hover::after, .ts-ichart-col:focus-visible::after {
            content: attr(data-tip);
            position: absolute;
            bottom: calc(100% + 4px);
            left: 50%;
            transform: translateX(-50%);
            background: #111827;
            color: #fff;
            font-size: 0.72rem;
            font-weight: 600;
            padding: 0.2rem 0.45rem;
            border-radius: 0.3rem;
            white-space: nowrap;
            pointer-events: none;
            z-index: 5;
        }
        .ts-ichart-col.tip-left::after  { left: 0; transform: none; }
        .ts-ichart-col.tip-right::after { left: auto; right: 0; transform: none; }
        .ts-ichart-axis { display: flex; justify-content: space-between; margin-top: 0.3rem; font-size: 0.7rem; color: #6b7280; }

        /* ─── Code at the throw site ──────────────────────────── */
        .ts-issue-code {
            border: 1px solid #e5e7eb;
            border-radius: 0.45rem;
            background: #fafbfc;
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 0.76rem;
            line-height: 1.55;
            overflow-x: auto;
            padding: 0.35rem 0;
        }
        .ts-issue-code-line { display: flex; white-space: pre; padding-right: 0.75rem; }
        .ts-issue-code-line.hit { background: #fee2e2; box-shadow: inset 3px 0 0 #dc2626; }
        .ts-issue-code-n { flex-shrink: 0; width: 3.2rem; padding-right: 0.75rem; text-align: right; color: #9ca3af; user-select: none; }
        .ts-issue-code-src { color: #1f2937; }

        /* Inline code in AI notes (Explore and Issues) */
        .ts-md-code { background: #f3f4f6; padding: 0 0.25rem; border-radius: 0.2rem; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.85em; }
        .ts-dark .ts-md-code { background: rgba(255, 255, 255, 0.1); color: inherit; }

        .ts-issue-code-file { margin-left: 0.5rem; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.72rem; font-weight: 400; text-transform: none; letter-spacing: 0; color: #6b7280; }
        .ts-dark .ts-issue-code-file { color: var(--ts-text-muted); }

        /* ─── Recent occurrences ──────────────────────────────── */
        .ts-issue-events { border: 1px solid #e5e7eb; border-radius: 0.45rem; }
        .ts-issue-event { display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; padding: 0.5rem 0.7rem; border-top: 1px solid #f0f1f4; }
        .ts-issue-event:first-child { border-top: 0; }
        .ts-issue-event-top { display: flex; gap: 0.6rem; flex-wrap: wrap; font-size: 0.76rem; color: #374151; }
        .ts-issue-event-msg { font-size: 0.74rem; color: #6b7280; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ts-issue-pruned { font-size: 0.7rem; color: #9ca3af; flex-shrink: 0; }

        @media (max-width: 1100px) {
            .ts-issue-tiles { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .ts-spark { display: none; }
        }
        @media (max-width: 768px) {
            .ts-issues-toolbar { flex-wrap: wrap; }
            .ts-issue-detail-head { flex-direction: column; }
            .ts-issue-side .ts-acc-time { display: none; }
        }

        /* ─── Dark mode ───────────────────────────────────────── */
        .ts-dark .ts-view-switch { background: var(--ts-bg); border-color: var(--ts-border); }
        .ts-dark .ts-view-btn { color: var(--ts-text-muted); }
        .ts-dark .ts-view-btn:hover { color: var(--ts-text); }
        .ts-dark .ts-view-btn.active { background: var(--ts-bg-3); color: var(--ts-text); box-shadow: none; }
        .ts-dark .ts-view-count { background: rgba(239,68,68,0.2); color: #fca5a5; }
        .ts-dark .ts-view-count.zero { background: var(--ts-bg-3); color: var(--ts-text-muted); }
        .ts-dark .ts-seg, .ts-dark .ts-seg-btn { border-color: var(--ts-border); }
        .ts-dark .ts-seg-btn { background: var(--ts-bg); color: var(--ts-text-muted); }
        .ts-dark .ts-seg-btn:hover { background: var(--ts-bg-3); }
        .ts-dark .ts-seg-btn.active { background: var(--ts-accent-bg); color: #c7d2fe; }
        .ts-dark .ts-seg-count { color: var(--ts-text-dim); }
        .ts-dark .ts-seg-btn.active .ts-seg-count { color: var(--ts-accent); }
        .ts-dark .ts-issue-class, .ts-dark .ts-issue-count, .ts-dark .ts-issue-title, .ts-dark .ts-issue-tile-value { color: var(--ts-text); }
        .ts-dark .ts-issue-message, .ts-dark .ts-issue-detail-message, .ts-dark .ts-issue-analysis, .ts-dark .ts-issue-event-top { color: #cbd5e1; }
        .ts-dark .ts-issue-meta, .ts-dark .ts-issue-users, .ts-dark .ts-issue-tile-label, .ts-dark .ts-issue-tile-sub,
        .ts-dark .ts-issue-event-msg, .ts-dark .ts-ichart-max, .ts-dark .ts-ichart-axis, .ts-dark .ts-issue-legend { color: var(--ts-text-muted); }
        .ts-dark .ts-issue-id, .ts-dark .ts-issue-pruned, .ts-dark .ts-issue-code-n { color: var(--ts-text-dim); }
        .ts-dark .ts-issue-badge.accent { background: rgba(99,102,241,0.22); color: #c7d2fe; }
        .ts-dark .ts-issue-badge.danger, .ts-dark .ts-issue-status { background: rgba(239,68,68,0.2); color: #fca5a5; }
        .ts-dark .ts-issue-badge.ok, .ts-dark .ts-issue-status.resolved { background: rgba(34,197,94,0.18); color: #86efac; }
        .ts-dark .ts-issue-badge.muted, .ts-dark .ts-issue-status.ignored { background: var(--ts-bg-3); color: var(--ts-text-muted); }
        .ts-dark .ts-spark { border-bottom-color: var(--ts-border); }
        .ts-dark .ts-spark-bar { background: #56627a; }
        .ts-dark .ts-spark-bar.now { background: var(--ts-accent); }
        .ts-dark .ts-issue-tile, .ts-dark .ts-issue-note, .ts-dark .ts-issue-code { background: var(--ts-bg-2); border-color: var(--ts-border); }
        .ts-dark .ts-issue-note { color: #cbd5e1; }
        .ts-dark .ts-issue-note.danger { background: rgba(239,68,68,0.12); border-color: rgba(239,68,68,0.35); color: #fca5a5; }
        .ts-dark .ts-ichart-plot { border-bottom-color: var(--ts-border-2); }
        .ts-dark .ts-ichart-bar { background: var(--ts-accent); }
        .ts-dark .ts-ichart-col:hover, .ts-dark .ts-ichart-col:focus-visible { background: rgba(129,140,248,0.12); }
        .ts-dark .ts-ichart-col:hover .ts-ichart-bar, .ts-dark .ts-ichart-col:focus-visible .ts-ichart-bar { background: #a5b4fc; }
        .ts-dark .ts-ichart-col:hover::after, .ts-dark .ts-ichart-col:focus-visible::after { background: #f1f5f9; color: #0f172a; }
        .ts-dark .ts-issue-code-src { color: var(--ts-text); }
        .ts-dark .ts-issue-code-line.hit { background: rgba(239,68,68,0.16); box-shadow: inset 3px 0 0 #f87171; }
        .ts-dark .ts-issue-events { border-color: var(--ts-border); }
        .ts-dark .ts-issue-event { border-top-color: var(--ts-border); }

        /* ─── Layout fixes ────────────────────────────────────── */
        .ts-issue-detail .ts-kv-key { padding-right: 1.25rem; width: 1%; }
        .ts-issues-toolbar .ts-search-wrap { min-width: 12rem; }
        @media (max-width: 1100px) {
            .ts-issues-toolbar { flex-wrap: wrap; }
            .ts-issues-toolbar .ts-search-wrap { flex: 1 1 100%; }
        }
        /* Keep the page inside the viewport at tablet widths (wide toolbars used to stretch it). */
        html { min-width: 0 !important; }   /* the bundled Telescope stylesheet sets a 1140px minimum */
        .ts-page { max-width: 100vw; }
        .ts-page-body, .ts-main, .ts-view, .ts-panels { min-width: 0; }
        @media (max-width: 1024px) {
            .ts-app-header-inner { flex-wrap: wrap; }
            .ts-toolbar { flex-wrap: wrap; }
        }
