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
        .ts-issue-detail-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-start; gap: 0.75rem 1rem; }
        .ts-issue-detail-head > :first-child { flex: 1 1 24rem; }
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
        .ts-issue-actions { display: flex; flex-wrap: wrap; gap: 0.4rem; }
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
            .ts-spark, .ts-issue-legend { display: none; }
        }
        @media (max-width: 768px) {
            .ts-issues-toolbar { flex-wrap: wrap; }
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

        /* ─── Filters, bulk actions ───────────────────────────── */
        .ts-issue-filters { display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center; padding: 0 1rem 0.6rem; }
        .ts-issue-filters .ts-filter-input { width: auto; min-width: 8rem; }
        .ts-issue-chip { display: inline-flex; align-items: center; gap: 0.3rem; font-size: 0.75rem; padding: 0.2rem 0.5rem; border-radius: 999px; background: #e0e7ff; color: #3730a3; font-family: ui-monospace, monospace; }
        .ts-issue-chip button { border: 0; background: none; color: inherit; cursor: pointer; font-size: 0.9rem; line-height: 1; }
        .ts-issue-count-head { display: inline-flex; align-items: center; }
        .ts-issue-row-wrap { display: flex; align-items: stretch; }
        .ts-issue-row-wrap > .ts-issue-row { flex: 1; min-width: 0; }
        .ts-issue-check { display: flex; align-items: center; padding: 0 0.15rem 0 0.6rem; cursor: pointer; }
        .ts-results-header .ts-issue-check { padding-left: 0; padding-right: 0.4rem; }
        .ts-issue-bulk { display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center; padding: 0.45rem 0.8rem; background: #eef2ff; border-bottom: 1px solid #c7d2fe; font-size: 0.8rem; position: sticky; top: 0; z-index: 2; }
        .ts-issue-bulk > span { font-weight: 600; margin-right: 0.3rem; }
        .ts-btn-danger { background: #dc2626; color: #fff; border-color: #dc2626; }
        .ts-btn-danger:hover { background: #b91c1c; }
        .ts-issue-badge.warn { background: #fef3c7; color: #92400e; }
        .ts-issue-assignee { color: #4f46e5; }

        /* ─── Detail: ownership, snooze ───────────────────────── */
        .ts-issue-owner { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; }
        .ts-issue-owner-field { display: flex; align-items: center; gap: 0.4rem; font-size: 0.78rem; color: #6b7280; }
        .ts-issue-owner-field .ts-filter-input { width: 14rem; }
        .ts-issue-owner-gap { flex: 1; }
        .ts-issue-snooze { border: 1px solid #e5e7eb; border-radius: 0.5rem; padding: 0.6rem 0.75rem; display: grid; gap: 0.45rem; background: #f8f9fb; }
        .ts-issue-snooze-row { display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center; font-size: 0.8rem; }
        .ts-issue-snooze-row > span { min-width: 3.5rem; color: #6b7280; }
        .ts-issue-num { width: 8rem; }

        /* ─── Detail: chain, tags, breadcrumbs, context ───────── */
        .ts-issue-chain { border-left: 3px solid #fca5a5; padding: 0.3rem 0 0.3rem 0.7rem; margin-bottom: 0.45rem; font-size: 0.82rem; display: grid; gap: 0.15rem; }
        .ts-issue-tags { display: grid; grid-template-columns: repeat(auto-fill, minmax(13rem, 1fr)); gap: 0.75rem; }
        .ts-issue-tag-key { font-size: 0.72rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.03em; color: #6b7280; margin-bottom: 0.25rem; }
        .ts-issue-tag-row { position: relative; display: flex; justify-content: space-between; gap: 0.5rem; width: 100%; border: 0; background: none; padding: 0.2rem 0.35rem; font-size: 0.78rem; cursor: pointer; border-radius: 0.3rem; text-align: left; color: inherit; }
        .ts-issue-tag-row:hover { background: rgba(99, 102, 241, 0.08); }
        .ts-issue-tag-bar { position: absolute; left: 0; top: 0; bottom: 0; background: rgba(99, 102, 241, 0.14); border-radius: 0.3rem; }
        .ts-issue-tag-value, .ts-issue-tag-share { position: relative; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ts-issue-tag-share { color: #6b7280; flex-shrink: 0; }
        .ts-issue-crumbs { border: 1px solid #e5e7eb; border-radius: 0.5rem; max-height: 22rem; overflow: auto; }
        .ts-issue-crumb { display: grid; grid-template-columns: 3.6rem 1fr auto auto; gap: 0.6rem; align-items: baseline; padding: 0.35rem 0.6rem; font-size: 0.76rem; border-top: 1px solid #f1f2f4; }
        .ts-issue-crumb:first-child { border-top: 0; }
        .ts-issue-crumb:last-child { background: #fef2f2; }
        .ts-issue-crumb-type { font-size: 0.66rem; font-weight: 600; text-transform: uppercase; color: #6b7280; }
        .ts-issue-crumb-type.query { color: #b45309; }
        .ts-issue-crumb-type.http  { color: #0369a1; }
        .ts-issue-crumb-type.log   { color: #4b5563; }
        .ts-issue-crumb-type.job   { color: #0f766e; }
        .ts-issue-crumb-type.app   { color: #4f46e5; }
        .ts-issue-crumb-msg { font-family: ui-monospace, monospace; word-break: break-word; }
        .ts-issue-crumb-meta, .ts-issue-crumb-time { color: #6b7280; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .ts-issue-context { font-size: 0.75rem; background: #f8f9fb; border: 1px solid #e5e7eb; border-radius: 0.5rem; padding: 0.6rem 0.75rem; overflow: auto; max-height: 16rem; margin: 0; }
        .ts-issue-test { max-height: 28rem; white-space: pre; tab-size: 4; }
        .ts-stack-location a { color: inherit; text-decoration: none; }
        .ts-stack-location a:hover { text-decoration: underline; }

        /* ─── Detail: activity, merge ─────────────────────────── */
        .ts-issue-comment-box { display: flex; gap: 0.5rem; align-items: flex-start; margin-bottom: 0.6rem; }
        .ts-issue-comment-box .ts-filter-input { flex: 1; min-width: 0; resize: vertical; font: inherit; font-size: 0.82rem; }
        .ts-issue-activity { padding: 0.4rem 0; border-top: 1px solid #f1f2f4; font-size: 0.8rem; }
        .ts-issue-activity-head { display: flex; flex-wrap: wrap; gap: 0.35rem; align-items: baseline; }
        .ts-issue-activity.comment .ts-issue-activity-body { margin-top: 0.3rem; padding: 0.45rem 0.6rem; background: #f8f9fb; border: 1px solid #e5e7eb; border-radius: 0.45rem; white-space: pre-wrap; }
        .ts-issue-merged { display: flex; justify-content: space-between; gap: 0.5rem; align-items: center; font-size: 0.8rem; padding: 0.3rem 0; border-top: 1px solid #f1f2f4; }

        .ts-dark .ts-issue-chip { background: rgba(129, 140, 248, 0.18); color: #c7d2fe; }
        .ts-dark .ts-issue-bulk { background: rgba(99, 102, 241, 0.14); border-color: var(--ts-border); }
        .ts-dark .ts-issue-badge.warn { background: rgba(245, 158, 11, 0.18); color: #fcd34d; }
        .ts-dark .ts-issue-assignee { color: #a5b4fc; }
        .ts-dark .ts-issue-snooze, .ts-dark .ts-issue-context, .ts-dark .ts-issue-activity.comment .ts-issue-activity-body { background: var(--ts-bg); border-color: var(--ts-border); }
        .ts-dark .ts-issue-context { color: var(--ts-text); }
        .ts-dark .ts-issue-crumbs { border-color: var(--ts-border); }
        .ts-dark .ts-issue-crumb, .ts-dark .ts-issue-activity, .ts-dark .ts-issue-merged { border-top-color: var(--ts-border); }
        .ts-dark .ts-issue-crumb:last-child { background: rgba(239, 68, 68, 0.12); }
        .ts-dark .ts-issue-crumb-type.query { color: #fbbf24; }
        .ts-dark .ts-issue-crumb-type.http  { color: #7dd3fc; }
        .ts-dark .ts-issue-crumb-type.log   { color: #cbd5e1; }
        .ts-dark .ts-issue-crumb-type.job   { color: #5eead4; }
        .ts-dark .ts-issue-crumb-type.app   { color: #a5b4fc; }
        .ts-dark .ts-issue-chain { border-left-color: #f87171; }

        /* ─── Layout fixes ────────────────────────────────────── */
        .ts-issue-detail .ts-kv-key { padding-right: 1.25rem; width: 1%; }
        /* A real table here: the shared grid rule made its tbody one unbreakable grid item. */
        .ts-issue-detail table.ts-kv-table { display: table; width: 100%; }
        .ts-issue-detail .ts-kv-val { overflow-wrap: anywhere; }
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

        /* ─── Performance view ─────────────────────────────── */
        .ts-perf-title { display: flex; flex-direction: column; gap: 2px; margin-right: auto; }
        .ts-perf-sub { font-size: 12px; color: var(--ts-text-muted, #64748b); font-weight: 400; }
        .ts-perf-body { padding: 16px 20px 40px; overflow: auto; flex: 1; min-height: 0; }
        .ts-perf-body code { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; color: var(--ts-text, #0f172a); background: none; padding: 0; }
        .ts-perf-empty { color: var(--ts-text-muted, #64748b); font-size: 13px; padding: 12px 0; }
        .ts-perf-h { font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; margin: 28px 0 8px; color: var(--ts-text, #0f172a); }
        /* Requests of the selected route */
        .ts-perf-reqs { margin: 16px 0 20px; }
        .ts-perf-reqs-head { display: flex; align-items: center; flex-wrap: wrap; gap: 8px 12px; margin-bottom: 8px; }
        .ts-perf-reqs-title { margin: 0; font-size: 13px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--ts-text, #0f172a); }
        .ts-perf-req-uri { max-width: 28rem; overflow: hidden; text-overflow: ellipsis; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
        .ts-perf-reqs .ts-perf-row:focus-visible { outline: 2px solid #6366f1; outline-offset: -2px; }
        .ts-stale { opacity: 0.6; transition: opacity 0.15s; }
        .ts-perf-table-wrap { border: 1px solid var(--ts-border, #e2e8f0); border-radius: 8px; overflow-x: auto; background: var(--ts-bg, #fff); }
        .ts-perf-table { width: 100%; border-collapse: collapse; font-size: 13px; font-variant-numeric: tabular-nums; color: var(--ts-text, #0f172a); }
        .ts-perf-table th, .ts-perf-table td { padding: 8px 12px; text-align: right; border-bottom: 1px solid var(--ts-border, #e2e8f0); white-space: nowrap; }
        .ts-perf-table tbody tr:last-child td { border-bottom: 0; }
        .ts-perf-table th { font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; color: var(--ts-text-muted, #64748b); background: var(--ts-bg-2, #f8fafc); }
        .ts-perf-table .left { text-align: left; }
        .ts-perf-sort { all: unset; cursor: pointer; }
        .ts-perf-sort.active { color: var(--ts-accent, #6366f1); }
        .ts-perf-sort.active::after { content: ' ↓'; }
        .ts-perf-method { display: inline-block; min-width: 44px; font-size: 11px; font-weight: 600; color: var(--ts-text-muted, #64748b); }
        .ts-perf-route { all: unset; cursor: pointer; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; color: var(--ts-text, #0f172a); }
        .ts-perf-route:hover { color: var(--ts-accent, #6366f1); text-decoration: underline; }
        .ts-perf-bad { color: #b91c1c; font-weight: 600; }
        .ts-perf-barcell { width: 18%; min-width: 100px; }
        .ts-perf-bar { display: block; height: 6px; border-radius: 0 4px 4px 0; background: var(--ts-accent, #6366f1); }
        .ts-perf-err { max-width: 360px; overflow: hidden; text-overflow: ellipsis; color: var(--ts-text-muted, #64748b); }
        .ts-perf-foot { font-size: 12px; color: var(--ts-text-muted, #64748b); padding: 8px 12px; margin: 0; border-top: 1px solid var(--ts-border, #e2e8f0); white-space: normal; }
        .ts-issue-badge.ok { background: #dcfce7; color: #166534; }
        .ts-dark .ts-perf-bad { color: #fca5a5; }
        .ts-dark .ts-issue-badge.ok { background: rgba(34, 197, 94, .15); color: #86efac; }

        /* ─── Filter bar: one row of menus ─────────────────── */
        .ts-fbar { display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 12px 16px; background: var(--ts-bg-2, #f8fafc); border-bottom: 1px solid var(--ts-border, #e2e8f0); }
        .ts-fmenu { position: relative; }
        .ts-fsort { margin-left: auto; }
        .ts-fpill { display: inline-flex; align-items: center; gap: 6px; height: 30px; padding: 0 10px; font-size: 13px; color: var(--ts-text, #0f172a);
            background: var(--ts-bg, #fff); border: 1px solid var(--ts-border, #e2e8f0); border-radius: 999px; cursor: pointer; }
        .ts-fpill:hover { border-color: var(--ts-border-2, #cbd5e1); }
        .ts-fpill-label { color: var(--ts-text-muted, #64748b); }
        .ts-fpill-value { font-weight: 600; }
        .ts-fpill.active { border-color: var(--ts-accent, #6366f1); background: var(--ts-accent-bg, #eef2ff); }
        .ts-fpill.active .ts-fpill-label { color: var(--ts-accent, #6366f1); }
        .ts-fpill svg { color: var(--ts-text-muted, #64748b); }
        .ts-fmenu-list { position: absolute; z-index: 40; top: calc(100% + 4px); left: 0; min-width: 210px; max-height: 320px; overflow: auto; padding: 4px;
            background: var(--ts-bg, #fff); border: 1px solid var(--ts-border, #e2e8f0); border-radius: 10px; box-shadow: 0 10px 30px rgba(15, 23, 42, .12); }
        .ts-fmenu-right { left: auto; right: 0; }
        .ts-fmenu-item { display: flex; align-items: center; gap: 8px; width: 100%; padding: 7px 10px; border: 0; border-radius: 6px; background: none;
            font-size: 13px; color: var(--ts-text, #0f172a); text-align: left; cursor: pointer; }
        .ts-fmenu-item:hover { background: var(--ts-hover, #f1f5f9); }
        .ts-fmenu-item.on { background: var(--ts-accent-bg, #eef2ff); color: var(--ts-accent, #4f46e5); font-weight: 600; }
        .ts-fmenu-count { margin-left: auto; font-size: 12px; color: var(--ts-text-muted, #64748b); font-variant-numeric: tabular-nums; font-weight: 400; }
        .ts-fmenu-empty { padding: 8px 10px; font-size: 12px; color: var(--ts-text-muted, #64748b); }
        .ts-fmenu-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; background: #94a3b8; }
        .lvl-fatal, .lvl-emergency { background: #b91c1c !important; }
        .lvl-alert, .lvl-critical { background: #ea580c !important; }
        .lvl-error { background: #e11d48 !important; }
        .lvl-warning { background: #d97706 !important; }
        .ts-fclear { border: 0; background: none; color: var(--ts-accent, #6366f1); font-size: 13px; cursor: pointer; padding: 0 6px; }
        .ts-fclear:hover { text-decoration: underline; }

        /* ─── Overview, before an issue is picked ──────────── */
        .ts-overview { padding: 20px 24px 32px; display: flex; flex-direction: column; gap: 14px; }
        .ts-overview-title { margin: 6px 0 0; font-size: 12px; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; color: var(--ts-text-muted, #64748b); }
        .ts-overview-stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; }
        .ts-ostat { display: flex; flex-direction: column; gap: 2px; padding: 12px 14px; border: 1px solid var(--ts-border, #e2e8f0); border-radius: 10px; background: var(--ts-bg, #fff); }
        .ts-ostat-n { font-size: 24px; font-weight: 600; color: var(--ts-text, #0f172a); font-variant-numeric: tabular-nums; }
        .ts-ostat-l { font-size: 12px; color: var(--ts-text-muted, #64748b); }
        .ts-ostat.warn .ts-ostat-n { color: #c2410c; }
        .ts-overview-levels { display: flex; flex-direction: column; gap: 6px; }
        .ts-levelbar { display: flex; gap: 2px; height: 10px; border-radius: 5px; overflow: hidden; }
        .ts-levelbar-seg { display: block; min-width: 6px; }
        .ts-levelbar-legend { display: flex; flex-wrap: wrap; gap: 12px; }
        .ts-levelbar-key { display: inline-flex; align-items: center; gap: 6px; border: 0; background: none; padding: 0; font-size: 12px; color: var(--ts-text, #0f172a); cursor: pointer; }
        .ts-levelbar-key:hover { text-decoration: underline; }
        .ts-levelbar-seg.dim { opacity: 0.25; }
        .ts-levelbar-key.active { font-weight: 600; text-decoration: underline; text-underline-offset: 3px; }
        .ts-loud { display: flex; align-items: center; gap: 10px; width: 100%; padding: 10px 12px; text-align: left; cursor: pointer;
            border: 1px solid var(--ts-border, #e2e8f0); border-radius: 10px; background: var(--ts-bg, #fff); }
        .ts-loud:hover { border-color: var(--ts-accent, #6366f1); }
        .ts-loud-main { display: flex; flex-direction: column; gap: 2px; min-width: 0; flex: 1; }
        .ts-loud-class { font-weight: 600; font-size: 13px; color: var(--ts-text, #0f172a); }
        .ts-loud-msg { font-size: 13px; color: var(--ts-text, #0f172a); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ts-loud-where { font-size: 12px; color: var(--ts-text-muted, #64748b); }
        .ts-loud-n { font-size: 16px; font-weight: 600; font-variant-numeric: tabular-nums; color: var(--ts-text, #0f172a); }
        .ts-overview-empty, .ts-overview-hint { font-size: 13px; color: var(--ts-text-muted, #64748b); margin: 0; }
        .ts-overview-hint kbd { font-family: ui-monospace, monospace; font-size: 11px; padding: 1px 5px; border: 1px solid var(--ts-border, #e2e8f0); border-radius: 4px; }
        .ts-dark .ts-fmenu-list { box-shadow: 0 10px 30px rgba(0, 0, 0, .45); }
        .ts-dark .ts-ostat.warn .ts-ostat-n { color: #fdba74; }

        /* ─── Performance charts ───────────────────────────── */
        .ts-chart-scope { display: flex; flex-wrap: wrap; align-items: baseline; gap: 8px; font-size: 13px; color: var(--ts-text, #0f172a); margin-bottom: 10px; }
        .ts-chart-grid2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-bottom: 20px; }
        @media (max-width: 1000px) { .ts-chart-grid2 { grid-template-columns: 1fr; } }
        .ts-chart-card { border: 1px solid var(--ts-border, #e2e8f0); border-radius: 12px; background: var(--ts-bg, #fff); padding: 14px 16px 10px; min-width: 0; }
        .ts-chart-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 10px; }
        .ts-chart-title { margin: 0; font-size: 13px; font-weight: 600; color: var(--ts-text, #0f172a); }
        .ts-chart-headline { font-size: 12px; color: var(--ts-text-muted, #64748b); margin-top: 2px; font-variant-numeric: tabular-nums; }
        .ts-chart-legend { display: flex; gap: 12px; font-size: 12px; color: var(--ts-text-muted, #64748b); white-space: nowrap; }
        .ts-key { display: inline-flex; align-items: center; gap: 5px; }
        .ts-key-sq { display: inline-block; width: 9px; height: 9px; border-radius: 2px; background: var(--ts-chart-1, #6366f1); }
        .ts-key-sq.err { background: var(--ts-chart-err, #dc2626); }
        .ts-key-line { display: inline-block; width: 14px; height: 0; border-top: 2px solid var(--ts-chart-1, #6366f1); }
        .ts-key-line.dash { border-top-style: dashed; border-color: var(--ts-chart-2, #64748b); }
        .ts-chart { position: relative; height: 140px; margin-left: 44px; }
        .ts-chart-svg { display: block; width: 100%; height: 100%; overflow: visible; }
        .ts-chart-grid { stroke: var(--ts-border, #e2e8f0); stroke-width: 1; stroke-dasharray: 2 3; }
        .ts-chart-base { stroke: var(--ts-border-2, #cbd5e1); stroke-width: 1; }
        .ts-chart-bar { fill: var(--ts-chart-1, #6366f1); }
        .ts-chart-bar.err { fill: var(--ts-chart-err, #dc2626); }
        .ts-chart-line { fill: none; stroke: var(--ts-chart-1, #6366f1); stroke-width: 2; stroke-linejoin: round; stroke-linecap: round; }
        .ts-chart-line.dash { stroke: var(--ts-chart-2, #64748b); stroke-dasharray: 5 4; stroke-width: 1.6; }
        .ts-chart-cross { stroke: var(--ts-text-muted, #64748b); stroke-width: 1; stroke-dasharray: 3 3; }
        .ts-chart-ylab { position: absolute; left: -44px; width: 40px; text-align: right; font-size: 11px; color: var(--ts-text-muted, #64748b); font-variant-numeric: tabular-nums; }
        .ts-chart-ylab.top { top: -6px; }
        .ts-chart-hits { position: absolute; inset: 0; display: flex; }
        .ts-chart-hits span { flex: 1 1 0; }
        .ts-chart-x { position: relative; height: 18px; margin: 4px 0 0 44px; font-size: 11px; color: var(--ts-text-muted, #64748b); }
        .ts-chart-x span { position: absolute; transform: translateX(-50%); white-space: nowrap; }
        .ts-chart-x span:first-of-type { transform: none; }
        .ts-chart-x span:last-of-type { transform: translateX(-100%); }
        @media (max-width: 640px) { .ts-chart-x span:nth-of-type(2), .ts-chart-x span:nth-of-type(4) { display: none; } }
        .ts-chart-tip { position: absolute; top: 4px; transform: translateX(12px); z-index: 5; pointer-events: none; min-width: 170px; padding: 8px 10px; border-radius: 8px;
            background: var(--ts-bg, #fff); border: 1px solid var(--ts-border, #e2e8f0); box-shadow: 0 8px 24px rgba(15, 23, 42, .14); font-size: 12px; color: var(--ts-text, #0f172a); }
        .ts-chart-tip.flip { transform: translateX(calc(-100% - 12px)); }
        .ts-chart-tip-time { color: var(--ts-text-muted, #64748b); margin-bottom: 4px; }
        .ts-chart-tip-row { display: flex; align-items: center; gap: 6px; line-height: 1.6; }
        .ts-chart-tip-row b { margin-left: auto; padding-left: 12px; font-weight: 600; font-variant-numeric: tabular-nums; }
        .ts-chart-tip-row.muted { color: var(--ts-text-muted, #64748b); padding-left: 20px; }
        .ts-perf-overview { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-bottom: 16px; }
        .ts-perf-tile-route { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .ts-perf-table td, .ts-perf-table th { font-variant-numeric: tabular-nums; }
        .ts-perf-row { cursor: pointer; }
        .ts-perf-row:hover td { background: var(--ts-hover, #f8fafc); }
        .ts-perf-row.selected td { background: var(--ts-selected, #eef2ff); }
        .ts-perf-row.selected td:first-child { box-shadow: inset 3px 0 0 var(--ts-accent, #6366f1); }
        .ts-perf-route { cursor: inherit !important; text-decoration: none !important; color: var(--ts-text, #0f172a) !important; }
        .ts-perf-issues { border: 0; background: none; padding: 0 0 0 8px; font-size: 11px; color: var(--ts-text-muted, #64748b); cursor: pointer; opacity: 0; }
        .ts-perf-row:hover .ts-perf-issues, .ts-perf-issues:focus-visible { opacity: 1; }
        .ts-perf-issues:hover { color: var(--ts-accent, #6366f1); text-decoration: underline; }
        .ts-runs { display: flex; align-items: flex-end; gap: 2px; height: 22px; min-width: 120px; }
        .ts-run { display: block; width: 4px; border-radius: 2px 2px 0 0; background: #16a34a; }
        /* Failed runs are striped as well as red, so they read without colour. */
        .ts-run.failed { background: repeating-linear-gradient(135deg, var(--ts-chart-err, #dc2626) 0 2px, transparent 2px 3px); box-shadow: inset 0 0 0 1px var(--ts-chart-err, #dc2626); }
        .ts-dark { --ts-chart-1: #818cf8; --ts-chart-2: #94a3b8; --ts-chart-err: #f87171; }
        .ts-dark .ts-run { background: #4ade80; }
        .ts-dark .ts-run.failed { background: repeating-linear-gradient(135deg, #f87171 0 2px, transparent 2px 3px); box-shadow: inset 0 0 0 1px #f87171; }
        .ts-dark .ts-chart-tip { box-shadow: 0 8px 24px rgba(0, 0, 0, .5); }
