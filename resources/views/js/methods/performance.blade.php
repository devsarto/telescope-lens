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
        perfSlowMs:  {{ (int) config('telescope-lens.performance.slow_request_ms', 3000) ?: 3000 }},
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

        /** Says what the list is: a sample Telescope kept, not every request the chart counted. */
        perfRequestsNote() {
            const r = this.perfRequests;
            if (!r.items.length) return '';
            const kind  = r.order === 'errors' ? 'failed requests' : 'requests';
            const first = { slowest: 'slowest first', recent: 'latest first', errors: 'latest first' }[r.order];
            const pool  = r.scanned_all ? `${r.matched} ${kind}` : `the latest ${r.matched} ${kind}`;
            return r.items.length === r.matched && r.scanned_all
                ? `All ${pool} Telescope kept in this period, ${first}.`
                : `${r.items.length} of ${pool} Telescope kept in this period, ${first}.`;
        },

        perfRequestsEmpty() {
            if (this.perfRequests.order === 'errors') return 'No failed (5xx) request on this route in this period.';
            return 'Telescope holds no request of this route in this period. Its filters may leave successful requests out, '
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
