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

        // Returns the execution batch_id: for async queued jobs this is content.updated_batch_id,
        // for everything else (sync, requests, commands) it falls back to batch_id column.
        execBatchId() {
            return this.selectedEntry?.content?.updated_batch_id || this.selectedEntry?.batch_id;
        },
        // Returns true when the entry is an async job (has a different execution batch from dispatch).
        isAsyncJob() {
            const u = this.selectedEntry?.content?.updated_batch_id;
            return !!(u && u !== this.selectedEntry?.batch_id);
        },
        // Returns the dispatch batch_id (the batch_id column — where the job entry itself lives).
        dispatchBatchId() {
            return this.selectedEntry?.batch_id;
        },

        // ─── Batch tree (right panel, All-entries view) ───
        loadBatchTree() {
            if (this.detailTab === 'batch-tree' && this.batchTree) return;
            this.detailTab        = 'batch-tree';
            this.batchTreeLoading = true;
            this.batchTree        = null;
            this.openTreeSections = [];

            const batchTreeUrl = `${LENS_PREFIX}/batch-tree?batch_id=${encodeURIComponent(this.execBatchId())}`
                + (this.isAsyncJob() ? `&dispatch_batch_id=${encodeURIComponent(this.dispatchBatchId())}` : '');
            fetch(batchTreeUrl)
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
            this.collapsedSpans  = [];

            const sequenceUrl = `${LENS_PREFIX}/sequence?batch_id=${encodeURIComponent(this.execBatchId())}`
                + (this.isAsyncJob() ? `&dispatch_batch_id=${encodeURIComponent(this.dispatchBatchId())}` : '');
            fetch(sequenceUrl)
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

                    // Execute any pending "go to timeline" jump now that rows are in the DOM.
                    if (this.pendingJumpUuid) {
                        const uuid = this.pendingJumpUuid;
                        this.pendingJumpUuid = null;
                        this.$nextTick(() => this.jumpToTimelineRow(uuid));
                    }

                    // Fetch explain issues in the background (non-blocking)
                    this.timelineIssues = [];
                    const batchIdForExplain = this.execBatchId();
                    if (batchIdForExplain) {
                        fetch(`${LENS_PREFIX}/batches/${encodeURIComponent(batchIdForExplain)}/explain`)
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

            const batchId = this.execBatchId();
            if (!batchId) { this.similarLoading = false; return; }

            fetch(`${LENS_PREFIX}/search/similar?batch_id=${encodeURIComponent(batchId)}&limit=5`)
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

        // ─── Spans: what ran inside each one, and folding it away ───
        /** uuid → the span it ran in, for the timeline on screen. */
        _spanParents() {
            const entries = this.timeline?.entries || [];
            // Cached outside Alpine's state: writing reactive state while rendering re-renders.
            let parents = SPAN_PARENTS.get(entries);
            if (!parents) {
                parents = Object.fromEntries(entries.filter(e => e.span_uuid).map(e => [e.uuid, e.span_uuid]));
                SPAN_PARENTS.set(entries, parents);
            }
            return parents;
        },

        /** Is the entry inside the span, at any depth? */
        _insideSpan(uuid, spanUuid) {
            const parents = this._spanParents();
            for (let at = parents[uuid], hops = 0; at && hops < 64; at = parents[at], hops++) {
                if (at === spanUuid) return true;
            }
            return false;
        },

        spanChildCount(span) {
            return (this.timeline?.entries || []).filter(e => this._insideSpan(e.uuid, span.uuid)).length;
        },

        toggleSpan(uuid) {
            this.collapsedSpans = this.collapsedSpans.includes(uuid)
                ? this.collapsedSpans.filter(u => u !== uuid)
                : [...this.collapsedSpans, uuid];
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
            const shown  = this.collapsedSpans.length
                ? children.filter(e => !this.collapsedSpans.some(span => this._insideSpan(e.uuid, span)))
                : children;
            const sorted = this.timelineOrder === 'desc' ? this._newestFirst(shown) : [...shown];
            return root ? [root, ...sorted] : sorted;
        },

        /** Newest first, a span still above what ran inside it: whole top-level blocks are reversed. */
        _newestFirst(entries) {
            const blocks = [];
            for (const e of entries) {
                if (e.depth > 0 && blocks.length) blocks[blocks.length - 1].push(e);
                else blocks.push([e]);
            }
            return blocks.reverse().flat();
        },

        // ─── Waterfall helpers ─────────────────────────────
        /**
         * Where each entry's bar sits. Telescope stores times to the second, so a fast request has
         * no real start offsets: bars are laid out from the order entries were recorded and their
         * durations, a span holding what ran inside it. Close in shape, not exact to the millisecond.
         */
        wfLayout() {
            const t = this.timeline;
            if (!t) return { map: {}, total: 0 };
            // Cached outside the component's reactive state: writing to it while rendering would re-render forever.
            const cache = (window.__lensWaterfall ||= new WeakMap()), raw = window.Alpine?.raw ? window.Alpine.raw(t) : t;
            if (cache.has(raw)) return cache.get(raw);

            const map = {}, open = [];
            let cursor = 0;
            const close = (span) => {
                cursor = Math.max(cursor, span.start + span.dur);
                map[span.uuid].dur = Math.max(span.dur, cursor - span.start);
            };

            for (const e of t.entries || []) {
                if (e.uuid === t.primary_uuid) continue;
                const depth = e.depth || 0;
                while (open.length && open[open.length - 1].depth >= depth) close(open.pop());

                const dur = Math.max(0, Number(e.duration_own_ms) || 0);
                map[e.uuid] = { start: cursor, dur };
                if (e.type === 'span') open.push({ uuid: e.uuid, depth, start: cursor, dur });
                else cursor += dur;
            }
            while (open.length) close(open.pop());

            const layout = { map, total: Math.max(cursor, Number(t.duration_ms) || 0, 0.01) };
            cache.set(raw, layout);
            return layout;
        },

        waterfallPos(item) {
            const { map, total } = this.wfLayout();
            const at = map[item.uuid] || { start: 0, dur: 0 };
            const left = Math.min(99.4, at.start / total * 100);
            // A hairline minimum, so an event that took no time is still seen.
            return { left: Number(left.toFixed(2)), width: Number(Math.max(0.6, Math.min(100 - left, at.dur / total * 100)).toFixed(2)) };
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
                // Same key the server counts duplicates by: Telescope's query hash (SQL without bindings).
                const key = (e.content && e.content.hash) || e.family_hash || ((e.content && (e.content.sql || e.content.query)) || e.uuid);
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

        // Navigate from performance tab to the matching timeline row.
        // Handles both the "already loaded" and "needs fetch" cases.
        goToTimelineEntry(uuid) {
            if (!uuid) return;
            this.detailTab = 'timeline';
            if (this.timeline) {
                // Data already in memory — switch tab and scroll after render.
                this.$nextTick(() => this.jumpToTimelineRow(uuid));
            } else {
                // Data not yet loaded — store the target and let _fetchTimeline fire the jump.
                this.pendingJumpUuid = uuid;
                this._fetchTimeline();
            }
        },

        loadAiExplain() {
            if (this.aiExplainLoading) return;
            const batchId = this.timeline?.batch_id;
            if (!batchId) return;
            this.aiExplainLoading = true;
            this.aiExplain = null;
            const url = `${LENS_PREFIX}/batches/${encodeURIComponent(batchId)}/ai-explain`;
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
                .replace(/`([^`]+)`/g, '<code class="ts-md-code">$1</code>')
                .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        },
