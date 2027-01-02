// Somebody whose session has ended is sent to the login, and comes back to the same place.
const answerOf = window.fetch.bind(window);
window.fetch = async (...request) => {
    const answer = await answerOf(...request);
    if (answer.status === 401) location.reload();
    return answer;
};

const LENS_PREFIX     = '/api';
const AI_AVAILABLE    = false;
const ISSUES_ENABLED  = true;
const LENS_USER       = document.querySelector('meta[name="lens-user"]').content;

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
    span:           '#8b5cf6',
};

// Timeline entries → the span each ran in (see _spanParents in detail methods).
const SPAN_PARENTS = new WeakMap();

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
/**
 * The bar of each timeline entry: its own measured duration against one common scale, drawn from
 * the left edge. Telescope stores times to the second, so there are no real start offsets to draw;
 * the bars say how long each entry took, in the order entries are listed, and nothing about when.
 * No positions are inferred and no durations are added up.
 *
 * `state` tells a duration that was not measured ("missing": nothing is drawn) from one that was
 * measured as zero ("zero": a hairline). Plain JavaScript on purpose: tests load this file as it is.
 *
 * @param {Array<{uuid: string, duration_own_ms: ?number}>} entries
 * @param {?string} primaryUuid  The request, command or job itself: its time is the scale, not a bar.
 * @param {?number} measuredMs   The primary entry's measured duration; null when it was not measured.
 * @returns {Record<string, {state: 'missing'|'zero'|'timed', width: number}>}
 */
function lensTimelineBars(entries, primaryUuid, measuredMs) {
    const list = (entries || []).filter((e) => e.uuid !== primaryUuid);
    const own  = (e) => (e.duration_own_ms === null || e.duration_own_ms === undefined || Number.isNaN(Number(e.duration_own_ms)) ? null : Math.max(0, Number(e.duration_own_ms)));

    // The measured request time when there is one; otherwise the longest entry, so the longest bar fills the lane.
    let scale = Number(measuredMs) > 0 ? Number(measuredMs) : 0;
    for (const e of list) scale = Math.max(scale, own(e) ?? 0);

    const bars = {};
    for (const e of list) {
        const ms = own(e);
        if (ms === null) bars[e.uuid] = { state: 'missing', width: 0 };
        else if (ms === 0 || scale === 0) bars[e.uuid] = { state: 'zero', width: 0.6 };
        else bars[e.uuid] = { state: 'timed', width: Number(Math.min(100, Math.max(0.6, ms / scale * 100)).toFixed(2)) };
    }

    return bars;
}


