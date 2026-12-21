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
