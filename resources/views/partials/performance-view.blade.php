        {{-- ─── Performance view: per-route timings and scheduled tasks ───── --}}
        <div class="ts-view ts-perf" x-show="view === 'performance'" x-cloak>

            <div class="ts-toolbar ts-issues-toolbar">
                <div class="ts-perf-title">
                    <strong>Routes</strong>
                    <span class="ts-perf-sub" x-text="perf.enabled ? 'Response times from the server’s point of view, per route' : 'Not recording'"></span>
                </div>
                <div class="ts-seg" role="tablist" aria-label="Period">
                    <template x-for="h in [[1,'1 hour'],[24,'24 hours'],[168,'7 days']]" :key="h[0]">
                        <button type="button" class="ts-seg-btn" role="tab" :class="{ active: perfHours === h[0] }" @click="perfHours = h[0]; loadPerfView()" x-text="h[1]"></button>
                    </template>
                </div>
                <button class="ts-btn" type="button" @click="loadPerfView()">Refresh</button>
            </div>

            <div class="ts-perf-body">
                <div class="ts-issue-note" x-show="!perf.enabled" x-cloak>
                    Performance recording is off. Set <code>TELESCOPE_LENS_PERFORMANCE=true</code> to time each route
                    (p50 / p95 / p99, error rate, queries per request) and to record slow requests, slow queries and
                    N+1 queries as issues. <code>TELESCOPE_LENS_PERFORMANCE_SAMPLE=0.1</code> times one request in ten.
                </div>

                <div class="ts-perf-empty" x-show="perf.enabled && !perfLoading && perf.routes.length === 0" x-cloak>
                    No requests timed in this period yet.
                </div>

                <div class="ts-perf-table-wrap" x-show="perf.routes.length > 0" x-cloak>
                    <table class="ts-perf-table">
                        <thead>
                            <tr>
                                <th class="left">Route</th>
                                <template x-for="col in perfColumns" :key="col[0]">
                                    <th>
                                        <button type="button" class="ts-perf-sort" :class="{ active: perfSort === col[0] }" @click="sortPerformance(col[0])" :title="col[2]" x-text="col[1]"></button>
                                    </th>
                                </template>
                                <th class="left" aria-label="p95 compared"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="r in perf.routes" :key="r.method + ' ' + r.route">
                                <tr>
                                    <td class="left">
                                        <span class="ts-perf-method" x-text="r.method"></span>
                                        <button type="button" class="ts-perf-route" @click="issuesForRoute(r)" :title="`Issues on ${r.method} ${r.route}`" x-text="r.route"></button>
                                    </td>
                                    <td x-text="compactNumber(r.count)"></td>
                                    <td x-text="r.rpm === 0 ? '<0.01' : (r.rpm < 1 ? r.rpm.toFixed(2) : r.rpm.toFixed(1))"></td>
                                    <td :class="{ 'ts-perf-bad': r.error_rate >= 1 }" x-text="`${r.error_rate}%`"></td>
                                    <td x-text="perfMs(r.p50)"></td>
                                    <td :class="{ 'ts-perf-bad': r.p95 >= perfSlowMs }" x-text="perfMs(r.p95)"></td>
                                    <td x-text="perfMs(r.p99)"></td>
                                    <td x-text="perfMs(r.max_ms)"></td>
                                    <td :class="{ 'ts-perf-bad': r.queries_per_request >= 30 }" x-text="r.queries_per_request"></td>
                                    <td class="left ts-perf-barcell">
                                        <span class="ts-perf-bar" :style="`width:${perfBarWidth(r.p95)}%`" :title="`p95 ${perfMs(r.p95)}`"></span>
                                    </td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                    <p class="ts-perf-foot">
                        Percentiles are estimated from a histogram per hour, close to the real value within a bucket
                        (25, 50, 100, 200 ms …). Requests that matched no route are not counted.
                    </p>
                </div>

                <h3 class="ts-perf-h">Scheduled tasks</h3>
                <div class="ts-perf-empty" x-show="!perfLoading && perf.cron.length === 0" x-cloak>
                    No scheduled task has run yet. Tasks appear here after their first run, or after
                    <code>telescope-lens:alerts:evaluate</code> has seen the schedule.
                </div>
                <div class="ts-perf-table-wrap" x-show="perf.cron.length > 0" x-cloak>
                    <table class="ts-perf-table">
                        <thead>
                            <tr>
                                <th class="left">Task</th><th class="left">Schedule</th><th class="left">State</th>
                                <th>Last run</th><th>Took</th><th>Runs</th><th class="left">Last error</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="t in perf.cron" :key="t.label + t.expression">
                                <tr>
                                    <td class="left"><code x-text="t.label"></code></td>
                                    <td class="left"><code x-text="t.expression"></code></td>
                                    <td class="left">
                                        <span class="ts-issue-badge" :class="{ danger: t.state !== 'ok', ok: t.state === 'ok' }"
                                            x-text="{ ok: 'OK', failing: 'Failing', missed: 'Did not run' }[t.state] || t.state"></span>
                                        <span class="ts-perf-sub" x-show="t.state !== 'ok' && t.state_changed_at" x-text="`since ${relativeTime(t.state_changed_at)}`"></span>
                                    </td>
                                    <td :title="t.last_started_at ? fullTime(t.last_started_at) : ''"
                                        x-text="t.last_status === 'running' ? 'running now' : (t.last_started_at ? relativeTime(t.last_started_at) : 'never')"></td>
                                    <td x-text="t.last_duration_ms !== null ? perfMs(t.last_duration_ms) : '—'"></td>
                                    <td x-text="compactNumber(t.runs)"></td>
                                    <td class="left ts-perf-err" :title="t.last_error || ''" x-text="t.last_error || ''"></td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
