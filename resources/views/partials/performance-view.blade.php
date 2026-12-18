        {{-- ─── Performance view: per-route timings and scheduled tasks ───── --}}
        <div class="ts-view ts-perf" x-show="view === 'performance'" x-cloak>

            <div class="ts-toolbar ts-issues-toolbar">
                <div class="ts-perf-title">
                    <strong>Performance</strong>
                    <span class="ts-perf-sub" x-text="perf.enabled ? 'Server response times per route, with the requests behind them' : 'Not recording'"></span>
                </div>
                <div class="ts-seg" role="tablist" aria-label="Period">
                    <template x-for="h in [[1,'1 hour'],[24,'24 hours'],[168,'7 days']]" :key="h[0]">
                        <button type="button" class="ts-seg-btn" role="tab" :class="{ active: perfHours === h[0] }" @click="perfHours = h[0]; loadPerfView()" x-text="h[1]"></button>
                    </template>
                </div>
                <button class="ts-btn" type="button" @click="loadPerfView()" :disabled="perfLoading" title="This tab does not refresh by itself">Refresh</button>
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

                {{-- Whole application, this period --}}
                <div class="ts-perf-overview" x-show="perf.enabled && perf.summary && perf.routes.length > 0" x-cloak>
                    <div class="ts-perf-tile">
                        <div class="ts-perf-tile-label">Requests</div>
                        <div class="ts-perf-tile-value" x-text="compactNumber(perfSummary().count)"></div>
                        <div class="ts-perf-tile-sub" x-text="`${perfSummary().rate} · ${perf.routes.length} route${perf.routes.length === 1 ? '' : 's'}`"></div>
                    </div>
                    <div class="ts-perf-tile">
                        <div class="ts-perf-tile-label">Failure rate</div>
                        <div class="ts-perf-tile-value" :class="perfSummary().errorRate >= 1 ? 'danger' : ''" x-text="`${perfSummary().errorRate.toFixed(2)}%`"></div>
                        <div class="ts-perf-tile-sub" x-text="`${compactNumber(perfSummary().errors)} 5xx responses`"></div>
                    </div>
                    <div class="ts-perf-tile">
                        <div class="ts-perf-tile-label">Typical response</div>
                        <div class="ts-perf-tile-value" x-text="perfMs(perfSummary().p50)"></div>
                        <div class="ts-perf-tile-sub">p50 of all requests</div>
                    </div>
                    <div class="ts-perf-tile">
                        <div class="ts-perf-tile-label">Slowest route p95</div>
                        <div class="ts-perf-tile-value" :class="perfSummary().slowest && perfSummary().slowest.p95 >= perfSlowMs ? 'danger' : ''" x-text="perfSummary().slowest ? perfMs(perfSummary().slowest.p95) : '—'"></div>
                        <div class="ts-perf-tile-sub ts-perf-tile-route" x-text="perfSummary().slowest ? `${perfSummary().slowest.method} ${perfSummary().slowest.route}` : ''"></div>
                    </div>
                    <div class="ts-perf-tile">
                        <div class="ts-perf-tile-label">Queries per request</div>
                        <div class="ts-perf-tile-value" :class="perfSummary().queries >= 30 ? 'warn' : ''" x-text="perfSummary().queries.toFixed(1)"></div>
                        <div class="ts-perf-tile-sub">total queries ÷ requests</div>
                    </div>
                </div>

                <div class="ts-chart-scope" x-show="perf.enabled && perfSeries.points.some(p => p.count > 0)" x-cloak>
                    <span>Showing</span>
                    <strong x-text="perfRoute ? `${perfRoute.method} ${perfRoute.route}` : 'all routes'"></strong>
                    <button type="button" class="ts-fclear" x-show="perfRoute" @click="selectPerfRoute(null)">Show all routes</button>
                    <span class="ts-perf-sub" x-show="!perfRoute">Click a route below to chart it alone.</span>
                    <span class="ts-perf-sub" x-show="perfHours === 1">The charts show the last day: timings are kept per hour.</span>
                </div>
                <div class="ts-chart-grid2" x-show="perf.enabled && perfSeries.points.some(p => p.count > 0)" x-cloak>
                    <section class="ts-chart-card">
                        <header class="ts-chart-head">
                            <div>
                                <h3 class="ts-chart-title">Requests</h3>
                                <div class="ts-chart-headline"><span x-text="compactNumber(perfTotals().count)"></span> requests · <span :class="{ 'ts-perf-bad': perfTotals().rate >= 1 }" x-text="`${perfTotals().rate.toFixed(2)}% errors`"></span></div>
                            </div>
                            <div class="ts-chart-legend"><span class="ts-key"><i class="ts-key-sq ok"></i>Answered</span><span class="ts-key"><i class="ts-key-sq err"></i>5xx errors</span></div>
                        </header>
                        <div class="ts-chart" @mouseleave="perfHover = { chart: '', i: -1 }">
                            <span class="ts-chart-ylab top" x-text="compactNumber(perfTrafficMax())"></span>
                            <svg class="ts-chart-svg" viewBox="0 0 1000 140" preserveAspectRatio="none" aria-hidden="true">
                                <line class="ts-chart-grid" x1="0" x2="1000" y1="0.5" y2="0.5" vector-effect="non-scaling-stroke"/>
                                <line class="ts-chart-grid" x1="0" x2="1000" y1="70" y2="70" vector-effect="non-scaling-stroke"/>
                                <line class="ts-chart-base" x1="0" x2="1000" y1="139.5" y2="139.5" vector-effect="non-scaling-stroke"/>
                                <path class="ts-chart-bar" :d="perfBarsPath('ok')"/>
                                <path class="ts-chart-bar err" :d="perfBarsPath('err')"/>
                                <line class="ts-chart-cross" x-show="perfHover.chart === 'traffic'" :x1="perfHoverX() * 10" :x2="perfHoverX() * 10" y1="0" y2="140" vector-effect="non-scaling-stroke"/>
                            </svg>
                            <div class="ts-chart-hits">
                                <template x-for="(p, i) in perfSeries.points" :key="p.at">
                                    <span @mouseenter="perfHover = { chart: 'traffic', i }"></span>
                                </template>
                            </div>
                            <div class="ts-chart-tip" x-show="perfHover.chart === 'traffic' && perfHoverPoint()" x-cloak
                                :style="{ left: perfHoverX() + '%' }" :class="{ flip: perfHoverX() > 70 }">
                                <div class="ts-chart-tip-time" x-text="perfHoverPoint() && fullTime(perfHoverPoint().at)"></div>
                                <div class="ts-chart-tip-row"><i class="ts-key-sq ok"></i>Requests <b x-text="perfHoverPoint() && perfHoverPoint().count.toLocaleString()"></b></div>
                                <div class="ts-chart-tip-row"><i class="ts-key-sq err"></i>5xx errors <b x-text="perfHoverPoint() && `${perfHoverPoint().errors} (${perfHoverPoint().error_rate}%)`"></b></div>
                            </div>
                        </div>
                        <div class="ts-chart-x">
                            <template x-for="t in perfAxisTicks()" :key="t.i"><span :style="`left:${t.left}%`" x-text="t.label"></span></template>
                        </div>
                    </section>
                    <section class="ts-chart-card">
                        <header class="ts-chart-head">
                            <div>
                                <h3 class="ts-chart-title">Response time</h3>
                                <div class="ts-chart-headline">slowest p95 <span x-text="perfMs(Math.max(0, ...perfSeries.points.map(p => p.p95)))"></span></div>
                            </div>
                            <div class="ts-chart-legend"><span class="ts-key"><i class="ts-key-line"></i>p95</span><span class="ts-key"><i class="ts-key-line dash"></i>p50</span></div>
                        </header>
                        <div class="ts-chart" @mouseleave="perfHover = { chart: '', i: -1 }">
                            <span class="ts-chart-ylab top" x-text="perfMs(perfLatencyMax())"></span>
                            <svg class="ts-chart-svg" viewBox="0 0 1000 140" preserveAspectRatio="none" aria-hidden="true">
                                <line class="ts-chart-grid" x1="0" x2="1000" y1="0.5" y2="0.5" vector-effect="non-scaling-stroke"/>
                                <line class="ts-chart-grid" x1="0" x2="1000" y1="70" y2="70" vector-effect="non-scaling-stroke"/>
                                <line class="ts-chart-base" x1="0" x2="1000" y1="139.5" y2="139.5" vector-effect="non-scaling-stroke"/>
                                <polyline class="ts-chart-line dash" :points="perfLinePoints('p50')" vector-effect="non-scaling-stroke"/>
                                <polyline class="ts-chart-line" :points="perfLinePoints('p95')" vector-effect="non-scaling-stroke"/>
                                <line class="ts-chart-cross" x-show="perfHover.chart === 'latency'" :x1="perfHoverX() * 10" :x2="perfHoverX() * 10" y1="0" y2="140" vector-effect="non-scaling-stroke"/>
                            </svg>
                            <div class="ts-chart-hits">
                                <template x-for="(p, i) in perfSeries.points" :key="p.at">
                                    <span @mouseenter="perfHover = { chart: 'latency', i }"></span>
                                </template>
                            </div>
                            <div class="ts-chart-tip" x-show="perfHover.chart === 'latency' && perfHoverPoint()" x-cloak
                                :style="{ left: perfHoverX() + '%' }" :class="{ flip: perfHoverX() > 70 }">
                                <div class="ts-chart-tip-time" x-text="perfHoverPoint() && fullTime(perfHoverPoint().at)"></div>
                                <div class="ts-chart-tip-row"><i class="ts-key-line"></i>p95 <b x-text="perfHoverPoint() && perfMs(perfHoverPoint().p95)"></b></div>
                                <div class="ts-chart-tip-row"><i class="ts-key-line dash"></i>p50 <b x-text="perfHoverPoint() && perfMs(perfHoverPoint().p50)"></b></div>
                                <div class="ts-chart-tip-row muted">p99 <b x-text="perfHoverPoint() && perfMs(perfHoverPoint().p99)"></b></div>
                            </div>
                        </div>
                        <div class="ts-chart-x">
                            <template x-for="t in perfAxisTicks()" :key="t.i"><span :style="`left:${t.left}%`" x-text="t.label"></span></template>
                        </div>
                    </section>
                </div>

                {{-- The requests behind the selected route's numbers --}}
                <section class="ts-perf-reqs" x-show="perf.enabled && perfRoute" x-cloak aria-labelledby="ts-perf-reqs-title">
                    <header class="ts-perf-reqs-head">
                        <h3 id="ts-perf-reqs-title" class="ts-perf-reqs-title">Requests</h3>
                        <div class="ts-seg" role="tablist" aria-label="Which requests">
                            <template x-for="o in [['slowest', 'Slowest'], ['recent', 'Latest'], ['errors', 'Errors']]" :key="o[0]">
                                <button type="button" class="ts-seg-btn" role="tab" :aria-selected="perfRequests.order === o[0]"
                                    :class="{ active: perfRequests.order === o[0] }" @click="setPerfRequestOrder(o[0])" x-text="o[1]"></button>
                            </template>
                        </div>
                        <span class="ts-perf-sub" x-text="perfRequestsNote()"></span>
                    </header>

                    <div class="ts-loading" x-show="perfRequests.loading && !perfRequests.items.length"><div class="ts-spinner"></div> Loading requests…</div>
                    <div class="ts-perf-empty" x-show="perfRequests.error" x-text="perfRequests.error"></div>
                    <div class="ts-perf-empty" x-show="!perfRequests.loading && !perfRequests.error && !perfRequests.items.length" x-text="perfRequestsEmpty()"></div>

                    <div class="ts-perf-table-wrap" x-show="perfRequests.items.length" :class="{ 'ts-stale': perfRequests.loading }">
                        <table class="ts-perf-table">
                            <thead>
                                <tr>
                                    <th class="left">When</th>
                                    <th class="left">URL</th>
                                    <th>Status</th>
                                    <th>Duration</th>
                                    <th>Queries</th>
                                    <th>Memory</th>
                                    <th class="left">User</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template x-for="r in perfRequests.items" :key="r.uuid">
                                    <tr class="ts-perf-row" tabindex="0" @click="openPerfRequest(r)" @keydown.enter="openPerfRequest(r)" :title="`Open the timeline of this request`">
                                        <td class="left" :title="fullTime(r.created_at)" x-text="relativeTime(r.created_at)"></td>
                                        <td class="left ts-perf-req-uri" :title="r.uri" x-text="r.uri || '—'"></td>
                                        <td :class="{ 'ts-perf-bad': r.status >= 500 }" x-text="r.status ?? '—'"></td>
                                        <td :class="{ 'ts-perf-bad': r.duration >= perfSlowMs }" x-text="r.duration != null ? perfMs(r.duration) : '—'"></td>
                                        <td :class="{ 'ts-perf-bad': r.queries >= 30 }" x-text="r.queries"></td>
                                        <td x-text="r.memory_mb != null ? `${r.memory_mb} MB` : '—'"></td>
                                        <td class="left" x-text="r.user_id ?? 'guest'"></td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </section>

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
                                <th class="left" title="p95 compared across routes">p95 share</th>
                            </tr>
                        </thead>
                        <tbody>
                            <template x-for="r in perf.routes" :key="r.method + ' ' + r.route">
                                <tr class="ts-perf-row" :class="{ selected: isPerfRoute(r) }" @click="selectPerfRoute(r)" :title="`Chart ${r.method} ${r.route}`">
                                    <td class="left">
                                        <span class="ts-perf-method" x-text="r.method"></span>
                                        <span class="ts-perf-route" x-text="r.route"></span>
                                        <button type="button" class="ts-perf-issues" @click.stop="issuesForRoute(r)" :title="`Issues on ${r.method} ${r.route}`">issues →</button>
                                    </td>
                                    <td x-text="compactNumber(r.count)"></td>
                                    <td x-text="perfRate(r.count / ((perf.hours || perfHours) * 60))"></td>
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
                                <th class="left">Recent runs</th><th>Last run</th><th>Took</th><th>Runs</th><th class="left">Last error</th>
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
                                    <td class="left">
                                        <div class="ts-runs" x-show="(t.runs_history || []).length" :aria-label="`Last ${(t.runs_history || []).length} runs`">
                                            <template x-for="(run, i) in cronRunBars(t)" :key="i">
                                                <span class="ts-run" :class="{ failed: run.status === 'failed' }" :style="`height:${run.h}%`" :title="cronRunTitle(run)"></span>
                                            </template>
                                        </div>
                                        <span class="ts-perf-sub" x-show="!(t.runs_history || []).length">—</span>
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
