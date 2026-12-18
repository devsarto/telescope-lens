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
            const entry = this.entries.find(e => e.uuid === pending.uuid);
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
        _pushUrl() {
            const params = new URLSearchParams();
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
            if (this.query) params.set('q', this.query);
            if (this.semanticMode) params.set('ai', '1');
            for (const [k, v] of Object.entries(this.filters)) {
                if (v && v !== '' && !(k === 'limit' && v === '50')) params.set(k, v);
            }
            const qs = params.toString();
            const url = qs ? `?${qs}` : window.location.pathname;
            window.history.replaceState({}, '', url);
        },

        _restoreFromUrl() {
            const params = new URLSearchParams(window.location.search);
            this.view = (['issues', 'performance'].includes(params.get('view')) && this.issuesEnabled) ? params.get('view') : 'explore';
            if (['unresolved', 'resolved', 'ignored', 'all'].includes(params.get('issue_status'))) this.issueStatus = params.get('issue_status');
            // The route selected on Performance: only what a route can look like is taken from a link.
            const perfMethod = params.get('perf_method') || '', perfRoute = params.get('perf_route') || '';
            this.perfRoute = this.view === 'performance' && /^[A-Z]+$/.test(perfMethod) && perfRoute.startsWith('/') ? { method: perfMethod, route: perfRoute } : null;
            // An alert links to ?view=issues&issue=<id>; open it whatever its status is.
            if (/^\d+$/.test(params.get('issue') || '')) {
                this.pendingIssueId = parseInt(params.get('issue'), 10);
                if (!params.has('issue_status')) this.issueStatus = 'all';
            }
            if (params.has('q'))           this.query = params.get('q');
            if (params.get('ai') === '1')  this.semanticMode = true;
            for (const k of Object.keys(this.filters)) {
                if (params.has(k)) this.filters[k] = params.get(k);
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
