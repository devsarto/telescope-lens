        {{-- ─── Queries: query patterns by time spent, executions and N+1 ──────────── --}}
        <section class="ts-view ts-pg" x-show="view === 'queries'" x-cloak>
            @include('telescope-lens::partials.page-head', ['page' => 'queries', 'title' => 'Queries',
                'sub' => 'Database queries grouped by pattern: where the time goes, what runs too often, and what runs as an N+1.'])

            <div class="ts-pg-body">
                @include('telescope-lens::partials.page-state', ['page' => 'queries',
                    'off' => 'Query patterns are counted with the performance numbers. Set <code>TELESCOPE_LENS_PERFORMANCE=true</code> to count the queries of every request and queued job.'])

                <template x-if="pages.queries.data && pages.queries.data.enabled !== false">
                    <div style="display: contents">
                        <p class="ts-pg-empty" x-show="!pages.queries.data.queries.length">No query was counted in this period.</p>

                        <div class="ts-pg-summary" x-show="pages.queries.data.queries.length" :class="{ 'ts-stale': pages.queries.status === 'refreshing' }">
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.queries[0] === 'total_ms'" @click="setSort('queries', 'total_ms')">
                                <span class="ts-pg-stat-label">Time in queries</span>
                                <span class="ts-pg-stat-value" x-text="fastMs(pages.queries.data.summary.total_ms)"></span>
                                <span class="ts-pg-stat-sub" x-text="plural(pages.queries.data.summary.patterns, 'pattern')"></span>
                            </button>
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.queries[0] === 'executions'" @click="setSort('queries', 'executions')">
                                <span class="ts-pg-stat-label">Executions</span>
                                <span class="ts-pg-stat-value" x-text="compactNumber(pages.queries.data.summary.executions)"></span>
                                <span class="ts-pg-stat-sub">all patterns together</span>
                            </button>
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.queries[0] === 'n_plus_one'" @click="setSort('queries', 'n_plus_one')">
                                <span class="ts-pg-stat-label">Ran as N+1</span>
                                <span class="ts-pg-stat-value" :class="{ warn: pages.queries.data.summary.n_plus_one > 0 }" x-text="compactNumber(pages.queries.data.summary.n_plus_one)"></span>
                                <span class="ts-pg-stat-sub">requests or jobs</span>
                            </button>
                        </div>

                        <p class="ts-pg-empty" x-show="pageCut('queries')" aria-live="polite"
                            x-text="`The first ${pages.queries.data.queries.length} of ${compactNumber(pages.queries.data.summary.patterns)} patterns in this order. Sort by another column to list its first ${pages.queries.data.queries.length}.`"></p>

                        <div class="ts-perf-table-wrap" x-show="pages.queries.data.queries.length" :class="{ 'ts-stale': pages.queries.status === 'refreshing' }">
                            <table class="ts-perf-table ts-pg-table">
                                <thead>
                                    <tr>
                                        <th class="left" scope="col">Query</th>
                                        <template x-for="col in queriesColumns" :key="col[0]">
                                            <th scope="col" :class="{ 'ts-col-wide': col[3] }" :aria-sort="ariaSort('queries', col[0])">
                                                <button type="button" class="ts-perf-sort" :class="{ active: pageSort.queries[0] === col[0], asc: pageSort.queries[0] === col[0] && pageSort.queries[1] === 'asc' }"
                                                    @click="sortBy('queries', col[0])" :title="col[2]" x-text="col[1]"></button>
                                            </th>
                                        </template>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="q in sortedRows('queries', pages.queries.data.queries)" :key="q.hash">
                                        <tr class="ts-perf-row" tabindex="0" data-nav-row @click="openQueryRuns(q)" @keydown.enter="openQueryRuns(q)" title="Open its statements in Explore">
                                            <td class="left">
                                                <span class="ts-pg-sql" :title="q.sql" x-text="q.sql"></span>
                                                <span class="ts-pg-cellsub" x-text="[q.location, q.connection].filter(Boolean).join(' · ')"></span>
                                            </td>
                                            <td x-text="fastMs(q.total_ms)"></td>
                                            <td x-text="compactNumber(q.executions)"></td>
                                            <td class="ts-col-wide" x-text="q.per_run"></td>
                                            <td :class="{ 'ts-perf-bad': q.n_plus_one > 0 }" x-text="q.n_plus_one"></td>
                                            <td class="ts-col-wide" x-text="fastMs(q.p95)"></td>
                                            <td class="ts-col-wide" x-text="fastMs(q.max_ms)"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <details class="ts-legend" x-show="pages.queries.data.queries.length">
                            <summary>How these are measured</summary>
                            <dl>
                                <dt>Pattern</dt><dd>A query with its values as <code>?</code>, whether they were bound or written into the SQL; <code>in (?, ?, ?)</code> and <code>in (?, ?)</code> are one pattern, and so are inserts of several rows, however many. Telescope's and Lens's own queries are left out, and so are the queue worker's own (on the jobs, failed-jobs and job-batches tables).</dd>
                                <dt>Counted</dt><dd>In requests and queued jobs. Each one counts its 10 costliest patterns, so a pattern that is never among a run's 10 costliest is not listed.</dd>
                                <dt>N+1</dt><dd>Runs that executed one <code>select</code> of the pattern at least <code>performance.n_plus_one_threshold</code> times (10 by default): the runs that raise an N+1 issue.</dd>
                                <dt>Where</dt><dd>The first line of your code that ran it, as first seen in the hour.</dd>
                                <dt>Explore</dt><dd>A pattern opens the statements Telescope still holds with the same SQL as its first one.</dd>
                            </dl>
                        </details>
                    </div>
                </template>
            </div>
        </section>
