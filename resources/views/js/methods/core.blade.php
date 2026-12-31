        // ─── State ────────────────────────────────────────
        query:        '',
        semanticMode: false,
        aiAvailable:  AI_AVAILABLE,
        darkMode:     false,
        loading:      false,
        loadingMore:  false,
        hasMore:      false,
        lastSequence: null,
        entries:      [],
        resultType:   '',
        searchError:  '',
        searchToken:  0,
        _typesToken:  0,
        types:        [],

        filters: {
            type:           '',
            date_from:      '',
            date_to:        '',
            time_range:     '',
            user_id:        '',
            tag:            '',
            status:         '',
            method:         '',
            log_level:      '',
            batch_id:       '',
            family_hash:    '',
            limit:          '50',
        },

        // ─── Detail panel ──────────────────────────────────
        selectedEntry:       null,
        detailTab:           'entry',
        batchTree:           null,
        batchTreeLoading:    false,
        openTreeSections:    [],
        expandedTreeRows:    [],
        timeline:            null,
        timelineLoading:     false,
        timelineIssues:      [],
        timelineOrder:       'asc',
        expandedTimelineRows:[],
        collapsedSpans:      [],
        pendingJumpUuid:     null,
        pendingTimeline:     null,   // { uuid or entry, token }: open its timeline when that search lands (Performance → request, Jobs → run)
        perfPanelOpen:       false,
        aiExplain:           null,
        aiExplainLoading:    false,
        aiExplainAvailable:  true,
        expandedStacks:      [],
        entryStackExpanded:  false,
        showRawEntry:        false,
        similarBatches:      [],
        similarLoading:      false,
        similarLoaded:       false,

        // ─── Resize state ──────────────────────────────────
        isResizing:       false,
        resizeRef:        'detailPanel',
        startX:           0,
        startWidth:       0,

        // ─── Init ──────────────────────────────────────────
        init() {
            this.darkMode = localStorage.getItem('ts-dark-mode') === '1';
            this._restoreFromUrl();
            this._restoreExploreContext(window.history.state);
            this.search();   // loads the type counts too
            if (this.view === 'issues') this.loadIssues(); else this.loadIssueCounts();
            if (this.view !== 'issues') this.loadView(this.view);
            if (this.issuesEnabled) this.loadBadges();
            this.startIssuePolling();
            this.$nextTick(() => this.$refs.searchInput && this.$refs.searchInput.focus());

            document.addEventListener('mousemove', (e) => this.onResize(e));
            document.addEventListener('mouseup', () => this.endResize());
            document.addEventListener('mouseleave', () => this.endResize());

            // Keyboard shortcuts
            document.addEventListener('keydown', (e) => {
                const tag = (e.target?.tagName || '').toLowerCase();
                const isInput = tag === 'input' || tag === 'textarea' || tag === 'select';

                // / — focus search
                if (e.key === '/' && !isInput && !e.metaKey && !e.ctrlKey) {
                    e.preventDefault();
                    const input = this.view === 'issues' ? this.$refs.issueSearchInput : this.$refs.searchInput;
                    input && input.focus();
                }
                // On a report page: j / k move between rows, Enter opens one, Esc closes what is open.
                if (this.reportViews.includes(this.view)) {
                    if (isInput || e.metaKey || e.ctrlKey || e.altKey) { if (e.key === 'Escape' && isInput) e.target.blur(); return; }
                    if (e.key === 'Escape') this.closePageRow(this.view);
                    if (e.key === 'j' || e.key === 'k') { e.preventDefault(); this.moveRowFocus(e.key === 'j' ? 1 : -1); }
                    return;
                }
                // Escape — close detail / blur search
                if (e.key === 'Escape') {
                    if (isInput) { e.target.blur(); return; }
                    if (this.view === 'issues') { this.closeIssue(); return; }
                    this.selectedEntry = null;
                }
                // j / k in the Issues view — next / previous issue
                if (this.view === 'issues') {
                    if ((e.key === 'j' || e.key === 'k') && !isInput && !e.metaKey && !e.ctrlKey) {
                        e.preventDefault();
                        const idx  = this.issues.findIndex(i => i.id === this.selectedIssue?.id);
                        const next = this.issues[idx + (e.key === 'j' ? 1 : -1)];
                        if (next) this.selectIssue(next.id);
                    }
                    return;
                }
                // j — next entry
                if (e.key === 'j' && !isInput) {
                    e.preventDefault();
                    const idx = this.entries.findIndex(en => en.uuid === this.selectedEntry?.uuid);
                    const next = this.entries[idx + 1];
                    if (next) this.selectEntry(next);
                }
                // k — previous entry
                if (e.key === 'k' && !isInput) {
                    e.preventDefault();
                    const idx = this.entries.findIndex(en => en.uuid === this.selectedEntry?.uuid);
                    const prev = this.entries[idx - 1];
                    if (prev) this.selectEntry(prev);
                }
            });

            // Restore URL state on browser back/forward
            window.addEventListener('popstate', (e) => {
                this._restoreFromUrl();
                this._restoreExploreContext(e.state);
                this.search();
                if (this.view === 'issues') this.loadIssues(); else this.loadView(this.view);
            });
        },

        // ─── Dark mode ─────────────────────────────────────
        toggleDark() {
            this.darkMode = !this.darkMode;
            localStorage.setItem('ts-dark-mode', this.darkMode ? '1' : '0');
        },

        // ─── Resize methods ────────────────────────────────
        startResize(e, ref = 'detailPanel') {
            e.preventDefault();
            this.isResizing = true;
            this.resizeRef  = ref;
            this.startX = e.clientX;
            const panel = this.$refs[ref];
            this.startWidth = panel ? panel.offsetWidth : Math.round(window.innerWidth * 0.4);
            document.body.style.userSelect = 'none';
            document.body.style.cursor = 'col-resize';
        },

        onResize(e) {
            if (!this.isResizing) return;
            e.preventDefault();
            const delta = e.clientX - this.startX;
            const panel = this.$refs[this.resizeRef];
            if (!panel) return;
            
            const newWidth = Math.max(300, Math.min(this.startWidth - delta, window.innerWidth - 200));
            panel.style.width = newWidth + 'px';
            panel.style.maxWidth = newWidth + 'px';
        },

        endResize() {
            if (this.isResizing) {
                document.body.style.userSelect = '';
                document.body.style.cursor = '';
            }
            this.isResizing = false;
        },

        // ─── Types ─────────────────────────────────────────
        loadTypes() {
            const ORDER = [
                'request', 'exception', 'job', 'command',
                'mail', 'notification', 'schedule', 'event', 'client_request',
            ];

            // Counted under the filters every type shares, so "exception (12)" is what the list will hold.
            const params = new URLSearchParams();
            for (const key of ['time_range', 'date_from', 'date_to', 'user_id', 'tag']) {
                if (this.filters[key]) params.set(key, this.filters[key]);
            }
            const token = ++this._typesToken;

            fetch(`${LENS_PREFIX}/types?${params}`)
                .then(r => r.json())
                .then(d => {
                    if (token !== this._typesToken) return;
                    const fromDb = d.types || [];
                    // The selected type stays in the menu at 0, or the select would show "All"
                    // while the list is still filtered by it.
                    if (this.filters.type && !fromDb.some(t => t.type === this.filters.type)) {
                        fromDb.push({ type: this.filters.type, count: 0 });
                    }
                    const dbMap  = Object.fromEntries(fromDb.map(t => [t.type, t.count]));

                    // Known types in priority order, then any unknown custom types appended
                    const ordered = ORDER.filter(t => t in dbMap).map(t => ({ type: t, count: dbMap[t] }));
                    const custom  = fromDb.filter(t => !ORDER.includes(t.type));

                    this.types = [...ordered, ...custom];
                });
        },

        // ─── Type filter change ────────────────────────────
        onTypeChange() {
            this.dropUnmatchableFilters();
            this.search();
        },

        /** A filter the selected type cannot match would silently empty the list, from a hidden field. */
        dropUnmatchableFilters() {
            for (const name of ['status', 'method', 'log_level']) {
                if (!this.filterApplies(name)) this.filters[name] = '';
            }
        },

        /** Whether a type-specific filter can match the selected type (any type: yes). */
        filterApplies(name) {
            const types = {
                status:    ['request', 'client_request', 'job'],
                method:    ['request', 'client_request'],
                log_level: ['log'],
            }[name];
            return !types || !this.filters.type || types.includes(this.filters.type);
        },

        // A relative range and From/To would contradict each other; the server reads only the range.
        onRangeChange() {
            if (this.filters.time_range) this.filters.date_from = this.filters.date_to = '';
            this.search();
        },

        onDateChange() {
            if (this.filters.date_from || this.filters.date_to) this.filters.time_range = '';
            this.search();
        },
