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
        pendingIssueId:       null,
        _issuesRequest:       0,
        _issueRequest:        0,

        setView(view) {
            if (view === 'issues' && !this.issuesEnabled) return;
            this.view = view;
            if (view === 'issues' && this.issues.length === 0 && !this.issuesLoading) this.loadIssues();
            this._pushUrl();
        },

        _issueParams(page) {
            const params = new URLSearchParams({ status: this.issueStatus, sort: this.issueSort, page, per_page: 25 });
            if (this.issueQuery) params.set('q', this.issueQuery);
            return params;
        },

        loadIssues() {
            this.issuesLoading = true;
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

        selectIssue(id) {
            this.issueLoading      = true;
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

        _post(path, body = {}) {
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            return fetch(`${LENS_PREFIX}${path}`, {
                method:      'POST',
                credentials: 'same-origin',
                headers:     { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
                body:        JSON.stringify(body),
            });
        },

        changeIssueStatus(status) {
            if (!this.selectedIssue || this.issueBusy) return;
            const id = this.selectedIssue.id;
            this.issueBusy = true;

            this._post(`/issues/${id}/status`, { status })
                .then(r => r.json().then(d => ({ ok: r.ok, d })))
                .then(({ ok, d }) => {
                    this.issueBusy = false;
                    if (!ok) { this.issueAnalysisNote = d.error || d.message || 'Could not update the issue.'; return; }

                    this.selectedIssue = { ...this.selectedIssue, ...d };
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
            if (issue.status === 'resolved') badges.push({ label: 'Resolved', cls: 'ok' });
            if (issue.status === 'ignored')  badges.push({ label: 'Ignored',  cls: 'muted' });
            if (issue.is_regression)         badges.push({ label: 'Regression', cls: 'danger' });
            else if (issue.is_new && issue.status === 'unresolved') badges.push({ label: 'New', cls: 'accent' });
            return badges;
        },

        issueLocation(issue) {
            if (!issue.file) return '';
            return issue.file + (issue.line ? ':' + issue.line : '');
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
