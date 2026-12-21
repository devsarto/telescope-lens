        {{-- ─── Overview: what needs attention now, and nothing that is fine ──────── --}}
        <section class="ts-view ts-pg" x-show="view === 'overview'" x-cloak>
            @include('telescope-lens::partials.page-head', ['page' => 'overview', 'title' => 'Overview',
                'sub' => 'What needs attention: new and returning issues, failing jobs and tasks, failing routes and calls. What is fine stays off this page.'])

            <div class="ts-pg-body">
                <div class="ts-ov">
                    @include('telescope-lens::partials.page-state', ['page' => 'overview'])

                    <template x-if="pages.overview.data">
                        <div style="display: flex; flex-direction: column; gap: 16px" :class="{ 'ts-stale': pages.overview.status === 'refreshing' }">
                            <div class="ts-ov-status" :class="{ quiet: !overviewGroups().length }">
                                <h3 x-text="overviewHeadline()"></h3>
                                <p x-show="!pages.overview.data.performance">Jobs, routes and outgoing calls are left out: performance recording is off (<code>TELESCOPE_LENS_PERFORMANCE=true</code>).</p>
                            </div>

                            <div class="ts-attn" x-show="overviewGroups().length">
                                <template x-for="g in overviewGroups()" :key="g.key">
                                    <section class="ts-attn-group" :class="g.tone" :aria-label="g.title">
                                        <div class="ts-attn-head">
                                            <h4 x-text="g.title"></h4>
                                            <span class="ts-attn-count" x-text="compactNumber(g.count)"></span>
                                            <button type="button" class="ts-link" @click="g.more[1]()" x-text="g.count > g.rows.length ? `All ${compactNumber(g.count)} on ${g.more[0]}` : `Open ${g.more[0]}`"></button>
                                        </div>
                                        <template x-for="(row, i) in g.rows" :key="g.key + i">
                                            <button type="button" class="ts-attn-row" data-nav-row @click="row.open()">
                                                <span class="ts-attn-main" x-html="row.main"></span>
                                                <span class="ts-attn-fig" :class="{ danger: row.danger }" x-text="row.fig"></span>
                                                <span class="ts-attn-sub" x-show="row.sub" x-text="row.sub"></span>
                                            </button>
                                        </template>
                                    </section>
                                </template>
                            </div>

                            <template x-if="pages.overview.data.release">
                                <div style="display: contents">
                                    <h3 class="ts-ov-section-title">Latest release</h3>
                                    <div class="ts-ov-release">
                                        <strong x-text="pages.overview.data.release.version"></strong>
                                        <span class="ts-pg-meta" x-text="[pages.overview.data.release.environment, pages.overview.data.release.deployed_at ? `deployed ${relativeTime(pages.overview.data.release.deployed_at)}` : `first seen ${relativeTime(pages.overview.data.release.first_seen_at)}`].filter(Boolean).join(' · ')"></span>
                                        <span x-text="`${plural(pages.overview.data.release.new_issues, 'new issue')} · ${plural(pages.overview.data.release.open_issues, 'open issue')} last seen in it`"></span>
                                        <button type="button" class="ts-link" style="margin-left: auto" @click="openRelease(pages.overview.data.release)">See its issues</button>
                                    </div>
                                </div>
                            </template>

                            <template x-if="pages.overview.data.health">
                                <div class="ts-ov-health" aria-label="Health in this period">
                                    <span x-show="pages.overview.data.health.requests != null">Requests <b x-text="compactNumber(pages.overview.data.health.requests || 0)"></b></span>
                                    <span x-show="pages.overview.data.health.requests">5xx <b x-text="pct(pages.overview.data.health.request_errors)"></b></span>
                                    <span x-show="pages.overview.data.health.requests">p95 <b x-text="perfMs(pages.overview.data.health.request_p95)"></b></span>
                                    <span x-show="pages.overview.data.health.job_attempts != null">Job attempts <b x-text="compactNumber(pages.overview.data.health.job_attempts || 0)"></b></span>
                                    <span x-show="pages.overview.data.health.job_attempts">Jobs failed <b x-text="pct(pages.overview.data.health.job_failures)"></b></span>
                                    <span>Exceptions <b x-text="compactNumber(pages.overview.data.health.issue_events || 0)"></b></span>
                                    <span>Open issues <b x-text="compactNumber(pages.overview.data.health.open_issues || 0)"></b></span>
                                </div>
                            </template>
                        </div>
                    </template>
                </div>
            </div>
        </section>
