        // ─── Performance view ──────────────────────────────
        perf:        { enabled: false, routes: [], cron: [] },
        perfHours:   24,
        perfSort:    'p95',
        perfLoading: false,
        perfViewRequest: null,
        perfSeriesRequest: null,
        perfSeries:  { step_hours: 1, points: [] },
        perfRoute:   null,
        perfHover:   { chart: '', i: -1 },
        perfSlowMs:  {{ (int) config('telescope-lens.performance.slow_request_ms', 3000) ?: 3000 }},
        perfColumns: [
            ['count', 'Requests', 'Requests in the period'],
            ['rpm', 'Per min', 'Requests per minute'],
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
                    this.perf = { enabled: data.enabled, routes: data.routes || [], cron: data.cron || [] };
                    this._sortPerf();
                }
            } catch (e) {
                // Leave the last numbers on screen.
            } finally {
                await series;
                if (!request.signal.aborted) this.perfLoading = false;
            }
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
