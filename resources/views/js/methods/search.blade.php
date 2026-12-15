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
            this.loading       = true;
            this.hasMore       = false;
            this.lastSequence  = null;
            this.entries       = [];
            this.selectedEntry = null;
            this.batchTree     = null;
            this.timeline      = null;

            const params   = this._buildParams();
            const endpoint = (this.semanticMode && this.query) ? '/search' : '/entries';
            fetch(`${LENS_PREFIX}${endpoint}?${params}`)
                .then(r => r.json())
                .then(d => {
                    this.entries    = d.entries || [];
                    this.resultType = d.type || '';
                    this.loading    = false;
                    this._updatePagination(d);
                    this._pushUrl();
                })
                .catch(() => { this.loading = false; });
        },

        loadMore() {
            if (this.loadingMore || !this.lastSequence) return;
            this.loadingMore = true;

            const params   = this._buildParams(this.lastSequence);
            const endpoint = (this.semanticMode && this.query) ? '/search' : '/entries';
            fetch(`${LENS_PREFIX}${endpoint}?${params}`)
                .then(r => r.json())
                .then(d => {
                    const more   = d.entries || [];
                    this.entries = [...this.entries, ...more];
                    this.loadingMore = false;
                    this._updatePagination(d);
                })
                .catch(() => { this.loadingMore = false; });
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
            if (this.view === 'performance') params.set('view', 'performance');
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
