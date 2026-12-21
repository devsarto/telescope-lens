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
