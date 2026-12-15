        // ─── Performance view ──────────────────────────────
        perf:        { enabled: false, routes: [], cron: [] },
        perfHours:   24,
        perfSort:    'p95',
        perfLoading: false,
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
            this.perfLoading = true;
            try {
                const res = await fetch(`${LENS_PREFIX}/performance?hours=${this.perfHours}&sort=${this.perfSort}`, { headers: { Accept: 'application/json' } });
                if (res.ok) {
                    const data = await res.json();
                    this.perf = { enabled: data.enabled, routes: data.routes || [], cron: data.cron || [] };
                    this._sortPerf();
                }
            } catch (e) {
                // Leave the last numbers on screen.
            } finally {
                this.perfLoading = false;
            }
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
