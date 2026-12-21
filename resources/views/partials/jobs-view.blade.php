        {{-- ─── Jobs: each job class's attempts, failures, run time and queue wait ─────── --}}
        <section class="ts-view ts-pg" x-show="view === 'jobs'" x-cloak aria-labelledby="ts-jobs-title">
            @include('telescope-lens::partials.page-head', ['page' => 'jobs', 'title' => 'Jobs',
                'sub' => 'Queued jobs by class: how their attempts ended, how long they ran and how long they waited. Failing first.'])

            <div class="ts-pg-body">
                @include('telescope-lens::partials.page-state', ['page' => 'jobs',
                    'off' => 'Job numbers are recorded with the performance numbers. Set <code>TELESCOPE_LENS_PERFORMANCE=true</code> to count every attempt of every queued job: how it ended, how long it ran and how long it waited on the queue. Each job\'s runs are in Explore either way.'])

                <template x-if="pages.jobs.data && pages.jobs.data.enabled !== false">
                    <div style="display: contents">
                        <p class="ts-pg-empty" x-show="!pages.jobs.data.jobs.length">No queued job ran in this period.</p>

                        <div class="ts-pg-summary" x-show="pages.jobs.data.jobs.length" :class="{ 'ts-stale': pages.jobs.status === 'refreshing' }">
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.jobs[0] === 'attention'" @click="setSort('jobs', 'attention')">
                                <span class="ts-pg-stat-label">Failed for good</span>
                                <span class="ts-pg-stat-value" :class="{ danger: pages.jobs.data.summary.failed > 0 }" x-text="compactNumber(pages.jobs.data.summary.failed)"></span>
                                <span class="ts-pg-stat-sub" x-text="`${pct(pages.jobs.data.summary.failure_rate)} of ${compactNumber(pages.jobs.data.summary.processed + pages.jobs.data.summary.failed)} finished`"></span>
                            </button>
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.jobs[0] === 'retried'" @click="setSort('jobs', 'retried')">
                                <span class="ts-pg-stat-label">Retried</span>
                                <span class="ts-pg-stat-value" :class="{ warn: pages.jobs.data.summary.timed_out > 0 }" x-text="compactNumber(pages.jobs.data.summary.retried)"></span>
                                <span class="ts-pg-stat-sub" x-text="`${compactNumber(pages.jobs.data.summary.released)} released · ${compactNumber(pages.jobs.data.summary.timed_out)} timed out`"></span>
                            </button>
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.jobs[0] === 'wait_p95'" @click="setSort('jobs', 'wait_p95')">
                                <span class="ts-pg-stat-label">Queue wait p95</span>
                                <span class="ts-pg-stat-value" x-text="waitMs(pages.jobs.data.summary.wait_p95)"></span>
                                <span class="ts-pg-stat-sub" x-text="pages.jobs.data.summary.waits ? `p50 ${waitMs(pages.jobs.data.summary.wait_p50)}` : 'no wait measured'"></span>
                            </button>
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.jobs[0] === 'p95'" @click="setSort('jobs', 'p95')">
                                <span class="ts-pg-stat-label">Run time p95</span>
                                <span class="ts-pg-stat-value" x-text="perfMs(pages.jobs.data.summary.p95)"></span>
                                <span class="ts-pg-stat-sub" x-text="`p50 ${perfMs(pages.jobs.data.summary.p50)} · slowest ${perfMs(pages.jobs.data.summary.max_ms)}`"></span>
                            </button>
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.jobs[0] === 'attempts'" @click="setSort('jobs', 'attempts')">
                                <span class="ts-pg-stat-label">Attempts</span>
                                <span class="ts-pg-stat-value" x-text="compactNumber(pages.jobs.data.summary.attempts)"></span>
                                <span class="ts-pg-stat-sub" x-text="plural(pages.jobs.data.summary.jobs, 'job class', 'job classes')"></span>
                            </button>
                        </div>

                        <div class="ts-perf-table-wrap" x-show="pages.jobs.data.jobs.length" :class="{ 'ts-stale': pages.jobs.status === 'refreshing' }">
                            <table class="ts-perf-table ts-pg-table">
                                <thead>
                                    <tr class="ts-pg-grouprow">
                                        <th class="left" rowspan="2" scope="col">Job class</th>
                                        <th colspan="3"></th>
                                        <th class="ts-col-wide"></th>
                                        <th class="ts-pg-group" colspan="3" scope="colgroup">Run time</th>
                                        <th class="ts-pg-group ts-col-wide" colspan="2" scope="colgroup">Queue wait</th>
                                    </tr>
                                    <tr>
                                        <template x-for="col in jobsColumns" :key="col[0] + col[3]">
                                            <th scope="col" :class="{ 'ts-col-wide': col[4], 'ts-pg-sep': col[0] === 'p50' || col[0] === 'wait_p50' }" :aria-sort="ariaSort('jobs', col[0])">
                                                <button type="button" class="ts-perf-sort" :class="{ active: pageSort.jobs[0] === col[0], asc: pageSort.jobs[0] === col[0] && pageSort.jobs[1] === 'asc' }"
                                                    @click="sortBy('jobs', col[0])" :title="col[2]" x-text="col[1]"></button>
                                            </th>
                                        </template>
                                    </tr>
                                </thead>
                                <template x-for="j in sortedRows('jobs', pages.jobs.data.jobs)" :key="jobKey(j)">
                                    <tbody :class="{ open: isJobOpen(j) }">
                                        <tr class="ts-perf-row" @click="selectJob(j)">
                                            <td class="left">
                                                <button type="button" class="ts-pg-rowbtn" data-nav-row :aria-expanded="isJobOpen(j)" :aria-controls="'ts-runs-' + jobKey(j)"
                                                    @click.stop="selectJob(j)" :title="j.name">
                                                    <svg class="ts-pg-chev" width="10" height="10" viewBox="0 0 10 10" aria-hidden="true"><path d="M3.5 2l3 3-3 3" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                                    <span class="ts-pg-name" x-text="shortClass(j.name)"></span>
                                                </button>
                                                <span class="ts-pg-meta" x-text="j.connection === 'sync' ? 'sync' : `${j.connection} · ${j.queue || 'default'}`"></span>
                                            </td>
                                            <td x-text="compactNumber(j.attempts)"></td>
                                            <td :class="{ 'ts-perf-bad': j.failed > 0 }" x-text="j.failed ? `${j.failed} · ${pct(j.failure_rate)}` : '0'"></td>
                                            <td>
                                                <span x-text="j.retried || '0'"></span>
                                                <span class="ts-pg-cellsub" x-show="j.timed_out" x-text="`${j.timed_out} timed out`"></span>
                                            </td>
                                            <td class="ts-col-wide" :class="{ 'ts-perf-bad': j.last_failed_at }" x-text="hourLabel(j.last_failed_at)"></td>
                                            <td class="ts-col-wide ts-pg-sep" x-text="perfMs(j.p50)"></td>
                                            <td x-text="perfMs(j.p95)"></td>
                                            <td class="ts-col-wide" x-text="perfMs(j.max_ms)"></td>
                                            <td class="ts-col-wide ts-pg-sep" x-text="waitMs(j.wait_p50, j.connection === 'sync')"></td>
                                            <td class="ts-col-wide" x-text="waitMs(j.wait_p95, j.connection === 'sync')"></td>
                                        </tr>
                                        <template x-if="isJobOpen(j)">
                                            <tr class="ts-pg-detail" :id="'ts-runs-' + jobKey(j)">
                                                <td colspan="10">
                                                    <div class="ts-pg-detail-head">
                                                        <strong x-text="`Latest attempts of ${shortClass(j.name)}`"></strong>
                                                        <span aria-live="polite" x-text="jobRuns.loading ? 'Loading…' : jobRunsFailedOnly
                                                            ? `${plural(jobRuns.items.length, 'attempt')} that failed for good, newest first`
                                                            : `${plural(jobRuns.items.length, 'attempt')} from its ${plural(jobRuns.jobs, 'latest dispatch', 'latest dispatches')}, newest first`"></span>
                                                        <label class="ts-pg-toggle"><input type="checkbox" :checked="jobRunsFailedOnly" @change="setJobRunsFailedOnly($event.target.checked)"> Failed for good only</label>
                                                        <span class="ts-pg-dim">Click an attempt for its timeline.</span>
                                                    </div>
                                                    <div class="ts-pg-note error" role="alert" x-show="jobRuns.error">
                                                        <span x-text="`Couldn't load the attempts (${jobRuns.error}).`"></span>
                                                        <button type="button" @click="loadJobRuns()">Try again</button>
                                                    </div>
                                                    <p class="ts-pg-empty" x-show="!jobRuns.loading && !jobRuns.error && !jobRuns.items.length"
                                                        x-text="jobRunsFailedOnly ? 'Telescope holds no attempt of this job that failed for good in this period.' : 'No attempt of this job is recorded in this period. Jobs queued before this version of Lens are found in Explore.'"></p>
                                                    <div class="ts-perf-table-wrap" x-show="jobRuns.items.length" :class="{ 'ts-stale': jobRuns.loading }">
                                                        <table class="ts-perf-table">
                                                            <thead>
                                                                <tr>
                                                                    <th class="left" scope="col">Started</th><th scope="col">Attempt</th><th class="left" scope="col">Outcome</th>
                                                                    <th scope="col">Ran</th><th scope="col">Waited</th><th class="left" scope="col">Why</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                <template x-for="r in jobRuns.items" :key="r.job_uuid + '#' + r.attempt">
                                                                    <tr class="ts-perf-row" tabindex="0" data-nav-row @click="openJobRun(r)" @keydown.enter="openJobRun(r)"
                                                                        :title="r.entry ? 'Open this attempt\'s timeline' : 'This attempt\'s batch is not stored'">
                                                                        <td class="left" :title="r.started_at ? relativeTime(r.started_at) : ''" x-text="clockTime(r.started_at)"></td>
                                                                        <td x-text="r.attempt"></td>
                                                                        <td class="left"><span class="ts-outcome" :class="r.outcome || 'queued'" x-text="jobOutcomeLabel(r.outcome)"></span></td>
                                                                        <td x-text="perfMs(r.duration_ms)"></td>
                                                                        <td x-text="waitMs(r.wait_ms, j.connection === 'sync')"></td>
                                                                        <td class="left">
                                                                            <span style="display: inline-flex; gap: 8px; align-items: center; max-width: 100%">
                                                                                <button type="button" class="ts-ichip" x-show="r.issue" @click.stop="openIssue(r.issue.id)"
                                                                                    :class="{ danger: r.issue && runIssueLabel(r.issue).includes('new'), warn: r.issue && runIssueLabel(r.issue).includes('came back'), muted: r.issue && /resolved|ignored/.test(runIssueLabel(r.issue)) }"
                                                                                    :title="'Open issue #' + (r.issue?.id || '')" x-text="runIssueLabel(r.issue)"></button>
                                                                                <span class="ts-pg-err" :title="r.message || r.exception || ''" x-text="r.message || shortClass(r.exception || '')"></span>
                                                                            </span>
                                                                        </td>
                                                                    </tr>
                                                                </template>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </template>
                            </table>
                        </div>

                        <details class="ts-legend" x-show="pages.jobs.data.jobs.length">
                            <summary>How these are measured</summary>
                            <dl>
                                <dt>Attempts</dt><dd>Every try counts: one released for a retry, then the one that succeeds, are two.</dd>
                                <dt>Failed</dt><dd>A job failed for good once its last attempt failed; the rate is of the jobs that finished.</dd>
                                <dt>Retried</dt><dd>Attempts released to be tried again, or that ran out of time.</dd>
                                <dt>Last failed</dt><dd>The hour of the latest failure for good.</dd>
                                <dt>Queue wait</dt><dd>From when a job was queued (less its delay) to its first attempt's start. A sync job runs inside its caller and does not wait.</dd>
                                <dt>p50, p95</dt><dd>Estimated from a histogram per hour (25, 50, 100, 200 ms …), as for routes.</dd>
                            </dl>
                        </details>
                    </div>
                </template>
            </div>
        </section>
