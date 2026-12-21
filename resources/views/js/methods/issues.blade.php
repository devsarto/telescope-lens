        // ─── Issues view ───────────────────────────────────
        view:                 'explore',     // 'explore' | 'issues'
        issuesEnabled:        ISSUES_ENABLED,
        issues:               [],
        issueCounts:          { unresolved: 0, resolved: 0, ignored: 0 },
        issuesTotal:          0,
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
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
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
                this.issueNotice = `Merged ${d.merged} issue${d.merged === 1 ? '' : 's'} into this one.`;
                this._refreshActivity(id);
            });
        },

        unmergeIssue(fingerprint) {
            this._issueAction('/unmerge', { fingerprint }, (d, id) => this._applyIssue(d, id));
        },

        createTicket(target) {
            this._issueAction('/ticket', { target }, (d, id) => {
                this.selectedIssue = { ...this.selectedIssue, external_url: d.url };
                this._refreshActivity(id);
                window.open(d.url, '_blank', 'noopener');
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
                case 'linked':     return `opened a ${d.target === 'jira' ? 'Jira ticket' : 'GitHub issue'}`;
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

        analyseIssue(refresh = false) {
            if (!this.selectedIssue || this.issueAnalysisLoading) return;
            const id = this.selectedIssue.id;
            this.issueAnalysisLoading = true;
            this.issueAnalysisNote    = '';

            this._post(`/issues/${id}/analyse${refresh ? '?refresh=1' : ''}`)
                .then(r => r.json().then(d => ({ ok: r.ok, d })))
                .then(({ ok, d }) => {
                    this.issueAnalysisLoading = false;
                    if (this.selectedIssue?.id !== id) return;
                    if (!ok || !d.available) {
                        this.issueAnalysisNote = d.reason || d.error || d.message || 'AI analysis is not available.';
                        return;
                    }
                    this.selectedIssue = { ...this.selectedIssue, ai_analysis: d.analysis, ai_analysed_at: d.analysed_at, has_analysis: true };
                })
                .catch(() => { this.issueAnalysisLoading = false; this.issueAnalysisNote = 'AI analysis request failed.'; });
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