document.addEventListener('alpine:init', () => {
    Alpine.data('telescopeLensPage', () => ({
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
        searchError:  '',
        searchToken:  0,
        _typesToken:  0,
        types:        [],
        typesCut:     false,  // counted only as far as the server looked
        lookedUntil:  null,   // nothing was found back to this time; older ones were not looked at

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
            family_hash:    '',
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
        collapsedSpans:      [],
        pendingJumpUuid:     null,
        pendingTimeline:     null,   // { uuid or entry, token }: open its timeline when that search lands (Performance → request, Jobs → run)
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
        resizeRef:        'detailPanel',
        startX:           0,
        startWidth:       0,

        // ─── Init ──────────────────────────────────────────
        init() {
            this.darkMode = localStorage.getItem('ts-dark-mode') === '1';
            this._restoreFromUrl();
            this._restoreExploreContext(window.history.state);
            this.search();   // loads the type counts too
            if (this.view === 'issues') this.loadIssues(); else this.loadIssueCounts();
            if (this.view !== 'issues') this.loadView(this.view);
            if (this.issuesEnabled) this.loadBadges();
            this.startIssuePolling();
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
                    const input = this.view === 'issues' ? this.$refs.issueSearchInput : this.$refs.searchInput;
                    input && input.focus();
                }
                // On a report page: j / k move between rows, Enter opens one, Esc closes what is open.
                if (this.reportViews.includes(this.view)) {
                    if (isInput || e.metaKey || e.ctrlKey || e.altKey) { if (e.key === 'Escape' && isInput) e.target.blur(); return; }
                    if (e.key === 'Escape') this.closePageRow(this.view);
                    if (e.key === 'j' || e.key === 'k') { e.preventDefault(); this.moveRowFocus(e.key === 'j' ? 1 : -1); }
                    return;
                }
                // Escape — close detail / blur search
                if (e.key === 'Escape') {
                    if (isInput) { e.target.blur(); return; }
                    if (this.view === 'issues') { this.closeIssue(); return; }
                    this.selectedEntry = null;
                }
                // j / k in the Issues view — next / previous issue
                if (this.view === 'issues') {
                    if ((e.key === 'j' || e.key === 'k') && !isInput && !e.metaKey && !e.ctrlKey) {
                        e.preventDefault();
                        const idx  = this.issues.findIndex(i => i.id === this.selectedIssue?.id);
                        const next = this.issues[idx + (e.key === 'j' ? 1 : -1)];
                        if (next) this.selectIssue(next.id);
                    }
                    return;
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
            window.addEventListener('popstate', (e) => {
                this._restoreFromUrl();
                this._restoreExploreContext(e.state);
                this.search();
                if (this.view === 'issues') this.loadIssues(); else this.loadView(this.view);
            });
        },

        // ─── Dark mode ─────────────────────────────────────
        toggleDark() {
            this.darkMode = !this.darkMode;
            localStorage.setItem('ts-dark-mode', this.darkMode ? '1' : '0');
        },

        // ─── Resize methods ────────────────────────────────
        startResize(e, ref = 'detailPanel') {
            e.preventDefault();
            this.isResizing = true;
            this.resizeRef  = ref;
            this.startX = e.clientX;
            const panel = this.$refs[ref];
            this.startWidth = panel ? panel.offsetWidth : Math.round(window.innerWidth * 0.4);
            document.body.style.userSelect = 'none';
            document.body.style.cursor = 'col-resize';
        },

        onResize(e) {
            if (!this.isResizing) return;
            e.preventDefault();
            const delta = e.clientX - this.startX;
            const panel = this.$refs[this.resizeRef];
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

            // Counted under the filters every type shares, so "exception (12)" is what the list will hold.
            const params = new URLSearchParams();
            for (const key of ['time_range', 'date_from', 'date_to', 'user_id', 'tag']) {
                if (this.filters[key]) params.set(key, this.filters[key]);
            }
            const token = ++this._typesToken;

            fetch(`${LENS_PREFIX}/types?${params}`)
                .then(r => r.json())
                .then(d => {
                    if (token !== this._typesToken) return;
                    this.typesCut = !!d.cut;
                    const fromDb = d.types || [];
                    // The selected type stays in the menu at 0, or the select would show "All"
                    // while the list is still filtered by it.
                    if (this.filters.type && !fromDb.some(t => t.type === this.filters.type)) {
                        fromDb.push({ type: this.filters.type, count: 0 });
                    }
                    const dbMap  = Object.fromEntries(fromDb.map(t => [t.type, t.count]));

                    // Known types in priority order, then any unknown custom types appended
                    const ordered = ORDER.filter(t => t in dbMap).map(t => ({ type: t, count: dbMap[t] }));
                    const custom  = fromDb.filter(t => !ORDER.includes(t.type));

                    this.types = [...ordered, ...custom];
                });
        },

        // ─── Type filter change ────────────────────────────
        onTypeChange() {
            this.dropUnmatchableFilters();
            this.search();
        },

        /** A filter the selected type cannot match would silently empty the list, from a hidden field. */
        dropUnmatchableFilters() {
            for (const name of ['status', 'method', 'log_level']) {
                if (!this.filterApplies(name)) this.filters[name] = '';
            }
        },

        /** Whether a type-specific filter can match the selected type (any type: yes). */
        filterApplies(name) {
            const types = {
                status:    ['request', 'client_request', 'job'],
                method:    ['request', 'client_request'],
                log_level: ['log'],
            }[name];
            return !types || !this.filters.type || types.includes(this.filters.type);
        },

        // A relative range and From/To would contradict each other; the server reads only the range.
        onRangeChange() {
            if (this.filters.time_range) this.filters.date_from = this.filters.date_to = '';
            this.search();
        },

        onDateChange() {
            if (this.filters.date_from || this.filters.date_to) this.filters.time_range = '';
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
                family_hash:    'family_hash',
            };
            for (const [k, param] of Object.entries(filterMap)) {
                if (this.filters[k]) params.set(param, this.filters[k]);
            }

            if (beforeSequence) params.set('before_sequence', beforeSequence);
            return params;
        },

        search() {
            // Only the latest search may fill the list: an older, slower response is dropped.
            const token = ++this.searchToken;
            this._checkExploreContext();
            this.loadTypes();
            this.loading       = true;
            this.loadingMore   = false;
            this.searchError   = '';
            this.hasMore       = false;
            this.lastSequence  = null;
            this.entries       = [];
            this.selectedEntry = null;
            this.batchTree     = null;
            this.timeline      = null;
            this._pushUrl();

            this._fetchEntries(this._buildParams())
                .then(d => {
                    if (token !== this.searchToken) return;
                    this.entries    = d.entries || [];
                    this.resultType = d.type || '';
                    this.loading    = false;
                    this._updatePagination(d);
                    this._openPendingTimeline(token);
                })
                .catch(message => {
                    if (token !== this.searchToken) return;
                    this.loading     = false;
                    this.searchError = message;
                    if (this.pendingTimeline?.token === token) this.pendingTimeline = null;
                });
        },

        /**
         * Coming from a request on the Performance tab: select it and show its timeline —
         * only for the search that was made for it, and only when that request is listed.
         */
        _openPendingTimeline(token) {
            const pending = this.pendingTimeline;
            if (!pending || pending.token !== token) return;
            this.pendingTimeline = null;
            // A job's run is given whole: its batch lists the run's entries, not the job's own.
            const entry = pending.entry || this.entries.find(e => e.uuid === pending.uuid);
            if (!entry) return;
            this.selectEntry(entry);
            this.loadTimeline();
        },

        loadMore() {
            if (this.loadingMore || !this.lastSequence) return;
            const token = this.searchToken;
            this.loadingMore = true;

            this._fetchEntries(this._buildParams(this.lastSequence))
                .then(d => {
                    if (token !== this.searchToken) return;
                    const seen   = new Set(this.entries.map(e => e.uuid));
                    this.entries = [...this.entries, ...(d.entries || []).filter(e => !seen.has(e.uuid))];
                    this.loadingMore = false;
                    this._updatePagination(d);
                })
                .catch(() => {
                    if (token !== this.searchToken) return;
                    this.loadingMore = false;
                });
        },

        /** GET the list endpoint; rejects with a sentence the results panel can show. */
        _fetchEntries(params) {
            const endpoint = (this.semanticMode && this.query) ? '/search' : '/entries';
            return fetch(`${LENS_PREFIX}${endpoint}?${params}`, { headers: { Accept: 'application/json' } })
                .catch(() => Promise.reject('Could not reach the server. Check your connection and try again.'))
                .then(r => {
                    if (r.ok) return r.json();
                    return Promise.reject(r.status === 429
                        ? 'Too many searches in a short time. Wait a moment, then try again.'
                        : `The search failed (HTTP ${r.status}). The application log has the details.`);
                });
        },

        /** Whether a query or any filter narrows the list (the page size does not). */
        hasActiveSearch() {
            return !!this.query || Object.entries(this.filters).some(([k, v]) => k !== 'limit' && v);
        },

        resultsSummary() {
            const n = this.entries.length;
            return `${n} ${n === 1 ? 'result' : 'results'}${this.hasMore ? ', more below' : ''}`;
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
            // Nothing found as far as the server looked: it says where to go on.
            if (responseData?.cursor) this.lastSequence = responseData.cursor;
            this.lookedUntil = this.entries.length ? null : (responseData?.looked_until || null);
            if (!this.lastSequence) this.hasMore = false;
        },

        _resetAccordion() {},

        // ─── URL state sync ────────────────────────────────
        /** Writes the page's state to the URL; `push` makes it a step Back returns from. */
        _pushUrl(push = false) {
            const params = new URLSearchParams();
            if (this.reportViews.includes(this.view)) {
                params.set('view', this.view);
                const hours = this.pageHours[this.view];
                if (hours && hours !== this.pageDefaultHours[this.view]) params.set('hours', hours);
                const sort = this.pageSort[this.view];
                if (sort && (sort[0] !== this.pageDefaultSort[this.view] || sort[1] !== 'desc')) params.set('sort', sort[0] + (sort[1] === 'asc' ? ':asc' : ''));
                if (this.view === 'jobs' && this.jobsSelected) {
                    params.set('job', this.jobsSelected.name);
                    if (this.jobsSelected.connection) params.set('connection', this.jobsSelected.connection);
                    if (this.jobsSelected.queue) params.set('queue', this.jobsSelected.queue);
                }
                if (this.view === 'jobs' && this.jobsSelected && this.jobRunsFailedOnly) params.set('failed', '1');
                if (this.view === 'releases' && this.releaseOpen) params.set('release', this.releaseOpen);
                if (this.view === 'alerts' && this.alertsFailedOnly) params.set('failed', '1');
            }
            if (this.view === 'explore' && this.issuesEnabled) params.set('view', 'explore');
            if (this.view === 'performance') {
                params.set('view', 'performance');
                if (this.perfRoute) {
                    params.set('perf_method', this.perfRoute.method);
                    params.set('perf_route', this.perfRoute.route);
                }
            }
            if (this.view === 'issues') {
                params.set('view', 'issues');
                if (this.issueStatus !== 'unresolved') params.set('issue_status', this.issueStatus);
                if (this.selectedIssue) params.set('issue', this.selectedIssue.id);
            }
            // Explore's search rides along on every page, so Back to Explore finds it as it was.
            if (this.query) params.set('q', this.query);
            if (this.semanticMode) params.set('ai', '1');
            for (const [k, v] of Object.entries(this.filters)) {
                if (v && v !== '' && !(k === 'limit' && v === '50')) params.set(k, v);
            }
            const qs = params.toString();
            const url = qs ? `?${qs}` : window.location.pathname;
            // What a link does not carry rides on the step itself: the bar that says where Explore was opened from.
            const state = { exploreContext: this.view === 'explore' && this.exploreContext ? JSON.parse(JSON.stringify(this.exploreContext)) : null };
            if (url === window.location.search || (!qs && !window.location.search)) {
                const kept = window.history.state?.exploreContext ?? null;
                if (JSON.stringify(kept) !== JSON.stringify(state.exploreContext)) window.history.replaceState(state, '');
                return;
            }
            window.history[push ? 'pushState' : 'replaceState'](state, '', url);
        },

        _restoreFromUrl() {
            const params = new URLSearchParams(window.location.search);
            // No page named: the Overview, unless the link carries a search (an older Explore link).
            const searched = params.has('q') || Object.keys(this.filters).some(k => k !== 'limit' && params.has(k));
            const named    = params.get('view');
            const pages    = ['overview', 'issues', 'explore', 'releases', 'performance', ...this.reportViews];
            this.view = !this.issuesEnabled ? 'explore'
                : pages.includes(named) ? named
                : searched ? 'explore' : 'overview';
            if (this.reportViews.includes(this.view)) {
                const hours = parseInt(params.get('hours') || '', 10);
                if (this.view in this.pageHours) this.pageHours[this.view] = [1, 24, 168, 720].includes(hours) ? hours : this.pageDefaultHours[this.view];
                const [col, dir] = (params.get('sort') || '').split(':');
                if (this.view in this.pageSort) this.pageSort[this.view] = /^[a-z_0-9]{1,30}$/.test(col || '') ? [col, dir === 'asc' ? 'asc' : 'desc'] : [this.pageDefaultSort[this.view], 'desc'];
            }
            // The job open on Jobs: only what a class name, connection and queue can look like is taken from a link.
            const word = (v, max) => new RegExp(`^[\\w\\\\@:.-]{1,${max}}$`).test(v || '');
            this.jobsSelected = this.view === 'jobs' && word(params.get('job'), 255)
                ? { name: params.get('job'), connection: word(params.get('connection'), 50) ? params.get('connection') : '', queue: word(params.get('queue'), 100) ? params.get('queue') : '' }
                : null;
            this.jobRunsFailedOnly = !!this.jobsSelected && params.get('failed') === '1';
            // The release open on Releases ("app|environment|version"): shown only if the page lists it.
            this.releaseOpen = this.view === 'releases' && (params.get('release') || '').length <= 260 ? (params.get('release') || null) : null;
            this.alertsFailedOnly = this.view === 'alerts' && params.get('failed') === '1';
            if (['unresolved', 'resolved', 'ignored', 'all'].includes(params.get('issue_status'))) this.issueStatus = params.get('issue_status');
            // The route selected on Performance: only what a route can look like is taken from a link.
            const perfMethod = params.get('perf_method') || '', perfRoute = params.get('perf_route') || '';
            this.perfRoute = this.view === 'performance' && /^[A-Z]+$/.test(perfMethod) && perfRoute.startsWith('/') ? { method: perfMethod, route: perfRoute } : null;
            // An alert links to ?view=issues&issue=<id>; open it whatever its status is.
            if (/^\d+$/.test(params.get('issue') || '')) {
                this.pendingIssueId = parseInt(params.get('issue'), 10);
                if (!params.has('issue_status')) this.issueStatus = 'all';
            }
            // The URL is the whole search: what it does not name is cleared (Back from a drill-down).
            this.query        = params.get('q') || '';
            this.semanticMode = params.get('ai') === '1';
            for (const k of Object.keys(this.filters)) {
                this.filters[k] = params.has(k) ? params.get(k) : (k === 'limit' ? '50' : '');
            }
            // A shared link can carry what the panel no longer allows: apply the same rules.
            this.dropUnmatchableFilters();
            if (this.filters.time_range) this.filters.date_from = this.filters.date_to = '';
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
        // ─── Issues view ───────────────────────────────────
        view:                 'explore',     // 'explore' | 'issues'
        issuesEnabled:        ISSUES_ENABLED,
        issues:               [],
        issueCounts:          { unresolved: 0, resolved: 0, ignored: 0 },
        issuesTotal:          0,
        issuesInbox:          null, // set while nothing has come from an application
        issuesLoading:        false,
        issuesLoadingMore:    false,
        issuesHasMore:        false,
        issuesPage:           1,
        issuesError:          '',
        issueStatus:          'unresolved',
        issueSort:            'last_seen',
        issueQuery:           '',
        selectedIssue:        null,
        issueLoading:         false,
        issueChart:           '24h',
        issueBusy:            false,
        issueStackOpen:       false,
        issueAnalysisLoading: false,
        issueAnalysisNote:    '',
        issueTest:            { id: null, source: '', error: '', loading: false },
        issueQuestion:        {}, // what the AI button sends, while it is shown
        pendingIssueId:       null,
        _issuesRequest:       0,
        _issueRequest:        0,
        issueFilters:         { level: '', type: '', environment: '', app: '', assignee: '', tag: '' },
        issueFacets:          { environments: [], apps: [], assignees: [], counts: {} },
        issueOverview:        {},
        openIssueMenu:        '',
        issueSorts:           { last_seen: 'Last seen', first_seen: 'Newest', occurrences: 'Most frequent', users: 'Most users' },
        selectedIssueIds:     [],
        bulkBusy:             false,
        issueComment:         '',
        issueSnoozeOpen:      false,
        issueSnooze:          { until: '', occurrences: '', users: '' },
        issueMergeIds:        '',
        issueNotice:          '',
        _issuesPoll:          null,

        setView(view) {
            if (view !== 'explore' && !this.issuesEnabled) return;
            const changed = view !== this.view;
            this.view = view;
            this.loadView(view);
            this.startIssuePolling();
            // A new page is a step Back returns from; the same page again is not.
            this._pushUrl(changed);
        },

        /**
         * Every 30 seconds while the tab is visible: refresh the list when nothing is being
         * worked on in it (first page, no selection), otherwise just the counts.
         */
        startIssuePolling() {
            if (this._issuesPoll || !this.issuesEnabled) return;
            this._issuesPoll = setInterval(() => {
                if (document.visibilityState !== 'visible') return;
                const quiet = this.view === 'issues' && this.issuesPage === 1 && this.selectedIssueIds.length === 0
                    && !this.issuesLoading && !this.issuesLoadingMore && !this.bulkBusy;
                quiet ? this.loadIssues(true) : this.loadIssueCounts();
                this.loadBadges();
            }, 30000);
        },

        _issueParams(page) {
            const params = new URLSearchParams({ status: this.issueStatus, sort: this.issueSort, page, per_page: 25 });
            if (this.issueQuery) params.set('q', this.issueQuery);
            for (const [key, value] of Object.entries(this.issueFilters)) {
                if (value) params.set(key, value);
            }
            return params;
        },

        /** @param {boolean} silent  Background refresh: keep the list on screen while it loads. */
        loadIssues(silent = false) {
            if (!silent) {
                this.issuesLoading    = true;
                this.selectedIssueIds = [];
            }
            this.issuesError   = '';
            this.issuesPage    = 1;

            // Only the newest request may fill the list: a slow earlier answer must not
            // overwrite the result of a later search or tab change.
            const request = ++this._issuesRequest;

            fetch(`${LENS_PREFIX}/issues?${this._issueParams(1)}`, { headers: { Accept: 'application/json' } })
                .then(r => r.json().then(d => ({ ok: r.ok, d })))
                .then(({ ok, d }) => {
                    if (request !== this._issuesRequest) return;
                    this.issuesLoading = false;
                    if (!ok) {
                        this.issues      = [];
                        this.issuesError = d.error || 'Could not load issues.';
                        return;
                    }
                    this.issues        = d.issues || [];
                    this.issuesTotal   = d.total || 0;
                    this.issuesInbox   = d.inbox;
                    this.issuesHasMore = !!d.has_more;
                    this.issueCounts   = d.counts || this.issueCounts;
                    this.issueFacets   = {
                        environments: d.environments || [],
                        apps:         d.apps || [],
                        assignees:    d.assignees || [],
                        counts:       d.facets || {},
                    };
                    if (!this.selectedIssue) this.loadIssueOverview();

                    // Deep link from an alert: ?view=issues&issue=42
                    if (this.pendingIssueId) {
                        const id = this.pendingIssueId;
                        this.pendingIssueId = null;
                        this.selectIssue(id);
                    }
                })
                .catch(() => {
                    if (request !== this._issuesRequest) return;
                    this.issuesLoading = false;
                    this.issuesError   = 'Could not load issues.';
                });
        },

        loadMoreIssues() {
            if (this.issuesLoadingMore || !this.issuesHasMore) return;
            this.issuesLoadingMore = true;
            const page = this.issuesPage + 1;

            fetch(`${LENS_PREFIX}/issues?${this._issueParams(page)}`, { headers: { Accept: 'application/json' } })
                .then(r => r.json())
                .then(d => {
                    const seen = new Set(this.issues.map(i => i.id));
                    this.issues            = [...this.issues, ...(d.issues || []).filter(i => !seen.has(i.id))];
                    this.issuesHasMore     = !!d.has_more;
                    this.issuesPage        = page;
                    this.issuesLoadingMore = false;
                })
                .catch(() => { this.issuesLoadingMore = false; });
        },

        /** Only the counts, for the badge in the header. */
        loadIssueCounts() {
            if (!this.issuesEnabled) return;
            fetch(`${LENS_PREFIX}/issues?per_page=1`, { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : null)
                .then(d => { if (d && d.counts) this.issueCounts = d.counts; })
                .catch(() => {});
        },

        setIssueStatusFilter(status) {
            this.issueStatus   = status;
            this.selectedIssue = null;
            this.loadIssues();
            this._pushUrl();
        },

        /** The filter menus, with how many issues each choice would leave. */
        issueFilterDefs() {
            const counts  = this.issueFacets.counts || {};
            const order   = { level: ['fatal', 'emergency', 'alert', 'critical', 'error', 'warning'], type: ['exception', 'fatal', 'log', 'performance'] };
            const types   = { exception: 'Exceptions', fatal: 'Crashes', log: 'Log errors', performance: 'Performance' };
            const options = (key) => {
                const list = Object.entries(counts[key] || {}).map(([value, count]) => ({ value, count }));
                const selected = this.issueFilters[key];
                if (selected && !list.some(o => o.value === selected)) list.push({ value: selected, count: 0 });
                if (order[key]) list.sort((a, b) => order[key].indexOf(a.value) - order[key].indexOf(b.value));
                return list;
            };
            const defs = [
                { key: 'level', label: 'Level', any: 'Any level', name: v => v },
                { key: 'type', label: 'Type', any: 'Any type', name: v => types[v] || v },
                { key: 'environment', label: 'Environment', any: 'All environments', name: v => v },
                { key: 'app', label: 'App', any: 'All apps', name: v => v },
                { key: 'assignee', label: 'Assignee', any: 'Anyone', name: v => v === 'none' ? 'Unassigned' : v },
            ];
            // An app filter only means something when issues come from more than one app.
            return defs.filter(d => d.key !== 'app' || options('app').length > 1 || this.issueFilters.app)
                .map(d => ({ ...d, options: options(d.key) }));
        },

        /** The overview describes the list beside it: same search and filters, any status. */
        loadIssueOverview() {
            const params = this._issueParams(1);
            for (const key of ['status', 'sort', 'page', 'per_page']) params.delete(key);
            fetch(`${LENS_PREFIX}/issues/overview?${params}`, { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : {}).then(d => { this.issueOverview = d || {}; }).catch(() => {});
        },

        overviewLevels() {
            const order = ['fatal', 'emergency', 'alert', 'critical', 'error', 'warning'];
            return Object.entries(this.issueOverview.by_level || {}).map(([level, n]) => ({ level, n }))
                .sort((a, b) => order.indexOf(a.level) - order.indexOf(b.level));
        },

        /**
         * A level in "Open issues by level": its counts are open issues, so show the open
         * ones of that level. The level already picked clears the filter again.
         */
        pickOverviewLevel(level) {
            const same = this.issueFilters.level === level && this.issueStatus === 'unresolved';
            this.issueFilters.level = same ? '' : level;
            this.issueStatus        = 'unresolved';
            this.loadIssues();
            this._pushUrl();
        },

        setIssueFilter(key, value) {
            this.issueFilters[key] = value;
            this.loadIssues();
        },

        clearIssueFilters() {
            for (const key of Object.keys(this.issueFilters)) this.issueFilters[key] = '';
            this.loadIssues();
        },

        issueFiltersActive() {
            return Object.values(this.issueFilters).some(Boolean);
        },

        // ─── Bulk actions ──────────────────────────────────
        toggleIssueSelected(id) {
            this.selectedIssueIds = this.selectedIssueIds.includes(id)
                ? this.selectedIssueIds.filter(x => x !== id)
                : [...this.selectedIssueIds, id];
        },

        toggleAllIssues() {
            this.selectedIssueIds = this.selectedIssueIds.length === this.issues.length ? [] : this.issues.map(i => i.id);
        },

        bulkIssues(action) {
            const ids = [...this.selectedIssueIds];
            if (!ids.length || this.bulkBusy) return;
            if (action === 'delete' && !confirm(`Delete ${ids.length} issue${ids.length === 1 ? '' : 's'} and their history? This cannot be undone.`)) return;
            this.bulkBusy = true;

            this._post('/issues/bulk', { ids, action })
                .then(r => r.json().then(d => ({ ok: r.ok, d })))
                .then(({ ok, d }) => {
                    this.bulkBusy = false;
                    if (!ok) { this.issuesError = d.error || 'The action failed.'; return; }
                    if (this.selectedIssue && ids.includes(this.selectedIssue.id)) this.selectedIssue = null;
                    this.loadIssues();
                })
                .catch(() => { this.bulkBusy = false; });
        },

        selectIssue(id) {
            this.issueLoading      = true;
            this.issueComment      = '';
            this.issueSnoozeOpen   = false;
            this.issueMergeIds     = '';
            this.issueNotice       = '';
            this.issueStackOpen    = false;
            this.issueAnalysisNote = '';
            this.issueChart        = '24h';

            const request = ++this._issueRequest;   // the last issue clicked wins

            fetch(`${LENS_PREFIX}/issues/${id}`, { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : null)
                .then(d => {
                    if (request !== this._issueRequest) return;
                    this.issueLoading  = false;
                    this.selectedIssue = d;
                    this._pushUrl();
                })
                .catch(() => { if (request === this._issueRequest) this.issueLoading = false; });
        },

        closeIssue() {
            this.selectedIssue = null;
            this._pushUrl();
        },

        _post(path, body = {}, method = 'POST') {
            const token = '';
            return fetch(`${LENS_PREFIX}${path}`, {
                method,
                credentials: 'same-origin',
                headers:     { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
                body:        JSON.stringify(body),
            });
        },

        changeIssueStatus(status, inNextRelease = false) {
            if (!this.selectedIssue || this.issueBusy) return;
            const id = this.selectedIssue.id;
            this.issueBusy = true;

            this._post(`/issues/${id}/status`, { status, in_next_release: inNextRelease })
                .then(r => r.json().then(d => ({ ok: r.ok, d })))
                .then(({ ok, d }) => {
                    this.issueBusy = false;
                    if (!ok) { this.issueAnalysisNote = d.error || d.message || 'Could not update the issue.'; return; }

                    this.selectedIssue = { ...this.selectedIssue, ...d };
                    this._refreshActivity(id);
                    // The issue no longer belongs in a list filtered by another status.
                    if (this.issueStatus !== 'all' && d.status !== this.issueStatus) {
                        this.issues = this.issues.filter(i => i.id !== id);
                        this.issuesTotal = Math.max(0, this.issuesTotal - 1);
                    } else {
                        this.issues = this.issues.map(i => i.id === id ? { ...i, ...d } : i);
                    }
                    this.loadIssueCounts();
                })
                .catch(() => { this.issueBusy = false; });
        },

        /**
         * POST an action on the open issue; `apply` gets the response when it succeeds.
         * Errors show in the panel rather than vanishing.
         */
        _issueAction(path, body, apply, method = 'POST') {
            if (!this.selectedIssue || this.issueBusy) return Promise.resolve();
            const id = this.selectedIssue.id;
            this.issueBusy   = true;
            this.issueNotice = '';

            return this._post(`/issues/${id}${path}`, body, method)
                .then(r => r.json().then(d => ({ ok: r.ok, d })))
                .then(({ ok, d }) => {
                    this.issueBusy = false;
                    if (this.selectedIssue?.id !== id) return;
                    if (!ok) { this.issueNotice = d.error || d.message || 'The action failed.'; return; }
                    apply(d, id);
                })
                .catch(() => { this.issueBusy = false; this.issueNotice = 'The request failed.'; });
        },

        /** Detail responses replace the open issue and refresh its row in the list. */
        _applyIssue(d, id) {
            this.selectedIssue = { ...this.selectedIssue, ...d };
            this.issues = this.issues.map(i => i.id === id ? { ...i, ...d, trend: i.trend } : i);
        },

        _refreshActivity(id) {
            fetch(`${LENS_PREFIX}/issues/${id}`, { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : null)
                .then(d => { if (d && this.selectedIssue?.id === id) this.selectedIssue = { ...this.selectedIssue, activity: d.activity }; })
                .catch(() => {});
        },

        assignIssue(assignee) {
            this._issueAction('/assign', { assignee: (assignee || '').trim() || null }, (d, id) => this._applyIssue(d, id));
        },

        assignToMe() {
            if (LENS_USER) this.assignIssue(LENS_USER);
        },

        commentOnIssue() {
            const body = this.issueComment.trim();
            if (!body) return;
            this._issueAction('/comments', { body }, (d) => {
                this.issueComment  = '';
                this.selectedIssue = { ...this.selectedIssue, activity: [d, ...(this.selectedIssue.activity || [])] };
            });
        },

        snoozeIssue(preset = null) {
            const body = preset || {
                until:       this.issueSnooze.until || null,
                occurrences: Number(this.issueSnooze.occurrences) || null,
                users:       Number(this.issueSnooze.users) || null,
            };
            this._issueAction('/snooze', body, (d, id) => {
                this.issueSnoozeOpen = false;
                this.issueSnooze     = { until: '', occurrences: '', users: '' };
                this._applyIssue(d, id);
                if (this.issueStatus === 'unresolved') this.issues = this.issues.filter(i => i.id !== id);
                this.loadIssueCounts();
            });
        },

        snoozeFor(hours) {
            this.snoozeIssue({ until: new Date(Date.now() + hours * 3600000).toISOString() });
        },

        mergeIntoIssue() {
            const ids = this.issueMergeIds.split(/[\s,#]+/).map(Number).filter(n => n > 0);
            if (!ids.length) return;
            this._issueAction('/merge', { ids }, (d, id) => {
                this.issueMergeIds = '';
                this._applyIssue(d, id);
                this.issues = this.issues.filter(i => !ids.includes(i.id));
                this.issueNotice = `Merged ${d.merged_count} issue${d.merged_count === 1 ? '' : 's'} into this one.`;
                this._refreshActivity(id);
            });
        },

        unmergeIssue(fingerprint) {
            this._issueAction('/unmerge', { fingerprint }, (d, id) => this._applyIssue(d, id));
        },

        createTicket(target, again = false) {
            this._issueAction('/ticket', { target, again }, (d, id) => {
                if (d.unsure) {
                    if (confirm(`${d.unsure}\n\nLook for it there now, and create one only when there is none?`)) this.createTicket(target, true);
                    return;
                }
                this.selectedIssue = { ...this.selectedIssue, external_url: d.url, trackers: this.selectedIssue.trackers.filter(t => t.id !== target) };
                this._refreshActivity(id);
                if (d.url) window.open(d.url, '_blank', 'noopener');
            });
        },

        deleteIssue() {
            if (!this.selectedIssue || !confirm('Delete this issue and its history? It is created again if the error happens again.')) return;
            this._issueAction('', {}, (d, id) => {
                this.issues        = this.issues.filter(i => i.id !== id);
                this.issuesTotal   = Math.max(0, this.issuesTotal - 1);
                this.selectedIssue = null;
                this.issueCounts   = d.counts || this.issueCounts;
            }, 'DELETE');
        },

        filterByTag(key, value) {
            this.issueFilters.tag = `${key}:${value}`;
            this.loadIssues();
        },

        /** Link to the frame's source in the repository, when one is configured. */
        frameUrl(frame) {
            const repo = this.selectedIssue?.repository;
            if (!repo || !frame.in_app || !frame.file || frame.file.startsWith('storage/')) return null;
            return repo.template
                .replace('{ref}', encodeURIComponent(repo.ref))
                .replace('{file}', frame.file.split('/').map(encodeURIComponent).join('/'))
                .replace('{line}', frame.line || 1);
        },

        activityText(a) {
            const d = a.data || {};
            switch (a.action) {
                case 'comment':    return 'commented';
                case 'assigned':   return `assigned it to ${d.assignee}`;
                case 'unassigned': return 'removed the assignee';
                case 'resolved':   return d.in_next_release ? 'resolved it in the next release' : 'resolved it';
                case 'ignored':    return 'ignored it';
                case 'reopened':   return 'reopened it';
                case 'snoozed':    return 'snoozed it' + [
                    d.until ? ` until ${this.fullTime(d.until)}` : '',
                    d.more_occurrences ? ` for ${d.more_occurrences} more occurrences` : '',
                    d.more_users ? ` until ${d.more_users} more users are affected` : '',
                    d.users ? ` until ${d.users} users are affected` : '',
                ].filter(Boolean).join(', or');
                case 'unsnoozed':  return `woke up: ${d.reason}`;
                case 'regressed':  return `came back${d.release ? ' in ' + d.release : ''}`;
                case 'merged':     return `merged in ${d.from} (${d.occurrences} occurrences)`;
                case 'unmerged':   return `split off ${d.from}`;
                case 'linked':     return `made a task in ${d.target}`;
                case 'ticket_comment': return `noted the return on the ${d.target === 'jira' ? 'Jira ticket' : 'GitHub issue'}`;
                default:           return a.action;
            }
        },

        /** "Snoozed until Mon 09:00, or until it has happened 120 times." */
        snoozeText(snoozed) {
            if (!snoozed) return '';
            const parts = [];
            if (snoozed.until)       parts.push(`until ${this.fullTime(snoozed.until)}`);
            if (snoozed.occurrences) parts.push(`until it has happened ${Number(snoozed.occurrences).toLocaleString()} times`);
            if (snoozed.users)       parts.push(`until ${snoozed.users} users are affected`);
            return `Snoozed ${parts.join(', or ')}. Whichever comes first reopens it, with an alert.`;
        },

        breadcrumbTime(crumb, index, crumbs) {
            const last = crumbs[crumbs.length - 1]?.t;
            if (!crumb.t || !last) return '';
            const ms = last - crumb.t;
            return ms < 1000 ? `-${ms}ms` : `-${(ms / 1000).toFixed(1)}s`;
        },

        /** Asks the assistant, and then looks every two seconds whether it has answered. */
        async _untilAnswered(path, body = {}) {
            let r = await this._post(path, body);
            let d = await r.json();
            while (r.ok && d.waiting) {
                await new Promise(done => setTimeout(done, 2000));
                r = await fetch(`${LENS_PREFIX}${path}`, { headers: { Accept: 'application/json' } });
                d = await r.json();
            }
            return { ok: r.ok, d };
        },

        analyseIssue() {
            if (!this.selectedIssue || this.issueAnalysisLoading) return;
            const id = this.selectedIssue.id;
            this.issueAnalysisLoading = true;
            this.issueAnalysisNote    = '';

            // With the sign nothing is sent when it is not what this page has shown.
            const shown = this.issueQuestion.id === id;
            this._untilAnswered(`/issues/${id}/analyse`, shown ? { sign: this.issueQuestion.sign } : {})
                .then(({ ok, d }) => {
                    this.issueAnalysisLoading = false;
                    if (this.selectedIssue?.id !== id) return;
                    if (this.issueQuestion.id === id) this.loadQuestion();
                    if (!ok || !d.available) {
                        this.issueAnalysisNote = d.reason || d.error || d.message || 'AI analysis is not available.';
                        return;
                    }
                    this.selectedIssue = { ...this.selectedIssue, ai_analysis: d.analysis, ai_analysed_at: d.analysed_at, has_analysis: true };
                })
                .catch(() => { this.issueAnalysisLoading = false; this.issueAnalysisNote = 'AI analysis request failed.'; });
        },

        /** What a press of the button sends, word for word. */
        loadQuestion() {
            const id = this.selectedIssue.id;
            this.issueQuestion = { id, loading: true };
            const show = (q) => { if (this.issueQuestion.id === id) this.issueQuestion = { id, ...q }; };
            fetch(`${LENS_PREFIX}/issues/${id}/analyse/question`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject())
                .then(show, () => show({ error: true }));
        },

        questionNote() {
            const q = this.issueQuestion;
            if (q.loading) return 'Loading…';
            if (q.error)   return 'What is sent could not be loaded.';
            if (!q.text)   return 'Nothing is sent now: the answer is about the newest error already, or no AI provider is set up.';
            return `This goes to ${q.to}, for the model ${q.model}, when you press the button. Nothing is sent before.`;
        },

        /** Fetch the failing test for the open issue; shown only while that issue stays open. */
        writeFailingTest() {
            if (!this.selectedIssue || this.issueTest.loading) return;
            const id = this.selectedIssue.id;
            this.issueTest = { id, source: '', error: '', loading: true };

            fetch(`${LENS_PREFIX}/issues/${id}/test`, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(r => r.json().then(d => ({ ok: r.ok, d })))
                .then(({ ok, d }) => {
                    if (this.issueTest.id !== id) return;
                    this.issueTest = ok
                        ? { id, source: d.source, error: '', loading: false }
                        : { id, source: '', error: d.error || 'Could not write the test.', loading: false };
                })
                .catch(() => { if (this.issueTest.id === id) this.issueTest = { id, source: '', error: 'Could not write the test.', loading: false }; });
        },

        /** Jump from an occurrence to its full Telescope batch in the Explore view. */
        openOccurrence(event) {
            if (!event.batch_id) return;
            this.view  = 'explore';
            this.query = '';
            for (const k of Object.keys(this.filters)) this.filters[k] = k === 'limit' ? '50' : '';
            this.filters.batch_id = event.batch_id;
            this.search();
        },

        /** Another error of the same trace opens its issue, work without one opens in Explore. */
        openRelated(link) {
            if (link.issue_id) this.openIssue(link.issue_id);
            else this.openOccurrence(link);
        },

        // ─── Issue presentation helpers ────────────────────
        issueBadges(issue) {
            const badges = [];
            if (issue.level === 'fatal')     badges.push({ label: 'Fatal', cls: 'danger' });
            if (issue.type === 'log')        badges.push({ label: 'Log', cls: 'muted' });
            if (issue.handled === false && issue.level !== 'fatal') badges.push({ label: 'Unhandled', cls: 'warn' });
            if (issue.app)                   badges.push({ label: issue.app, cls: 'muted' });
            if (issue.status === 'resolved') badges.push({ label: 'Resolved', cls: 'ok' });
            if (issue.status === 'ignored')  badges.push({ label: issue.snoozed ? 'Snoozed' : 'Ignored',  cls: 'muted' });
            if (issue.is_regression)         badges.push({ label: 'Regression', cls: 'danger' });
            else if (issue.is_new && issue.status === 'unresolved') badges.push({ label: 'New', cls: 'accent' });
            return badges;
        },

        issueLocation(issue) {
            if (!issue.file) return '';
            // A file outside the app (a crash in a script, a mounted volume) arrives as an
            // absolute path: the last three parts say enough.
            const file = issue.file.startsWith('/') ? '…/' + issue.file.split('/').slice(-3).join('/') : issue.file;
            return file + (issue.line ? ':' + issue.line : '');
        },

        compactNumber(n) {
            n = Number(n) || 0;
            if (n < 1000)    return String(n);
            if (n < 1000000) return (n / 1000).toFixed(n < 10000 ? 1 : 0).replace(/\.0$/, '') + 'k';
            return (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
        },

        fullTime(ts) {
            if (!ts) return '—';
            const d = new Date(ts);
            return isNaN(d) ? String(ts) : d.toLocaleString();
        },

        /** Bar heights (0–100) for a row sparkline; a non-zero hour is always visible. */
        sparkBars(trend) {
            const values = trend || [];
            const max = Math.max(1, ...values);
            return values.map(v => v > 0 ? Math.max(12, Math.round(v / max * 100)) : 0);
        },

        /** Points of the detail chart: [{ label, count, height }] oldest first. */
        issueChartPoints() {
            const issue = this.selectedIssue;
            if (!issue) return [];

            let points;
            if (this.issueChart === '14d') {
                points = (issue.daily || []).map(d => ({
                    label: new Date(d.date + 'T00:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric' }),
                    count: d.count,
                }));
            } else {
                // The buckets are the server's hours; label them from the server's start time
                // rather than this browser's clock (they differ in half-hour time zones).
                const hourly = issue.hourly || [];
                let first = issue.hourly_from ? new Date(issue.hourly_from) : null;
                if (!first || isNaN(first)) {
                    first = new Date();
                    first.setMinutes(0, 0, 0);
                    first = new Date(first.getTime() - (hourly.length - 1) * 3600000);
                }
                points = hourly.map((count, i) => {
                    const t = new Date(first.getTime() + i * 3600000);
                    return { label: t.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }), count };
                });
            }

            const max = Math.max(1, ...points.map(p => p.count));
            return points.map(p => ({ ...p, height: p.count > 0 ? Math.max(3, p.count / max * 100) : 0 }));
        },

        issueChartMax() {
            return Math.max(0, ...this.issueChartPoints().map(p => p.count));
        },

        issueChartTotal() {
            return this.issueChartPoints().reduce((sum, p) => sum + p.count, 0);
        },

        /** "App\Services\Billing@charge" → { cls: "Billing", method: "charge", ns: "App\Services" } */
        frameSymbol(frame) {
            if (!frame.symbol) return null;
            if (!frame.symbol.includes('@')) return { cls: '', ns: '', method: frame.symbol };
            const [cls, method] = frame.symbol.split('@');
            const parts = cls.split('\\');
            return { cls: parts.pop(), ns: parts.join('\\'), method: method || '' };
        },

        /** The frame that actually threw (may be framework code). */
        issueThrowFrame() {
            return (this.selectedIssue?.sample?.frames || [])[0] || null;
        },
        issueThrownInVendor() {
            const frame = this.issueThrowFrame();
            return !!(frame && !frame.in_app && frame.file !== this.selectedIssue?.file);
        },
        issueThrowSite() {
            const frame = this.issueThrowFrame();
            return frame ? frame.file + (frame.line ? ':' + frame.line : '') : this.issueLocation(this.selectedIssue || {});
        },
        issueThrowLine() {
            return this.issueThrowFrame()?.line ?? this.selectedIssue?.line;
        },

        issuePreviewLines() {
            const preview = this.selectedIssue?.sample?.line_preview || {};
            return Object.keys(preview).map(Number).sort((a, b) => a - b).map(n => ({ n, code: preview[n] }));
        },

        issueVisibleFrames() {
            const frames = this.selectedIssue?.sample?.frames || [];
            if (this.issueStackOpen) return frames;
            // Collapsed: application frames only (or the first few when there are none).
            const app = frames.filter(f => f.in_app);
            return app.length ? app : frames.slice(0, 5);
        },
        // ─── Performance view ──────────────────────────────
        perf:        { enabled: false, hours: 24, routes: [], summary: null, cron: [] },
        perfHours:   24,
        perfSort:    'p95',
        perfLoading: false,
        perfViewRequest: null,
        perfSeriesRequest: null,
        perfSeries:  { step_hours: 1, points: [] },
        perfRoute:   null,
        perfRequests: { order: 'slowest', items: [], matched: 0, scanned_all: true, loading: false, error: '' },
        perfRequestsRequest: null,
        perfHover:   { chart: '', i: -1 },
        perfSlowMs:  1000,
        perfColumns: [
            ['count', 'Requests', 'Requests in the period'],
            ['rpm', 'Rate', 'Requests per minute (per hour when under one a minute)'],
            ['error_rate', 'Errors', 'Share of 5xx responses'],
            ['p50', 'p50', 'Half the requests were faster than this'],
            ['p95', 'p95', '95% of requests were faster than this'],
            ['p99', 'p99', '99% of requests were faster than this'],
            ['max_ms', 'Slowest', 'The slowest request'],
            ['queries_per_request', 'Queries', 'Database queries per request'],
        ],

        async loadPerfView() {
            this.perfViewRequest?.abort();
            const request = new AbortController();
            this.perfViewRequest = request;
            this.perfLoading = true;
            const series = this.loadPerfSeries();
            try {
                const res = await fetch(`${LENS_PREFIX}/performance?hours=${this.perfHours}&sort=${this.perfSort}`, { signal: request.signal, headers: { Accept: 'application/json' } });
                if (res.ok) {
                    const data = await res.json();
                    if (request.signal.aborted) return;
                    this.perf = { enabled: data.enabled, hours: data.hours || this.perfHours, routes: data.routes || [], summary: data.summary || null, cron: data.cron || [] };
                    this._sortPerf();
                }
            } catch (e) {
                // Leave the last numbers on screen.
            } finally {
                await series;
                if (!request.signal.aborted) this.perfLoading = false;
            }
            if (!request.signal.aborted && this.perfRoute) this.loadPerfRequests();
        },

        async loadPerfSeries() {
            this.perfSeriesRequest?.abort();
            const request = new AbortController();
            this.perfSeriesRequest = request;
            const params = new URLSearchParams({ hours: this.perfHours });
            if (this.perfRoute) { params.set('method', this.perfRoute.method); params.set('route', this.perfRoute.route); }
            try {
                const res = await fetch(`${LENS_PREFIX}/performance/series?${params}`, { signal: request.signal, headers: { Accept: 'application/json' } });
                if (res.ok) {
                    const series = await res.json();
                    if (!request.signal.aborted) this.perfSeries = series;
                }
            } catch (e) {}
        },

        /** Click a route to chart it alone; click it again (or "All routes") to go back. */
        selectPerfRoute(r) {
            this.perfRoute = r && !(this.perfRoute && this.perfRoute.method === r.method && this.perfRoute.route === r.route)
                ? { method: r.method, route: r.route } : null;
            this.loadPerfSeries();
            this.perfRequests = { ...this.perfRequests, items: [], matched: 0, scanned_all: true, error: '' };
            if (this.perfRoute) this.loadPerfRequests();
            this._pushUrl();
        },

        // ─── The requests behind a route's numbers ─────────
        async loadPerfRequests() {
            this.perfRequestsRequest?.abort();
            if (!this.perfRoute) return;
            const request = new AbortController();
            this.perfRequestsRequest = request;
            const route = this.perfRoute;
            this.perfRequests.loading = true;
            this.perfRequests.error   = '';
            const params = new URLSearchParams({ method: route.method, route: route.route, hours: this.perfHours, order: this.perfRequests.order, limit: 20 });
            try {
                const res  = await fetch(`${LENS_PREFIX}/performance/requests?${params}`, { signal: request.signal, headers: { Accept: 'application/json' } });
                const data = await res.json().catch(() => ({}));
                if (request.signal.aborted) return;
                if (!res.ok) {
                    this.perfRequests = { ...this.perfRequests, items: [], loading: false, error: data.error || `Could not load the requests (HTTP ${res.status}).` };
                    return;
                }
                this.perfRequests = { ...this.perfRequests, items: data.requests || [], matched: data.matched || 0, scanned_all: data.scanned_all !== false, loading: false };
            } catch (e) {
                if (request.signal.aborted) return;
                this.perfRequests = { ...this.perfRequests, items: [], loading: false, error: 'Could not reach the server. Check your connection and try again.' };
            }
        },

        setPerfRequestOrder(order) {
            if (this.perfRequests.order === order) return;
            this.perfRequests.order = order;
            this.loadPerfRequests();
        },

        /** Says what the list is: a sample Lens kept, not every request the chart counted. */
        perfRequestsNote() {
            const r = this.perfRequests;
            if (!r.items.length) return '';
            const kind  = r.order === 'errors' ? 'failed requests' : 'requests';
            const first = { slowest: 'slowest first', recent: 'latest first', errors: 'latest first' }[r.order];
            const pool  = r.scanned_all ? `${r.matched} ${kind}` : `the latest ${r.matched} ${kind}`;
            return r.items.length === r.matched && r.scanned_all
                ? `All ${pool} Lens kept in this period, ${first}.`
                : `${r.items.length} of ${pool} Lens kept in this period, ${first}.`;
        },

        perfRequestsEmpty() {
            if (this.perfRequests.order === 'errors') return 'No failed (5xx) request on this route in this period.';
            return 'Lens holds no request of this route in this period. Its filters may leave successful requests out, '
                + 'requests recorded before this version are not linked to a route, and it prunes old entries.';
        },

        /** Open the request in Explore, on its timeline. */
        openPerfRequest(r) {
            if (!r || !r.batch_id) return;
            this.view  = 'explore';
            this.query = '';
            for (const k of Object.keys(this.filters)) this.filters[k] = k === 'limit' ? '50' : '';
            this.filters.batch_id = r.batch_id;
            this.search();
            this.pendingTimeline  = { uuid: r.uuid, token: this.searchToken };
        },

        /**
         * From a request's own Performance tab to its route's numbers: the charts and requests of that
         * route. Nothing changes unless the Performance page can be opened, and the Explore filters stay as they are.
         */
        openPerfRoute(route) {
            if (!route || !this.issuesEnabled) return;
            this.perfRoute    = { method: route.method, route: route.route };
            this.perfRequests = { ...this.perfRequests, items: [], matched: 0, scanned_all: true, error: '' };
            this.setView('performance');
        },

        isPerfRoute(r) {
            return !!this.perfRoute && this.perfRoute.method === r.method && this.perfRoute.route === r.route;
        },

        // ─── Charts: plain SVG in a 1000 × 140 box, stretched to the card ──
        _perfMax(values) {
            const max = Math.max(0, ...values);
            if (max <= 0) return 1;
            const mag = 10 ** Math.floor(Math.log10(max));
            return [1, 2, 2.5, 5, 10].map(m => m * mag).find(v => v >= max);
        },

        perfTrafficMax() { return this._perfMax(this.perfSeries.points.map(p => p.count)); },
        perfLatencyMax() { return this._perfMax(this.perfSeries.points.map(p => p.p95)); },

        /** Bars for requests, with the errored part on top in red. */
        perfBarsPath(part) {
            const pts = this.perfSeries.points, n = pts.length || 1, slot = 1000 / n;
            const w = Math.max(1, slot * 0.72), max = this.perfTrafficMax();
            let d = '';
            pts.forEach((p, i) => {
                const x = i * slot + (slot - w) / 2;
                const ok = (p.count - p.errors) / max * 140, err = p.errors / max * 140;
                if (part === 'ok' && ok > 0)   d += `M${x.toFixed(1)} 140V${(140 - ok).toFixed(1)}h${w.toFixed(1)}V140Z`;
                if (part === 'err' && err > 0) d += `M${x.toFixed(1)} ${(140 - ok - (ok > 0 ? 1.5 : 0)).toFixed(1)}V${Math.max(0, 140 - ok - err - 1.5).toFixed(1)}h${w.toFixed(1)}V${(140 - ok - (ok > 0 ? 1.5 : 0)).toFixed(1)}Z`;
            });
            return d;
        },

        perfLinePoints(key) {
            const pts = this.perfSeries.points, n = pts.length || 1, slot = 1000 / n, max = this.perfLatencyMax();
            return pts.map((p, i) => `${(i * slot + slot / 2).toFixed(1)},${(140 - Math.min(p[key], max) / max * 140).toFixed(1)}`).join(' ');
        },

        perfHoverX() {
            const n = this.perfSeries.points.length || 1;
            return (this.perfHover.i + 0.5) / n * 100;
        },

        perfHoverPoint() {
            return this.perfSeries.points[this.perfHover.i] || null;
        },

        perfAxisTime(at) {
            if (!at) return '';
            const d = new Date(at);
            return this.perfSeries.step_hours > 1
                ? d.toLocaleDateString([], { weekday: 'short', day: 'numeric' }) + (this.perfSeries.step_hours < 12 ? ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }) : '')
                : d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        },

        perfAxisTicks() {
            const pts = this.perfSeries.points;
            if (!pts.length) return [];
            const idx = [0, Math.floor(pts.length / 4), Math.floor(pts.length / 2), Math.floor(pts.length * 3 / 4), pts.length - 1];
            return [...new Set(idx)].map(i => ({ i, left: (i + 0.5) / pts.length * 100, label: this.perfAxisTime(pts[i].at) }));
        },

        perfTotals() {
            const pts = this.perfSeries.points;
            const count = pts.reduce((s, p) => s + p.count, 0), errors = pts.reduce((s, p) => s + p.errors, 0);
            return { count, errors, rate: count ? (errors / count * 100) : 0 };
        },

        /** A scheduled task's recent runs as small bars: height is how long it took. */
        cronRunBars(t) {
            const runs = t.runs_history || [];
            const max = Math.max(1, ...runs.map(r => r.duration_ms || 0));
            return runs.map(r => ({ ...r, h: Math.max(12, Math.round((r.duration_ms || 0) / max * 100)) }));
        },

        cronRunTitle(r) {
            return `${this.fullTime(r.at)} · ${r.status === 'failed' ? 'failed' : 'ok'}${r.duration_ms !== null ? ' · ' + this.perfMs(r.duration_ms) : ''}${r.error ? '\n' + r.error : ''}`;
        },

        sortPerformance(col) {
            this.perfSort = col;
            this._sortPerf();
        },

        _sortPerf() {
            const col = this.perfSort;
            this.perf.routes = [...this.perf.routes].sort((a, b) => (b[col] ?? 0) - (a[col] ?? 0));
        },

        /** Throughput: "12/min", or "3/h" when a route is hit less than once a minute. */
        perfRate(rpm) {
            if (!rpm) return '—';
            if (rpm >= 1) return `${rpm >= 10 ? Math.round(rpm) : rpm.toFixed(1)}/min`;
            const perHour = rpm * 60;
            return perHour >= 1 ? `${Math.round(perHour)}/h` : '<1/h';
        },

        /** The whole application over the period. */
        perfSummary() {
            // As the server counted it: exact counts, and a percentile of the merged histogram.
            const s = this.perf.summary || {}, routes = this.perf.routes;
            return {
                count: s.count || 0, errors: s.errors || 0, errorRate: s.error_rate || 0,
                p50: s.count ? s.p50 : null, queries: s.queries_per_request || 0,
                rate: this.perfRate(s.count ? s.count / ((this.perf.hours || this.perfHours) * 60) : 0),
                slowest: routes.reduce((top, r) => (!top || r.p95 > top.p95) ? r : top, null),
            };
        },

        perfBarWidth(value) {
            const top = Math.max(1, ...this.perf.routes.map(r => r.p95));
            return Math.max(2, Math.round(value / top * 100));
        },

        perfMs(value) {
            if (value === null || value === undefined) return '—';
            return value >= 1000 ? `${(value / 1000).toFixed(value >= 10000 ? 0 : 1)} s` : `${Math.round(value)} ms`;
        },

        /** The issues raised on that route: slow requests, N+1, and its exceptions. */
        issuesForRoute(r) {
            this.issueQuery = r.route;
            this.setView('issues');
            this.loadIssues();
        },
        // ─── Report pages: Overview, Releases, Jobs, Outbound HTTP, Queries, Alerts ─────────
        // One shape for all: `pages[name]` holds what was loaded and in which state, the head
        // sets its period, the summary figures sort its table, its rows open in place, and a
        // row's evidence opens in Explore with a way back (exploreContext).
        reportViews: ['overview', 'releases', 'jobs', 'http', 'queries', 'alerts'],
        pages: {
            overview: { status: 'idle', error: '', updatedAt: null, data: null },
            releases: { status: 'idle', error: '', updatedAt: null, data: null },
            jobs:     { status: 'idle', error: '', updatedAt: null, data: null },
            http:     { status: 'idle', error: '', updatedAt: null, data: null },
            queries:  { status: 'idle', error: '', updatedAt: null, data: null },
            alerts:   { status: 'idle', error: '', updatedAt: null, data: null },
        },
        pageHours:     { overview: 24, jobs: 24, http: 24, queries: 24, alerts: 168 },
        pageDefaultHours: { overview: 24, jobs: 24, http: 24, queries: 24, alerts: 168 },
        // [column, 'desc' | 'asc'] per sortable table
        pageSort:      { jobs: ['attention', 'desc'], http: ['failed', 'desc'], queries: ['total_ms', 'desc'] },
        pageDefaultSort: { jobs: 'attention', http: 'failed', queries: 'total_ms' },
        alertsFailedOnly: false,
        badges:        { jobs: 0, alerts: 0 },
        exploreContext: null,   // { label, detail, back, saved: { query, filters }, applied }
        _pageRequests: {},

        _pageUrl(name) {
            const h = this.pageHours[name];
            // The server cuts a long list to its first rows, so it has to know the order asked for.
            const [sort, dir] = this.pageSort[name] || [];
            return {
                overview: `/overview?hours=${h}`,
                releases: '/releases',
                jobs:     `/jobs?hours=${h}`,
                http:     `/http?hours=${h}`,
                queries:  `/queries?hours=${h}&sort=${encodeURIComponent(sort)}&dir=${dir}`,
                alerts:   `/alerts?hours=${h}${this.alertsFailedOnly ? '&delivered=0' : ''}`,
            }[name];
        },

        /** Loads a page's numbers. What was shown stays on screen, dimmed, until the new ones land. */
        async loadPage(name) {
            this._pageRequests[name]?.abort();
            const request = new AbortController();
            this._pageRequests[name] = request;
            const page = this.pages[name];
            page.status = page.data ? 'refreshing' : 'loading';
            page.error  = '';
            try {
                const res = await fetch(LENS_PREFIX + this._pageUrl(name), { signal: request.signal, headers: { Accept: 'application/json' } });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                const data = await res.json();
                if (request.signal.aborted) return;
                page.data      = data;
                page.status    = 'ok';
                page.updatedAt = new Date();
                if (name === 'jobs') this.loadJobRuns();
                if (name === 'releases') this.loadReleaseIssues();
            } catch (e) {
                if (request.signal.aborted) return;
                page.status = 'error';
                page.error  = e instanceof TypeError ? 'the server did not answer' : e.message;
            }
        },

        pageBusy(name) {
            return ['loading', 'refreshing'].includes(this.pages[name].status);
        },

        /** "Updated 14:57", for the head: a page does not refresh by itself. */
        pageUpdated(name) {
            const at = this.pages[name].updatedAt;
            return at ? `Updated ${at.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}` : '';
        },

        setPeriod(name, hours) {
            this.pageHours[name] = hours;
            this.loadPage(name);
            this._pushUrl();
        },

        loadView(view) {
            if (view === 'issues' && this.issues.length === 0 && !this.issuesLoading) this.loadIssues();
            if (view === 'performance') this.loadPerfView();
            if (this.reportViews.includes(view)) this.loadPage(view);
            this.showCurrentTab();
        },

        /** On a narrow screen the tabs scroll: keeps the current one in sight, past the badges' widths. */
        showCurrentTab() {
            this.$nextTick(() => {
                const tab = document.querySelector('.ts-view-btn[aria-current="page"]');
                const bar = tab?.parentElement;
                if (!bar || bar.scrollWidth <= bar.clientWidth) return;
                const left = tab.offsetLeft - bar.offsetLeft;
                if (left < bar.scrollLeft || left + tab.offsetWidth > bar.scrollLeft + bar.clientWidth) bar.scrollLeft = left - 8;
            });
        },

        // ─── Sorting ──────────────────────────────────────
        /** A column head: its column first, and the other way round when it is already. */
        sortBy(name, col) {
            const [current, dir] = this.pageSort[name];
            this.setSort(name, col, current === col && dir === 'desc' ? 'asc' : 'desc');
        },

        /** The one place a table's order changes (column heads, summary figures): kept in the URL. */
        setSort(name, col, dir = 'desc') {
            this.pageSort[name] = [col, dir];
            this._pushUrl();
            // Only part of the list is here: the rows that come first in the new order are asked for.
            if (this.pageCut(name)) this.loadPage(name);
        },

        /** Whether the server sent only the first rows of the list (Queries: 100 patterns). */
        pageCut(name) {
            const d = this.pages[name].data;
            return name === 'queries' && !!d && d.summary.patterns > d.queries.length;
        },

        ariaSort(name, col) {
            const [current, dir] = this.pageSort[name];
            return current === col ? (dir === 'desc' ? 'descending' : 'ascending') : 'none';
        },

        /** A copy of rows in the page's order. Missing figures (no wait measured) sort last. */
        sortedRows(name, rows) {
            const [col, dir] = this.pageSort[name];
            const sign  = dir === 'asc' ? -1 : 1;
            const key   = col === 'attention' ? (r) => [r.failed, r.timed_out, r.retried, r.attempts] : (r) => [r[col]];
            const cmp   = (a, b) => {
                for (let i = 0; i < a.length; i++) {
                    if (a[i] === b[i]) continue;
                    if (a[i] == null) return 1;
                    if (b[i] == null) return -1;
                    return (a[i] < b[i] ? 1 : -1) * sign;
                }
                return 0;
            };
            return [...(rows || [])].sort((x, y) => cmp(key(x), key(y)));
        },

        // ─── Keyboard: j / k move between rows, Enter opens, Esc closes ──────
        moveRowFocus(step) {
            const rows = [...document.querySelectorAll('[data-nav-row]')].filter(r => r.offsetParent !== null);
            if (!rows.length) return;
            const at   = rows.indexOf(document.activeElement);
            const next = rows[at === -1 ? (step > 0 ? 0 : rows.length - 1) : Math.min(rows.length - 1, Math.max(0, at + step))];
            next.focus();
            next.scrollIntoView({ block: 'nearest' });
        },

        closePageRow(view) {
            if (view === 'jobs' && this.jobsSelected) this.selectJob(null);
            if (view === 'releases' && this.releaseOpen) this.toggleRelease(null);
        },

        // ─── Explore, from a page: the evidence behind a row, and the way back ──
        /** ctx: label and detail (what the bar says), back (the page to return to), filters, query, entry (a timeline to open). */
        openInExplore(ctx) {
            const saved = this.exploreContext ? this.exploreContext.saved : { query: this.query, filters: { ...this.filters } };
            this.query = ctx.query || '';
            for (const k of Object.keys(this.filters)) this.filters[k] = k === 'limit' ? '50' : '';
            Object.assign(this.filters, ctx.filters || {});
            this.exploreContext = { label: ctx.label, detail: ctx.detail || '', back: ctx.back, saved, applied: this._exploreKey() };
            this.view          = 'explore';
            this.selectedEntry = null;
            // A new step first: search() rewrites the current one, which is the page Back returns to.
            this._pushUrl(true);
            this.search();
            if (ctx.entry) this.pendingTimeline = { entry: ctx.entry, token: this.searchToken };
        },

        /** Back to the page it came from, or (stay) Explore as it was before. Either way the earlier search returns. */
        leaveExploreContext(stay = false) {
            const ctx = this.exploreContext;
            if (!ctx) return;
            this.exploreContext = null;
            this.query = ctx.saved.query;
            Object.assign(this.filters, ctx.saved.filters);
            if (stay) {
                this._pushUrl(true);
                this.search();
            } else {
                this.setView(ctx.back);
                this.search();   // Explore as it was, for when they come back to it
            }
        },

        /** The bar belongs to its step in the browser's history: Back, Forward and a reload bring it back with the step. */
        _restoreExploreContext(state) {
            const ctx   = this.view === 'explore' ? state?.exploreContext : null;
            const whole = ctx && typeof ctx.label === 'string' && typeof ctx.back === 'string' && ctx.saved && typeof ctx.saved.filters === 'object';
            this.exploreContext = whole ? { ...ctx, applied: this._exploreKey() } : null;
        },

        _exploreKey() {
            return JSON.stringify([this.query, this.filters]);
        },

        /** The context bar describes one search: changing it by hand ends it. */
        _checkExploreContext() {
            if (this.exploreContext && this.exploreContext.applied !== this._exploreKey()) this.exploreContext = null;
        },

        // ─── Formatting shared by the pages ───────────────
        /** Whole percentages; under 1% is "<1%", so a rare failure is not rounded away. */
        pct(value) {
            if (value == null) return '—';
            if (value > 0 && value < 1) return '<1%';
            return `${Math.round(value)}%`;
        },

        /** A clock time, with the date when not today. */
        clockTime(iso) {
            if (!iso) return '—';
            const d = new Date(iso), today = new Date().toDateString() === d.toDateString();
            const time = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            return today ? time : `${d.toLocaleDateString([], { month: 'short', day: 'numeric' })} ${time}`;
        },

        /** An hour bucket ("which hour it last failed in"), as "14:00", "yesterday 09:00" or a date. */
        hourLabel(iso) {
            if (!iso) return '—';
            const d = new Date(iso), now = new Date();
            const end = new Date(d.getTime() + 3600 * 1000);
            const fmt = (t) => t.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            const hh = `${fmt(d)}–${fmt(end)}`;
            if (d.toDateString() === now.toDateString()) return d.getHours() === now.getHours() ? 'this hour' : hh;
            const y = new Date(now); y.setDate(now.getDate() - 1);
            return d.toDateString() === y.toDateString() ? `yesterday ${hh}` : `${d.toLocaleDateString([], { month: 'short', day: 'numeric' })} ${hh}`;
        },

        /** A wait: "—" when none applies (a sync job), "<1 ms" when measured as nothing. */
        waitMs(ms, sync = false) {
            if (ms == null) return sync ? '— sync' : '—';
            return ms < 1 ? '<1 ms' : this.perfMs(ms);
        },

        /** A time that is often under a millisecond (a query): "<1 ms" rather than "0 ms". */
        fastMs(ms) {
            if (ms == null) return '—';
            return ms < 1 ? '<1 ms' : this.perfMs(ms);
        },

        plural(n, one, many) {
            return `${this.compactNumber(n || 0)} ${n === 1 ? one : (many || one + 's')}`;
        },

        shortClass(name) {
            return (name || '').split('\\').pop();
        },

        async loadBadges() {
            try {
                const res = await fetch(`${LENS_PREFIX}/badges`, { headers: { Accept: 'application/json' } });
                if (res.ok) {
                    this.badges = await res.json();
                    this.showCurrentTab();
                }
            } catch (e) {
                // The counts wait for the next poll.
            }
        },
        // ─── Jobs page ─────────────────────────────────────
        // Its numbers load through loadPage('jobs'); a job's runs open under its row.
        jobsSelected:   null,   // { name, connection, queue } of the open row
        jobRuns:        { items: [], jobs: 0, loading: false, error: '' },
        jobRunsRequest: null,
        jobRunsFailedOnly: false,   // list the job's failures for good, not its latest attempts
        jobsColumns: [
            // [key, label, what it means, group, wide-only]
            ['attempts',       'Attempts',    'Attempts in the period, retries included',                    '',     false],
            ['failed',         'Failed',      'Jobs that failed for good: their last attempt failed',         '',     false],
            ['retried',        'Retried',     'Attempts released to be tried again, or that timed out',      '',     false],
            ['last_failed_at', 'Last failed', 'The hour of the latest failure for good',                     '',     true],
            ['p50',            'p50',         'Half the attempts ran faster than this',                      'run',  true],
            ['p95',            'p95',         '95% of attempts ran faster than this',                        'run',  false],
            ['max_ms',         'Slowest',     'The slowest attempt',                                         'run',  true],
            ['wait_p50',       'p50',         'Half the jobs waited on the queue less than this',            'wait', true],
            ['wait_p95',       'p95',         '95% of jobs waited on the queue less than this',              'wait', true],
        ],

        jobKey(j) {
            return j ? `${j.name}|${j.connection}|${j.queue}` : '';
        },

        isJobOpen(j) {
            return this.jobKey(j) === this.jobKey(this.jobsSelected);
        },

        /** Click a job to list its runs under it; click it again (or Esc) to put them away. */
        selectJob(j) {
            this.jobsSelected = j && !this.isJobOpen(j) ? { name: j.name, connection: j.connection, queue: j.queue } : null;
            this.jobRuns = { items: [], jobs: 0, loading: false, error: '' };
            this.jobRunsFailedOnly = false;
            if (this.jobsSelected) this.loadJobRuns();
            this._pushUrl(true);
        },

        async loadJobRuns() {
            this.jobRunsRequest?.abort();
            if (!this.jobsSelected) return;
            const request = new AbortController();
            this.jobRunsRequest = request;
            this.jobRuns.loading = true;
            this.jobRuns.error   = '';
            const { name, connection, queue } = this.jobsSelected;
            const params = new URLSearchParams({ name, hours: this.pageHours.jobs });
            if (connection) params.set('connection', connection);
            if (queue) params.set('queue', queue);
            if (this.jobRunsFailedOnly) params.set('outcome', 'failed');
            try {
                const res = await fetch(`${LENS_PREFIX}/jobs/runs?${params}`, { signal: request.signal, headers: { Accept: 'application/json' } });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                const data = await res.json();
                if (!request.signal.aborted) this.jobRuns = { items: data.runs || [], jobs: data.jobs || 0, loading: false, error: '' };
            } catch (e) {
                if (!request.signal.aborted) this.jobRuns = { ...this.jobRuns, loading: false, error: e instanceof TypeError ? 'the server did not answer' : e.message };
            }
        },

        /** The Failed count leads here: the failures themselves, however many attempts came after. */
        setJobRunsFailedOnly(on) {
            this.jobRunsFailedOnly = on;
            this.loadJobRuns();
            this._pushUrl();
        },

        /** `pending` is Telescope's word for a job that has not finished: queued, or queued again after a release. */
        jobOutcomeLabel(outcome) {
            return { processed: 'Done', failed: 'Failed', released: 'Released', timed_out: 'Timed out' }[outcome] || 'Queued';
        },

        /** The issue chip of a run that threw: new, came back, or known. */
        runIssueLabel(issue) {
            if (!issue) return '';
            if (issue.status === 'resolved') return `#${issue.id} · resolved`;
            if (issue.status === 'ignored') return `#${issue.id} · ignored`;
            const since = new Date(Date.now() - this.pageHours.jobs * 3600 * 1000).toISOString();
            if (issue.regressed_at && issue.regressed_at >= since) return `#${issue.id} · came back`;
            return issue.first_seen_at && issue.first_seen_at >= since ? `#${issue.id} · new` : `#${issue.id}`;
        },

        openIssue(id) {
            this.pendingIssueId = id;
            this.issueStatus    = 'all';
            this.setView('issues');
            this.loadIssues();
        },

        /** Open the attempt in Explore, on its timeline, with the way back to this job. */
        openJobRun(r) {
            if (!r || !r.entry) return;
            const name = this.shortClass(this.jobsSelected?.name || r.entry?.content?.name);
            this.openInExplore({
                label:  `Attempt ${r.attempt} of ${name}`,
                detail: `${this.jobOutcomeLabel(r.outcome)} · ${this.clockTime(r.started_at)}`,
                back:   'jobs',
                filters: { batch_id: r.entry.run_batch_id },
                entry:  r.entry,
            });
        },
        // ─── Overview, Releases, Outbound HTTP, Queries, Alerts ─────────────
        // Their numbers load through loadPage(); here is what each row says and opens.

        /** What needs attention, one group per kind of problem, each row opening its evidence. */
        overviewGroups() {
            const a = this.pages.overview.data?.attention || {};
            const groups = [];
            const add = (key, title, tone, more, rows) => a[key] && groups.push({ key, title, tone, count: a[key].count, more, rows: a[key].rows.map(rows) });

            add('new_issues', 'New issues', 'danger', ['Issues', () => this.setView('issues')], (i) => ({
                main: `<b>${this.escapeHtml(i.short_class)}</b> ${this.escapeHtml(i.message)}`,
                sub: [i.culprit, `first seen ${this.relativeTime(i.at)}`].filter(Boolean).join(' · '),
                fig: this.plural(i.occurrences, 'event'), danger: true, open: () => this.openIssue(i.id),
            }));
            add('regressed_issues', 'Came back after being resolved', 'danger', ['Issues', () => this.setView('issues')], (i) => ({
                main: `<b>${this.escapeHtml(i.short_class)}</b> ${this.escapeHtml(i.message)}`,
                sub: [i.culprit, `back ${this.relativeTime(i.at)}`].filter(Boolean).join(' · '),
                fig: this.plural(i.occurrences, 'event'), danger: true, open: () => this.openIssue(i.id),
            }));
            add('failing_jobs', 'Jobs failing', 'danger', ['Jobs', () => this.setView('jobs')], (j) => ({
                main: `<b>${this.escapeHtml(this.shortClass(j.name))}</b>`,
                sub: [j.connection === 'sync' ? 'sync' : `${j.connection} · ${j.queue}`, j.timed_out ? `${j.timed_out} timed out` : '', j.last_failed_at ? `last failed ${this.hourLabel(j.last_failed_at)}` : ''].filter(Boolean).join(' · '),
                fig: j.failed ? `${j.failed} failed · ${this.pct(j.failure_rate)}` : `${j.timed_out} timed out`, danger: true, open: () => this.openJob(j),
            }));
            add('scheduled_tasks', 'Scheduled tasks failing or not running', 'danger', ['Performance', () => this.setView('performance')], (t) => ({
                main: `<b>${this.escapeHtml(t.label)}</b>`,
                sub: [t.expression, t.last_error].filter(Boolean).join(' · '),
                fig: t.state === 'missed' ? 'did not run' : `failed ${t.failures_in_row}× in a row`, danger: true, open: () => this.setView('performance'),
            }));
            add('failing_routes', 'Routes answering 5xx', 'danger', ['Performance', () => this.setView('performance')], (r) => ({
                main: `<b>${this.escapeHtml(r.method)}</b> ${this.escapeHtml(r.route)}`,
                sub: `${this.plural(r.count, 'request')} · p95 ${this.perfMs(r.p95)}`,
                fig: `${this.pct(r.error_rate)} errors`, danger: true, open: () => this.openPerfRoute(r),
            }));
            add('slow_routes', 'Routes slower than the slow-request threshold', 'warn', ['Performance', () => this.setView('performance')], (r) => ({
                main: `<b>${this.escapeHtml(r.method)}</b> ${this.escapeHtml(r.route)}`,
                sub: `${this.plural(r.count, 'request')} · slowest ${this.perfMs(r.max_ms)}`,
                fig: `p95 ${this.perfMs(r.p95)}`, open: () => this.openPerfRoute(r),
            }));
            add('failing_hosts', 'Outgoing calls failing', 'danger', ['Outbound HTTP', () => this.setView('http')], (h) => ({
                main: `<b>${this.escapeHtml(h.host)}</b>`,
                sub: `${this.plural(h.calls, 'call')}${h.last_failed_at ? ` · last failed ${this.hourLabel(h.last_failed_at)}` : ''}`,
                fig: `${h.failed} failed · ${this.pct(h.failure_rate)}`, danger: true, open: () => this.openHostCalls(h, 'overview'),
            }));
            add('failed_alerts', 'Alerts that did not get through', 'danger', ['Alerts', () => this.openFailedAlerts()], (s) => ({
                main: `<b>${this.escapeHtml(s.channel)}</b> ${this.escapeHtml(s.headline)}`,
                sub: s.error || '',
                fig: this.relativeTime(s.sent_at), danger: true, open: () => this.openFailedAlerts(),
            }));
            return groups;
        },

        overviewHeadline() {
            const n = this.overviewGroups().reduce((sum, g) => sum + g.count, 0);
            const period = { 1: 'the last hour', 24: 'the last 24 hours', 168: 'the last 7 days' }[this.pageHours.overview] || 'this period';
            return n ? `${this.plural(n, 'thing needs', 'things need')} attention in ${period}` : `Nothing needs attention in ${period}`;
        },

        escapeHtml(text) {
            return String(text ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
        },

        openJob(j) {
            this.jobsSelected = { name: j.name, connection: j.connection, queue: j.queue };
            this.jobRuns = { items: [], jobs: 0, loading: false, error: '' };
            this.setView('jobs');
        },

        openFailedAlerts() {
            this.alertsFailedOnly = true;
            this.setView('alerts');
        },

        // ─── Releases ─────────────────────────────────────
        releaseOpen:   null,   // "app|environment|version" of the open release
        releaseIssues: { new: [], regressed: [], loading: false, error: '' },

        releaseKey(r) {
            return r ? `${r.app}|${r.environment}|${r.version}` : '';
        },

        /** Click a release to list what it brought under it; click it again (or Esc) to put it away. */
        toggleRelease(r) {
            this.releaseOpen = r && this.releaseKey(r) !== this.releaseOpen ? this.releaseKey(r) : null;
            this.loadReleaseIssues();
            this._pushUrl(true);
        },

        /** The open release's issues. The release is looked up in the page's list, so a link's `release` names one of them or nothing. */
        async loadReleaseIssues() {
            const key = this.releaseOpen;
            const r   = key ? (this.pages.releases.data?.releases || []).find(x => this.releaseKey(x) === key) : null;
            this.releaseIssues = { new: [], regressed: [], loading: !!r, error: '' };
            // A link to a release the page no longer lists opens none.
            if (key && !r && this.pages.releases.data) this.releaseOpen = null;
            if (!r) return;
            try {
                const params = new URLSearchParams({ version: r.version, app: r.app || '', environment: r.environment || '' });
                const res = await fetch(`${LENS_PREFIX}/releases/issues?${params}`, { headers: { Accept: 'application/json' } });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                const data = await res.json();
                if (this.releaseOpen === key) this.releaseIssues = { new: data.new || [], regressed: data.regressed || [], loading: false, error: '' };
            } catch (e) {
                if (this.releaseOpen === key) this.releaseIssues = { new: [], regressed: [], loading: false, error: e instanceof TypeError ? 'the server did not answer' : e.message };
            }
        },

        openRelease(r) {
            this.releaseOpen = this.releaseKey(r);
            this.setView('releases');
        },

        // ─── Outbound HTTP and Queries: a row opens its entries in Explore ──
        httpColumns: [
            ['calls',          'Calls',       'Outgoing calls in the period',                         false],
            ['failed',         'Failed',      'Calls answered 5xx, or not answered at all',           false],
            ['client_errors',  '4xx',         'Calls answered 4xx: usually the caller\'s mistake',    true],
            ['last_failed_at', 'Last failed', 'The hour of the latest failed call',                   true],
            ['p50',            'p50',         'Half the calls were answered faster than this',        true],
            ['p95',            'p95',         '95% of the calls were answered faster than this',      false],
            ['max_ms',         'Slowest',     'The slowest answer',                                   true],
        ],

        openHostCalls(h, back = 'http') {
            this.openInExplore({
                label:   `Calls to ${h.host}`,
                detail:  `${this.plural(h.calls, 'call')} · ${h.failed} failed`,
                back,
                filters: { type: 'client_request', tag: `host:${h.host}` },
            });
        },

        queriesColumns: [
            ['total_ms',   'Total time', 'Time spent in this query, all executions together', false],
            ['executions', 'Executions', 'How many times it ran',                              false],
            ['per_run',    'Per run',    'Executions per request or job it ran in',            true],
            ['n_plus_one', 'N+1',        'Requests or jobs that ran it as an N+1',             false],
            ['p95',        'p95',        '95% of executions were faster than this',            true],
            ['max_ms',     'Slowest',    'The slowest execution',                              true],
        ],

        openQueryRuns(q) {
            if (!q.family_hash) return;
            this.openInExplore({
                label:   'Statements of one query',
                detail:  q.sql.length > 80 ? q.sql.slice(0, 80) + '…' : q.sql,
                back:    'queries',
                filters: { type: 'query', family_hash: q.family_hash },
            });
        },

        // ─── Alerts ───────────────────────────────────────
        setAlertsFailedOnly(on) {
            this.alertsFailedOnly = on;
            this.loadPage('alerts');
            this._pushUrl();
        },

        alertReason(reason) {
            return { new: 'New issue', regression: 'Regression', spike: 'Spike', users: 'Users affected', unresolved_for: 'Still unresolved', test: 'Test',
                'app.silent': 'App went silent', 'alerts.capped': 'Alert limit reached', digest: 'Digest' }[reason] || reason;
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

        // Returns the execution batch_id: a job's run row names its attempt's batch (run_batch_id);
        // a job's own row, its last run (content.updated_batch_id); anything else, its batch_id.
        execBatchId() {
            return this.selectedEntry?.run_batch_id || this.selectedEntry?.content?.updated_batch_id || this.selectedEntry?.batch_id;
        },
        // Returns true when the entry is an async job (has a different execution batch from dispatch).
        isAsyncJob() {
            const u = this.execBatchId();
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
         * Each entry's own measured duration on one scale (see js/waterfall): how long, never when.
         * Telescope stores times to the second, so no start offsets are known or inferred.
         */
        wfBars() {
            const t = this.timeline;
            if (!t) return {};
            // Cached outside the component's reactive state: writing to it while rendering would re-render forever.
            const cache = (window.__lensWaterfall ||= new WeakMap()), raw = window.Alpine?.raw ? window.Alpine.raw(t) : t;
            if (!cache.has(raw)) cache.set(raw, lensTimelineBars(t.entries, t.primary_uuid, t.duration_measured ? t.duration_ms : null));
            return cache.get(raw);
        },

        waterfallPos(item) {
            return this.wfBars()[item.uuid] || { state: 'missing', width: 0 };
        },

        /** Position in the listed order, from 1: what the timeline shows instead of a start time. */
        entryOrder(item) {
            return ((this.timeline && this.timeline.entries) || []).findIndex(e => e.uuid === item.uuid) + 1;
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
            this._untilAnswered(`/batches/${encodeURIComponent(batchId)}/ai-explain`)
            .then(({ ok, d }) => {
                if (this.timeline?.batch_id !== batchId) return;
                this.aiExplain = ok ? d : { available: false, reason: d.error || 'The assistant did not answer.' };
            })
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
        // ─── Helpers ───────────────────────────────────────
        // A mail entry's addresses: Telescope writes each field as { address: name }; older
        // shapes listed { address, name } or plain addresses. withNames gives "Name <address>".
        mailAddresses(field, withNames = false) {
            if (!field) return [];
            if (typeof field === 'string') return [field];
            const pairs = Array.isArray(field)
                ? field.map(f => typeof f === 'string' ? [f, null] : [f.address, f.name])
                : Object.entries(field);
            return pairs.filter(([a]) => a).map(([a, n]) => withNames && n ? `${n} <${a}>` : a);
        },

        // A job with several attempts has a row per run, all with the job's uuid.
        rowKey(entry) {
            return entry.run_batch_id ? `${entry.uuid}@${entry.run_batch_id}` : entry.uuid;
        },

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
                case 'span':           return c.name || 'Span';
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
                    return c.receivers ? `to ${c.receivers}` : this.mailAddresses(c.to).join(', ').substring(0, 60);
                case 'notification':
                    return c.channel || '';
                case 'view':
                    return c.name || '';
                case 'span':
                    return this.spanSub(c);
                default:
                    return '';
            }
        },

        /** "420ms · failed: StripeException" — what ran inside is on the timeline toggle. */
        spanSub(c) {
            return [
                c.duration != null ? fmtMs(c.duration) : null,
                c.status === 'error' ? `failed: ${String(c.exception || 'error').split('\\').pop()}` : null,
            ].filter(Boolean).join(' · ');
        },

        // ─── Batch card helpers ────────────────────────────────
        /** A job row's outcome: of the attempt it stands for, or of the job. Null when not a job. */
        jobOutcome(entry) {
            if (entry.type !== 'job') return null;
            const c = entry.content || {};
            // An attempt past the 10th is kept only while it is the latest (JobContent::LAST_ATTEMPT).
            const last    = c.lens_attempt_last?.attempt === entry.run_attempt ? c.lens_attempt_last : null;
            const outcome = (entry.run_attempt ? (c[`lens_attempt_${entry.run_attempt}`] || last)?.outcome : null) || c.status;
            return outcome ? { key: outcome === 'pending' ? 'queued' : outcome, label: this.jobOutcomeLabel(outcome) } : null;
        },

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
                case 'job': {
                    // How the attempt ended is its pill (jobOutcome); here, where it ran and which try it was.
                    const attempt = entry.run_attempt ?? c.attempt;
                    return [
                        c.connection === 'sync' ? 'sync' : [c.connection, c.queue || 'default'].filter(Boolean).join(' · '),
                        attempt != null ? `attempt ${attempt}${c.tries ? ` of ${c.tries}` : ''}` : null,
                    ].filter(Boolean).join(' · ');
                }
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
                case 'span':
                    return [c.status === 'error' ? 'FAILED' : null, c.duration != null ? fmtMs(c.duration) : null].filter(Boolean).join(' ');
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
         * Split origin metadata into granular parts for color-coded rendering:
         *   classname  = "OrderController"   — indigo
         *   method     = "store"             — sky/cyan
         *   line       = "42"               — amber
         *   file       = "app/.../X.php"    — muted secondary
         * Also returns legacy `primary` for use in title attributes.
         */
        originParts(origin) {
            if (!origin) return { classname: '', method: '', line: '', file: '', primary: '' };
            const file = (origin.file || '').replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
            const line = origin.line ? String(origin.line) : '';
            const classname = origin.class ? String(origin.class).split('\\').pop() : '';
            const method = origin.function || '';
            // Derive classname from filename as fallback when no class info
            let derived = classname;
            if (!classname && !method) {
                const m = file.match(/([A-Za-z0-9_]+)\.php$/);
                if (m) derived = m[1];
            }
            // Legacy primary string for title/tooltip
            let primary = '';
            if (classname && method) primary = `${classname}@${method}`;
            else if (method) primary = `${method}()`;
            else primary = derived;
            return { classname: classname || derived, method, line, file, primary };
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

        /** The page shows everything itself: there is no other dashboard. */
        telescopeDetailUrl() {
            return null;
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
                        { key: 'Attempt',    val: c.attempt },
                        { key: 'Tries',      val: c.tries },
                        { key: 'Timeout',    val: c.timeout },
                    ]);
                    // Telescope writes the failure as { message, trace, line, line_preview }.
                    if (c.exception) kv('Failure', [{ key: 'Error', val: c.exception.message ?? c.exception }]);
                    if (c.data) code('Data', c.data);
                    break;

                case 'event':
                    kv('Event', [{ key: 'Name', val: c.name }]);
                    if ((c.payload ?? c.data) != null) code('Payload', c.payload ?? c.data);
                    if (c.listeners?.length)   code('Listeners', c.listeners.map(l => l?.name ? `${l.name}${l.queued ? ' (queued)' : ''}` : l));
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
                        { key: 'Mailable', val: c.mailable },
                        { key: 'Receivers', val: c.receivers },
                        { key: 'Took',    val: c.duration ? fmtMs(c.duration) : null },
                        { key: 'Subject', val: c.subject },
                        { key: 'Mailer',  val: c.mailer },
                        { key: 'From',    val: this.mailAddresses(c.from, true).join(', ') || null },
                        { key: 'To',      val: this.mailAddresses(c.to, true).join(', ') || null },
                        { key: 'Cc',      val: this.mailAddresses(c.cc, true).join(', ') || null },
                        { key: 'Bcc',     val: this.mailAddresses(c.bcc, true).join(', ') || null },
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

                case 'span':
                    kv('Span', [
                        { key: 'Name',      val: c.name },
                        { key: 'Duration',  val: c.duration != null ? fmtMs(c.duration) : null },
                        { key: 'Status',    val: c.status === 'error' ? 'Failed' : 'OK' },
                        { key: 'Exception', val: c.exception },
                        { key: 'Inside',    val: Array.isArray(c.children) ? `${c.children.length} entries` : null },
                    ]);
                    if (c.attributes && Object.keys(c.attributes).length) code('Attributes', c.attributes);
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
    }));
});
