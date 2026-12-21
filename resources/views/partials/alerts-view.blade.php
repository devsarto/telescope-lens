        {{-- ─── Alerts: what was sent, when, to which channel, why, and whether it got there ── --}}
        <section class="ts-view ts-pg" x-show="view === 'alerts'" x-cloak>
            @include('telescope-lens::partials.page-head', ['page' => 'alerts', 'title' => 'Alerts',
                'sub' => 'Every alert and notice Lens sent: to which channel, why, and whether it got there.',
                'periods' => [[24, '24 hours'], [168, '7 days'], [720, '30 days']]])

            <div class="ts-pg-body">
                @include('telescope-lens::partials.page-state', ['page' => 'alerts'])

                <template x-if="pages.alerts.data">
                    <div style="display: contents">
                        <div class="ts-pg-note" x-show="!pages.alerts.data.enabled">Alerts are off (<code>TELESCOPE_LENS_ALERTS=false</code>): nothing is sent.</div>

                        <div class="ts-pg-summary" x-show="pages.alerts.data.channels.length">
                            <button type="button" class="ts-pg-stat" :aria-pressed="!alertsFailedOnly" @click="setAlertsFailedOnly(false)">
                                <span class="ts-pg-stat-label">Sent</span>
                                <span class="ts-pg-stat-value" x-text="compactNumber(pages.alerts.data.summary.sent)"></span>
                                <span class="ts-pg-stat-sub" x-text="plural(pages.alerts.data.channels.length, 'channel')"></span>
                            </button>
                            <button type="button" class="ts-pg-stat" :aria-pressed="alertsFailedOnly" @click="setAlertsFailedOnly(true)">
                                <span class="ts-pg-stat-label">Did not get through</span>
                                <span class="ts-pg-stat-value" :class="{ danger: pages.alerts.data.summary.failed > 0 }" x-text="compactNumber(pages.alerts.data.summary.failed)"></span>
                                <span class="ts-pg-stat-sub" x-text="pages.alerts.data.summary.failed ? 'click to list them' : 'every one delivered'"></span>
                            </button>
                            <template x-for="c in pages.alerts.data.channels" :key="c.channel">
                                <div class="ts-pg-stat" style="cursor: default">
                                    <span class="ts-pg-stat-label" x-text="`${c.channel} · ${c.type}`"></span>
                                    <span class="ts-pg-stat-value" :class="{ danger: c.failed > 0 }" x-text="c.failed ? `${c.failed} of ${c.sent} failed` : compactNumber(c.sent)"></span>
                                    <span class="ts-pg-stat-sub" x-text="`last ${relativeTime(c.last_sent_at)}`"></span>
                                </div>
                            </template>
                        </div>

                        <p class="ts-pg-empty" x-show="!pages.alerts.data.sent.length"
                            x-text="alertsFailedOnly ? 'Every alert in this period got through.' : 'No alert was sent in this period. Alerts sent before this version of Lens are not listed.'"></p>

                        <div class="ts-perf-table-wrap" x-show="pages.alerts.data.sent.length" :class="{ 'ts-stale': pages.alerts.status === 'refreshing' }">
                            <table class="ts-perf-table ts-pg-table">
                                <thead>
                                    <tr>
                                        <th class="left" scope="col">Sent</th>
                                        <th class="left" scope="col">Channel</th>
                                        <th class="left ts-col-wide" scope="col">Why</th>
                                        <th class="left" scope="col">What</th>
                                        <th class="left" scope="col">Delivery</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="s in pages.alerts.data.sent" :key="s.id">
                                        <tr class="ts-perf-row" :tabindex="s.issue_id ? 0 : -1" :data-nav-row="s.issue_id ? '' : null"
                                            @click="s.issue_id && openIssue(s.issue_id)" @keydown.enter="s.issue_id && openIssue(s.issue_id)"
                                            :title="s.issue_id ? 'Open the issue' : ''" :style="s.issue_id ? '' : 'cursor: default'">
                                            <td class="left" :title="relativeTime(s.sent_at)" x-text="clockTime(s.sent_at)"></td>
                                            <td class="left"><span x-text="s.channel"></span> <span class="ts-pg-meta" x-text="s.type"></span></td>
                                            <td class="left ts-col-wide" x-text="alertReason(s.reason)"></td>
                                            <td class="left"><span class="ts-pg-err" style="display: inline-block; max-width: 48ch" :title="s.headline" x-text="s.headline"></span></td>
                                            <td class="left">
                                                <span class="ts-outcome" :class="s.delivered ? 'processed' : 'failed'" x-text="s.delivered ? 'Delivered' : 'Failed'"></span>
                                                <span class="ts-pg-cellsub" style="white-space: normal; max-width: 40ch" x-show="s.error" x-text="s.error"></span>
                                            </td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </template>
            </div>
        </section>
