        {{-- ─── Outbound HTTP: the application's calls to other services, per host ───── --}}
        <section class="ts-view ts-pg" x-show="view === 'http'" x-cloak>
            @include('telescope-lens::partials.page-head', ['page' => 'http', 'title' => 'Outbound HTTP',
                'sub' => 'Calls your application made to other services, per host: how many failed, and how long they took to answer. Failing first.'])

            <div class="ts-pg-body">
                @include('telescope-lens::partials.page-state', ['page' => 'http',
                    'off' => 'Outgoing calls are counted with the performance numbers. Set <code>TELESCOPE_LENS_PERFORMANCE=true</code> to count every call made with Laravel\'s HTTP client, per host.'])

                <template x-if="pages.http.data && pages.http.data.enabled !== false">
                    <div style="display: contents">
                        <p class="ts-pg-empty" x-show="!pages.http.data.hosts.length">No outgoing call was made with Laravel's HTTP client in this period.</p>

                        <div class="ts-pg-summary" x-show="pages.http.data.hosts.length" :class="{ 'ts-stale': pages.http.status === 'refreshing' }">
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.http[0] === 'failed'" @click="pageSort.http = ['failed', 'desc']">
                                <span class="ts-pg-stat-label">Failed calls</span>
                                <span class="ts-pg-stat-value" :class="{ danger: pages.http.data.summary.failed > 0 }" x-text="compactNumber(pages.http.data.summary.failed)"></span>
                                <span class="ts-pg-stat-sub" x-text="`${pct(pages.http.data.summary.failure_rate)} · ${compactNumber(pages.http.data.summary.connection_errors)} not answered`"></span>
                            </button>
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.http[0] === 'p95'" @click="pageSort.http = ['p95', 'desc']">
                                <span class="ts-pg-stat-label">Answer time p95</span>
                                <span class="ts-pg-stat-value" x-text="perfMs(pages.http.data.summary.p95)"></span>
                                <span class="ts-pg-stat-sub" x-text="`p50 ${perfMs(pages.http.data.summary.p50)} · slowest ${perfMs(pages.http.data.summary.max_ms)}`"></span>
                            </button>
                            <button type="button" class="ts-pg-stat" :aria-pressed="pageSort.http[0] === 'calls'" @click="pageSort.http = ['calls', 'desc']">
                                <span class="ts-pg-stat-label">Calls</span>
                                <span class="ts-pg-stat-value" x-text="compactNumber(pages.http.data.summary.calls)"></span>
                                <span class="ts-pg-stat-sub" x-text="`${plural(pages.http.data.summary.hosts, 'host')} · ${compactNumber(pages.http.data.summary.client_errors)} answered 4xx`"></span>
                            </button>
                        </div>

                        <div class="ts-perf-table-wrap" x-show="pages.http.data.hosts.length" :class="{ 'ts-stale': pages.http.status === 'refreshing' }">
                            <table class="ts-perf-table ts-pg-table">
                                <thead>
                                    <tr>
                                        <th class="left" scope="col">Host</th>
                                        <template x-for="col in httpColumns" :key="col[0]">
                                            <th scope="col" :class="{ 'ts-col-wide': col[3] }" :aria-sort="ariaSort('http', col[0])">
                                                <button type="button" class="ts-perf-sort" :class="{ active: pageSort.http[0] === col[0], asc: pageSort.http[0] === col[0] && pageSort.http[1] === 'asc' }"
                                                    @click="sortBy('http', col[0])" :title="col[2]" x-text="col[1]"></button>
                                            </th>
                                        </template>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="h in sortedRows('http', pages.http.data.hosts)" :key="h.host">
                                        <tr class="ts-perf-row" tabindex="0" data-nav-row @click="openHostCalls(h)" @keydown.enter="openHostCalls(h)" :title="`Open the calls to ${h.host} in Explore`">
                                            <td class="left"><span class="ts-pg-name" x-text="h.host"></span></td>
                                            <td x-text="compactNumber(h.calls)"></td>
                                            <td :class="{ 'ts-perf-bad': h.failed > 0 }">
                                                <span x-text="h.failed ? `${h.failed} · ${pct(h.failure_rate)}` : '0'"></span>
                                                <span class="ts-pg-cellsub" x-show="h.connection_errors" x-text="`${h.connection_errors} not answered`"></span>
                                            </td>
                                            <td class="ts-col-wide" x-text="h.client_errors"></td>
                                            <td class="ts-col-wide" :class="{ 'ts-perf-bad': h.last_failed_at }" x-text="hourLabel(h.last_failed_at)"></td>
                                            <td class="ts-col-wide" x-text="perfMs(h.p50)"></td>
                                            <td x-text="perfMs(h.p95)"></td>
                                            <td class="ts-col-wide" x-text="perfMs(h.max_ms)"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <details class="ts-legend" x-show="pages.http.data.hosts.length">
                            <summary>How these are measured</summary>
                            <dl>
                                <dt>Calls</dt><dd>Made with Laravel's HTTP client (<code>Http::</code>) in a request or a queued job. Each request or job counts its 10 busiest hosts.</dd>
                                <dt>Failed</dt><dd>Answered 5xx, or not answered at all (refused, timed out). A 4xx is counted apart: it is usually the caller's mistake.</dd>
                                <dt>p50, p95</dt><dd>Time to the answer, estimated from a histogram per hour. Calls not answered have no time.</dd>
                                <dt>Explore</dt><dd>A host opens the calls Telescope still holds, found by their <code>host:</code> tag; calls recorded before this version have none.</dd>
                            </dl>
                        </details>
                    </div>
                </template>
            </div>
        </section>
