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
