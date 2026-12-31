        // ─── Jobs page ─────────────────────────────────────
        // Its numbers load through loadPage('jobs'); a job's runs open under its row.
        jobsSelected:   null,   // { name, connection, queue } of the open row
        jobRuns:        { items: [], jobs: 0, loading: false, error: '' },
        jobRunsRequest: null,
        jobRunsFailedOnly: false,   // list the job's failures for good, not its latest attempts
        jobsColumns: [
            // [key, label, what it means, group, wide-only]
            ['attempts',       'Attempts',    'Attempts in the period, retries included',                    '',     false],
            ['failed',         'Failed',      'Jobs that failed for good: their last attempt failed',         '',     false],
            ['retried',        'Retried',     'Attempts released to be tried again, or that timed out',      '',     false],
            ['last_failed_at', 'Last failed', 'The hour of the latest failure for good',                     '',     true],
            ['p50',            'p50',         'Half the attempts ran faster than this',                      'run',  true],
            ['p95',            'p95',         '95% of attempts ran faster than this',                        'run',  false],
            ['max_ms',         'Slowest',     'The slowest attempt',                                         'run',  true],
            ['wait_p50',       'p50',         'Half the jobs waited on the queue less than this',            'wait', true],
            ['wait_p95',       'p95',         '95% of jobs waited on the queue less than this',              'wait', true],
        ],

        jobKey(j) {
            return j ? `${j.name}|${j.connection}|${j.queue}` : '';
        },

        isJobOpen(j) {
            return this.jobKey(j) === this.jobKey(this.jobsSelected);
        },

        /** Click a job to list its runs under it; click it again (or Esc) to put them away. */
        selectJob(j) {
            this.jobsSelected = j && !this.isJobOpen(j) ? { name: j.name, connection: j.connection, queue: j.queue } : null;
            this.jobRuns = { items: [], jobs: 0, loading: false, error: '' };
            this.jobRunsFailedOnly = false;
            if (this.jobsSelected) this.loadJobRuns();
            this._pushUrl(true);
        },

        async loadJobRuns() {
            this.jobRunsRequest?.abort();
            if (!this.jobsSelected) return;
            const request = new AbortController();
            this.jobRunsRequest = request;
            this.jobRuns.loading = true;
            this.jobRuns.error   = '';
            const { name, connection, queue } = this.jobsSelected;
            const params = new URLSearchParams({ name, hours: this.pageHours.jobs });
            if (connection) params.set('connection', connection);
            if (queue) params.set('queue', queue);
            if (this.jobRunsFailedOnly) params.set('outcome', 'failed');
            try {
                const res = await fetch(`${LENS_PREFIX}/jobs/runs?${params}`, { signal: request.signal, headers: { Accept: 'application/json' } });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                const data = await res.json();
                if (!request.signal.aborted) this.jobRuns = { items: data.runs || [], jobs: data.jobs || 0, loading: false, error: '' };
            } catch (e) {
                if (!request.signal.aborted) this.jobRuns = { ...this.jobRuns, loading: false, error: e instanceof TypeError ? 'the server did not answer' : e.message };
            }
        },

        /** The Failed count leads here: the failures themselves, however many attempts came after. */
        setJobRunsFailedOnly(on) {
            this.jobRunsFailedOnly = on;
            this.loadJobRuns();
            this._pushUrl();
        },

        /** `pending` is Telescope's word for a job that has not finished: queued, or queued again after a release. */
        jobOutcomeLabel(outcome) {
            return { processed: 'Done', failed: 'Failed', released: 'Released', timed_out: 'Timed out' }[outcome] || 'Queued';
        },

        /** The issue chip of a run that threw: new, came back, or known. */
        runIssueLabel(issue) {
            if (!issue) return '';
            if (issue.status === 'resolved') return `#${issue.id} · resolved`;
            if (issue.status === 'ignored') return `#${issue.id} · ignored`;
            const since = new Date(Date.now() - this.pageHours.jobs * 3600 * 1000).toISOString();
            if (issue.regressed_at && issue.regressed_at >= since) return `#${issue.id} · came back`;
            return issue.first_seen_at && issue.first_seen_at >= since ? `#${issue.id} · new` : `#${issue.id}`;
        },

        openIssue(id) {
            this.pendingIssueId = id;
            this.issueStatus    = 'all';
            this.setView('issues');
            this.loadIssues();
        },

        /** Open the attempt in Explore, on its timeline, with the way back to this job. */
        openJobRun(r) {
            if (!r || !r.entry) return;
            const name = this.shortClass(this.jobsSelected?.name || r.entry?.content?.name);
            this.openInExplore({
                label:  `Attempt ${r.attempt} of ${name}`,
                detail: `${this.jobOutcomeLabel(r.outcome)} · ${this.clockTime(r.started_at)}`,
                back:   'jobs',
                filters: { batch_id: r.entry.run_batch_id },
                entry:  r.entry,
            });
        },
