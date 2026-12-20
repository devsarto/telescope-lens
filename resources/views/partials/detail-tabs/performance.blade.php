                            {{-- Performance tab --}}
                            <div class="ts-tab-content" x-show="detailTab === 'performance'" x-cloak>
                                <template x-if="timelineLoading">
                                    <div class="ts-loading"><div class="ts-spinner"></div> Loading performance data…</div>
                                </template>
                                <template x-if="!timelineLoading && timeline && timeline.summary">
                                    <div class="ts-perf-panel ts-perf-panel-tab">
                                        {{-- Status header --}}
                                        <div class="ts-perf-panel-head ts-perf-panel-head-static">
                                            <span style="display:flex;align-items:center;gap:.5rem">
                                                <span style="font-weight:700;font-size:.95rem">Performance</span>
                                                <span class="ts-perf-status">
                                                    <span class="ts-perf-status-dot" :class="perfStatus().level"></span>
                                                    <span x-text="perfStatus().label"></span>
                                                </span>
                                            </span>
                                            <span style="display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;font-size:.78rem">
                                                <span class="ts-perf-head-strong" x-text="`${timeline.duration_measured ? '' : '≈'}${fmtMs(timeline.duration_ms||0)}`"></span>
                                                <span class="ts-perf-head-muted" x-text="`${timeline.summary.total_queries||0}q · ${fmtMs(timeline.summary.total_db_ms||0)} db`"></span>
                                                <template x-if="(timeline.summary.slow_count||0)+(timeline.summary.n_plus_one||0) > 0">
                                                    <span style="color:#dc2626;font-weight:600" x-text="`${(timeline.summary.slow_count||0)+(timeline.summary.n_plus_one||0)} issue${((timeline.summary.slow_count||0)+(timeline.summary.n_plus_one||0))>1?'s':''}`"></span>
                                                </template>
                                                <template x-if="timeline.route && issuesEnabled">
                                                    <button type="button" class="ts-btn-sm ts-route-link" @click="openPerfRoute(timeline.route)"
                                                        :title="`Charts and requests of ${timeline.route.method} ${timeline.route.route}`"
                                                        x-text="`${timeline.route.method} ${timeline.route.route} on Performance →`"></button>
                                                </template>
                                                <template x-if="aiExplainAvailable">
                                                    <button class="ts-btn-sm ts-ai-explain-btn"
                                                            @click="loadAiExplain()"
                                                            :disabled="aiExplainLoading"
                                                            x-text="aiExplainLoading ? '✨ analysing…' : '✨ AI Explain'"></button>
                                                </template>
                                            </span>
                                        </div>

                                        {{-- Tiles --}}
                                        <div class="ts-perf-tiles">
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">Duration</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.duration_ms||0) > 2000 ? 'danger' : ((timeline.duration_ms||0) > 800 ? 'warn' : '')" x-text="(timeline.duration_measured ? '' : '≈') + fmtMs(timeline.duration_ms || 0)"></div>
                                                <div class="ts-perf-tile-sub" x-text="`${timeline.total} ${timeline.total === 1 ? 'event' : 'events'}`"></div>
                                            </div>
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">DB time</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.summary.total_db_ms||0) > 500 ? 'warn' : ''" x-text="fmtMs(timeline.summary.total_db_ms || 0)"></div>
                                                <div class="ts-perf-tile-sub" x-text="`${timeline.summary.total_queries||0} queries`"></div>
                                            </div>
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">Slow queries</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.summary.slow_count||0) > 0 ? 'danger' : ''" x-text="timeline.summary.slow_count || 0"></div>
                                                <div class="ts-perf-tile-sub">≥ slow threshold</div>
                                            </div>
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">N+1 groups</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.summary.n_plus_one||0) > 0 ? 'danger' : ''" x-text="timeline.summary.n_plus_one || 0"></div>
                                                <div class="ts-perf-tile-sub">repeated patterns</div>
                                            </div>
                                            <div class="ts-perf-tile">
                                                <div class="ts-perf-tile-label">Duplicates</div>
                                                <div class="ts-perf-tile-value" :class="(timeline.summary.duplicate_groups||0) > 0 ? 'warn' : ''" x-text="timeline.summary.duplicate_groups || 0"></div>
                                                <div class="ts-perf-tile-sub">distinct groups</div>
                                            </div>
                                            <template x-if="timeline.summary.peak_memory_kb">
                                                <div class="ts-perf-tile">
                                                    <div class="ts-perf-tile-label">Peak memory</div>
                                                    <div class="ts-perf-tile-value" x-text="`${(timeline.summary.peak_memory_kb/1024).toFixed(1)} MB`"></div>
                                                    <div class="ts-perf-tile-sub">across batch</div>
                                                </div>
                                            </template>
                                        </div>

                                        {{-- Issues --}}
                                        <template x-if="timelineIssues.length > 0 && !(timelineIssues.length === 1 && timelineIssues[0].type === 'ok')">
                                            <div class="ts-perf-section">
                                                <div class="ts-perf-section-title">Issues detected</div>
                                                <template x-for="issue in timelineIssues" :key="issue.type + (issue.message || issue.description)">
                                                    <div class="ts-perf-issue-row">
                                                        <span class="ts-perf-status-dot" :class="issue.severity === 'high' ? 'high' : (issue.severity === 'medium' ? 'warn' : 'ok')"></span>
                                                        <div>
                                                            <div class="ts-perf-issue-type" x-text="(issue.type||'').replace(/_/g,' ')"></div>
                                                            <div class="ts-perf-issue-msg" x-text="issue.message || issue.description"></div>
                                                        </div>
                                                        <div></div>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>

                                        {{-- Top slow queries --}}
                                        <template x-if="topSlowQueries().length > 0">
                                            <div class="ts-perf-section">
                                                <div class="ts-perf-section-title" x-text="`Slowest queries (top ${topSlowQueries().length})`"></div>
                                                <template x-for="q in topSlowQueries()" :key="q.uuid">
                                                    <div class="ts-perf-offender">
                                                        <div class="ts-perf-offender-time" x-text="fmtMs(q.duration_own_ms)"></div>
                                                        <div>
                                                            <div class="ts-perf-offender-sql" x-text="(q.content && (q.content.sql || q.content.query)) || entryTitle(q)"></div>
                                                            <div class="ts-perf-offender-meta">
                                                                <span x-show="q.origin" x-text="originLabel(q.origin)"></span>
                                                                <span x-show="q.content && q.content.connection" x-text="` · ${q.content && q.content.connection}`"></span>
                                                            </div>
                                                        </div>
                                                        <button class="ts-perf-offender-jump" @click.stop="goToTimelineEntry(q.uuid)">go to timeline ↗</button>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>

                                        {{-- Top duplicate groups --}}
                                        <template x-if="topDuplicateGroups().length > 0">
                                            <div class="ts-perf-section">
                                                <div class="ts-perf-section-title" x-text="`Duplicate query groups (top ${topDuplicateGroups().length})`"></div>
                                                <template x-for="g in topDuplicateGroups()" :key="g.key">
                                                    <div class="ts-perf-offender">
                                                        <div class="ts-perf-offender-time" :style="g.is_n_plus_one ? '' : 'color:#b45309'" x-text="`×${g.count}`"></div>
                                                        <div>
                                                            <div class="ts-perf-offender-sql" x-text="g.sample"></div>
                                                            <div class="ts-perf-offender-meta">
                                                                <span x-text="`${fmtMs(g.total_ms)} total`"></span>
                                                                <span x-show="g.is_n_plus_one" style="color:#dc2626;font-weight:700"> · N+1</span>
                                                                <span x-show="g.origin" x-text="` · ${originLabel(g.origin)}`"></span>
                                                            </div>
                                                        </div>
                                                        <button class="ts-perf-offender-jump" @click.stop="goToTimelineEntry(g.first_uuid)">go to timeline ↗</button>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>

                                        {{-- AI Explain output --}}
                                        <template x-if="aiExplain">
                                            <div class="ts-perf-section ts-ai-explain-section">
                                                <div class="ts-perf-section-title" style="display:flex;align-items:center;gap:.4rem">
                                                    <span>✨ AI analysis</span>
                                                    <button class="ts-btn-sm ts-ai-dismiss" @click="aiExplain = null">dismiss</button>
                                                </div>
                                                <template x-if="aiExplain.available">
                                                    <div class="ts-ai-explain-body" x-html="renderMarkdown(aiExplain.explanation || '')"></div>
                                                </template>
                                                <template x-if="!aiExplain.available">
                                                    <div class="ts-perf-issue-msg" x-text="aiExplain.reason || 'AI explain unavailable.'"></div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                                <template x-if="!timelineLoading && timeline && !timeline.summary">
                                    <div class="ts-empty" style="padding:1.5rem;text-align:center">
                                        No performance data for this batch.
                                    </div>
                                </template>
                            </div>
