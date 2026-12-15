        {{-- ─── Issues view: grouped exceptions with a lifecycle ───────────── --}}
        <div class="ts-view" x-show="view === 'issues'" x-cloak>

            <div class="ts-toolbar ts-issues-toolbar">
                <div class="ts-search-wrap">
                    <input class="ts-search-input" x-model="issueQuery" @keyup.enter="loadIssues()"
                        placeholder="Search issues by exception, message, route or file…" x-ref="issueSearchInput" />
                </div>

                <div class="ts-seg" role="tablist" aria-label="Issue status">
                    <template x-for="tab in [['unresolved','Unresolved'],['resolved','Resolved'],['ignored','Ignored'],['all','All']]" :key="tab[0]">
                        <button type="button" class="ts-seg-btn" role="tab"
                            :class="{ active: issueStatus === tab[0] }" :aria-selected="issueStatus === tab[0]"
                            @click="setIssueStatusFilter(tab[0])">
                            <span x-text="tab[1]"></span>
                            <span class="ts-seg-count" x-show="tab[0] !== 'all'" x-text="compactNumber(issueCounts[tab[0]] || 0)"></span>
                        </button>
                    </template>
                </div>

                <select class="ts-filter-input ts-issue-sort" x-model="issueSort" @change="loadIssues()" aria-label="Sort issues">
                    <option value="last_seen">Last seen</option>
                    <option value="first_seen">First seen</option>
                    <option value="occurrences">Most frequent</option>
                    <option value="users">Most users</option>
                </select>

                <button class="ts-btn ts-btn-muted" @click="loadIssues()">Refresh</button>
            </div>

            <div class="ts-panels" @mouseup="endResize()" @mouseleave="endResize()" @mousemove="onResize($event)">

                {{-- ─── Issue list ─────────────────────────────── --}}
                <section class="ts-results-panel">
                    <div class="ts-results-header">
                        <span x-text="issuesLoading ? 'Loading…' : `${issuesTotal} issue${issuesTotal === 1 ? '' : 's'}`"></span>
                        <span class="ts-issue-legend">occurrences per hour, last 24h</span>
                    </div>

                    <template x-if="issuesLoading && issues.length === 0">
                        <div class="ts-loading"><div class="ts-spinner"></div> Loading…</div>
                    </template>

                    <template x-if="!issuesLoading && issuesError">
                        <div class="ts-empty" x-text="issuesError"></div>
                    </template>

                    <template x-if="!issuesLoading && !issuesError && issues.length === 0">
                        <div class="ts-empty">
                            <div x-show="issueStatus === 'unresolved' && !issueQuery" style="font-weight:600;margin-bottom:.25rem">No open issues</div>
                            <div x-text="issueQuery ? 'No issues match this search.' : (issueStatus === 'unresolved'
                                ? 'Exceptions recorded by Telescope will be grouped here.' : 'Nothing here yet.')"></div>
                        </div>
                    </template>

                    <template x-for="issue in issues" :key="issue.id">
                        <button class="ts-entry-row ts-issue-row"
                            :class="{ selected: selectedIssue && selectedIssue.id === issue.id }"
                            @click="selectIssue(issue.id)">
                            <div class="ts-issue-main">
                                <div class="ts-issue-head">
                                    <span class="ts-issue-class" x-text="issue.short_class" :title="issue.exception_class"></span>
                                    <template x-for="badge in issueBadges(issue)" :key="badge.label">
                                        <span class="ts-issue-badge" :class="badge.cls" x-text="badge.label"></span>
                                    </template>
                                </div>
                                <div class="ts-issue-message" x-text="issue.message || '(no message)'"></div>
                                <div class="ts-issue-meta">
                                    <span x-show="issue.culprit" x-text="issue.culprit"></span>
                                    <span x-show="issue.culprit && issue.file" aria-hidden="true">·</span>
                                    <span x-show="issue.file" class="ts-issue-mono" x-text="issueLocation(issue)"></span>
                                </div>
                            </div>

                            <div class="ts-issue-side">
                                <div class="ts-spark" aria-hidden="true">
                                    <template x-for="(h, i) in sparkBars(issue.trend)" :key="i">
                                        <span class="ts-spark-bar" :class="{ now: i === 23 }" :style="`height:${h}%`"></span>
                                    </template>
                                </div>
                                <div class="ts-issue-numbers">
                                    <span class="ts-issue-count" x-text="compactNumber(issue.occurrences)" :title="`${issue.occurrences} occurrences`"></span>
                                    <span class="ts-issue-users" x-text="`${compactNumber(issue.users_affected)} user${issue.users_affected === 1 ? '' : 's'}`"></span>
                                </div>
                                <div class="ts-acc-time" x-text="relativeTime(issue.last_seen_at)" :title="fullTime(issue.last_seen_at)"></div>
                            </div>
                        </button>
                    </template>

                    <template x-if="issuesHasMore && !issuesLoading && !issuesLoadingMore">
                        <button class="ts-load-more" @click="loadMoreIssues()">Load more…</button>
                    </template>
                    <template x-if="issuesLoadingMore">
                        <div class="ts-loading" style="justify-content:center"><div class="ts-spinner"></div> Loading more…</div>
                    </template>
                </section>

                <div class="ts-resize-handle" @mousedown="startResize($event, 'issuePanel')" title="Drag to resize"></div>

                {{-- ─── Issue detail ───────────────────────────── --}}
                <aside class="ts-detail-panel" x-ref="issuePanel">
                    <template x-if="!selectedIssue && !issueLoading">
                        <div class="ts-detail-empty">
                            <svg width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z"/>
                            </svg>
                            <span>Select an issue to inspect</span>
                        </div>
                    </template>

                    <template x-if="issueLoading && !selectedIssue">
                        <div class="ts-loading"><div class="ts-spinner"></div> Loading issue…</div>
                    </template>

                    <template x-if="selectedIssue">
                        <div class="ts-issue-detail">

                            {{-- Header --}}
                            <div class="ts-issue-detail-head">
                                <div style="min-width:0">
                                    <div class="ts-issue-head">
                                        <span class="ts-issue-status" :class="selectedIssue.status" x-text="selectedIssue.status"></span>
                                        <template x-for="badge in issueBadges(selectedIssue).filter(b => !['Resolved','Ignored'].includes(b.label))" :key="badge.label">
                                            <span class="ts-issue-badge" :class="badge.cls" x-text="badge.label"></span>
                                        </template>
                                        <span class="ts-issue-id" x-text="`#${selectedIssue.id} · ${selectedIssue.environment}`"></span>
                                    </div>
                                    <h2 class="ts-issue-title" x-text="selectedIssue.exception_class"></h2>
                                    <p class="ts-issue-detail-message" x-text="selectedIssue.message || '(no message)'"></p>
                                </div>
                                <div class="ts-issue-actions">
                                    <template x-if="selectedIssue.status === 'unresolved'">
                                        <button class="ts-btn ts-btn-primary" :disabled="issueBusy" @click="changeIssueStatus('resolved')">Resolve</button>
                                    </template>
                                    <template x-if="selectedIssue.status === 'unresolved'">
                                        <button class="ts-btn ts-btn-muted" :disabled="issueBusy" @click="changeIssueStatus('ignored')"
                                            title="Keep counting, but stop alerting and hide from the open list">Ignore</button>
                                    </template>
                                    <template x-if="selectedIssue.status !== 'unresolved'">
                                        <button class="ts-btn ts-btn-muted" :disabled="issueBusy" @click="changeIssueStatus('unresolved')">Reopen</button>
                                    </template>
                                </div>
                            </div>

                            {{-- Numbers --}}
                            <div class="ts-issue-tiles">
                                <div class="ts-issue-tile">
                                    <div class="ts-issue-tile-label">Occurrences</div>
                                    <div class="ts-issue-tile-value" x-text="selectedIssue.occurrences.toLocaleString()"></div>
                                </div>
                                <div class="ts-issue-tile">
                                    <div class="ts-issue-tile-label">Users affected</div>
                                    <div class="ts-issue-tile-value" x-text="selectedIssue.users_affected.toLocaleString()"></div>
                                </div>
                                <div class="ts-issue-tile">
                                    <div class="ts-issue-tile-label">First seen</div>
                                    <div class="ts-issue-tile-value small" x-text="relativeTime(selectedIssue.first_seen_at)" :title="fullTime(selectedIssue.first_seen_at)"></div>
                                    <div class="ts-issue-tile-sub" x-show="selectedIssue.first_release" x-text="`in ${selectedIssue.first_release}`"></div>
                                </div>
                                <div class="ts-issue-tile">
                                    <div class="ts-issue-tile-label">Last seen</div>
                                    <div class="ts-issue-tile-value small" x-text="relativeTime(selectedIssue.last_seen_at)" :title="fullTime(selectedIssue.last_seen_at)"></div>
                                    <div class="ts-issue-tile-sub" x-show="selectedIssue.last_release" x-text="`in ${selectedIssue.last_release}`"></div>
                                </div>
                            </div>

                            <div class="ts-issue-note" x-show="selectedIssue.status === 'resolved'">
                                Resolved <span x-text="relativeTime(selectedIssue.resolved_at)"></span>
                                <span x-show="selectedIssue.resolved_by" x-text="`by ${selectedIssue.resolved_by}`"></span><span
                                    x-show="selectedIssue.resolved_in_release" x-text="` (release ${selectedIssue.resolved_in_release})`"></span>.
                                It reopens automatically, with an alert, if it happens again.
                            </div>
                            <div class="ts-issue-note danger" x-show="selectedIssue.is_regression">
                                Came back <span x-text="relativeTime(selectedIssue.regressed_at)"></span> after being resolved
                                <span x-show="selectedIssue.regressions > 1" x-text="`(${selectedIssue.regressions} times in total)`"></span>.
                            </div>

                            {{-- Occurrences over time --}}
                            <section class="ts-issue-section">
                                <div class="ts-issue-section-head">
                                    <h3 class="ts-detail-section-title" style="margin:0">Occurrences</h3>
                                    <div class="ts-seg ts-seg-sm">
                                        <button type="button" class="ts-seg-btn" :class="{ active: issueChart === '24h' }" @click="issueChart = '24h'">24 hours</button>
                                        <button type="button" class="ts-seg-btn" :class="{ active: issueChart === '14d' }" @click="issueChart = '14d'">14 days</button>
                                    </div>
                                </div>
                                <div class="ts-ichart" role="img"
                                    :aria-label="`${issueChartTotal()} occurrences in the last ${issueChart === '24h' ? '24 hours' : '14 days'}, peak ${issueChartMax()} per ${issueChart === '24h' ? 'hour' : 'day'}`">
                                    <div class="ts-ichart-max" x-text="issueChartMax() > 0 ? `peak ${issueChartMax().toLocaleString()}` : 'no occurrences'"></div>
                                    <div class="ts-ichart-plot">
                                        <template x-for="(point, i) in issueChartPoints()" :key="issueChart + i">
                                            <div class="ts-ichart-col" tabindex="0"
                                                :class="{ 'tip-left': i < 3, 'tip-right': i > issueChartPoints().length - 4 }"
                                                :data-tip="`${point.count.toLocaleString()} · ${point.label}`"
                                                :aria-label="`${point.label}: ${point.count} occurrences`">
                                                <div class="ts-ichart-bar" :style="`height:${point.height}%`"></div>
                                            </div>
                                        </template>
                                    </div>
                                    <div class="ts-ichart-axis">
                                        <span x-text="issueChartPoints()[0]?.label"></span>
                                        <span x-text="`${issueChartTotal().toLocaleString()} in this period`"></span>
                                        <span x-text="issueChart === '24h' ? 'now' : 'today'"></span>
                                    </div>
                                </div>
                            </section>

                            {{-- Where --}}
                            <section class="ts-issue-section">
                                <h3 class="ts-detail-section-title">Latest occurrence</h3>
                                <table class="ts-kv-table">
                                    <tr x-show="selectedIssue.culprit"><td class="ts-kv-key">While</td><td class="ts-kv-val" x-text="selectedIssue.culprit"></td></tr>
                                    <tr x-show="selectedIssue.sample?.request?.action"><td class="ts-kv-key">Action</td><td class="ts-kv-val ts-issue-mono" x-text="selectedIssue.sample?.request?.action"></td></tr>
                                    <tr x-show="selectedIssue.sample?.request?.status"><td class="ts-kv-key">Response</td><td class="ts-kv-val" x-text="selectedIssue.sample?.request?.status"></td></tr>
                                    <tr x-show="selectedIssue.file"><td class="ts-kv-key" x-text="issueThrownInVendor() ? 'In your code' : 'Thrown at'"></td><td class="ts-kv-val ts-issue-mono" x-text="issueLocation(selectedIssue)"></td></tr>
                                    <tr x-show="issueThrownInVendor()"><td class="ts-kv-key">Thrown at</td><td class="ts-kv-val ts-issue-mono" x-text="issueThrowSite()"></td></tr>
                                    <tr x-show="selectedIssue.sample?.user_id"><td class="ts-kv-key">User</td><td class="ts-kv-val" x-text="`id ${selectedIssue.sample?.user_id}`"></td></tr>
                                    <tr x-show="selectedIssue.sample?.hostname"><td class="ts-kv-key">Host</td><td class="ts-kv-val" x-text="selectedIssue.sample?.hostname"></td></tr>
                                    <tr><td class="ts-kv-key">When</td><td class="ts-kv-val" x-text="fullTime(selectedIssue.last_seen_at)"></td></tr>
                                </table>
                            </section>

                            {{-- Code at the throw site --}}
                            <section class="ts-issue-section" x-show="issuePreviewLines().length > 0">
                                <h3 class="ts-detail-section-title">Code <span class="ts-issue-code-file" x-text="issueThrowSite()"></span></h3>
                                <div class="ts-issue-code">
                                    <template x-for="row in issuePreviewLines()" :key="row.n">
                                        <div class="ts-issue-code-line" :class="{ hit: row.n === issueThrowLine() }">
                                            <span class="ts-issue-code-n" x-text="row.n"></span>
                                            <span class="ts-issue-code-src" x-text="row.code"></span>
                                        </div>
                                    </template>
                                </div>
                            </section>

                            {{-- Stack trace --}}
                            <section class="ts-issue-section" x-show="(selectedIssue.sample?.frames || []).length > 0">
                                <div class="ts-issue-section-head">
                                    <h3 class="ts-detail-section-title" style="margin:0">Stack trace</h3>
                                    <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" @click="issueStackOpen = !issueStackOpen"
                                        x-text="issueStackOpen ? 'Application frames only' : `All ${selectedIssue.sample?.frames_total || selectedIssue.sample?.frames?.length} frames`"></button>
                                </div>
                                <div class="ts-stack-wrap">
                                    <template x-for="(frame, idx) in issueVisibleFrames()" :key="idx">
                                        <div class="ts-stack-frame" :class="frame.in_app ? 'app' : 'vendor'">
                                            <div class="ts-stack-frame-gutter"></div>
                                            <div class="ts-stack-frame-body">
                                                <template x-if="frameSymbol(frame)">
                                                    <div>
                                                        <div class="ts-stack-class-short" x-text="frameSymbol(frame).cls"></div>
                                                        <div class="ts-stack-method-row">
                                                            <span class="ts-stack-method" x-text="frameSymbol(frame).method + '()'"></span>
                                                            <span class="ts-stack-ns" x-text="frameSymbol(frame).ns"></span>
                                                        </div>
                                                    </div>
                                                </template>
                                                <div class="ts-stack-location">
                                                    <span x-text="frame.file"></span><span x-show="frame.line" x-text="':' + frame.line" class="ts-stack-line-badge"></span>
                                                </div>
                                            </div>
                                        </div>
                                    </template>
                                </div>
                            </section>

                            {{-- AI root cause --}}
                            <section class="ts-issue-section">
                                <div class="ts-issue-section-head">
                                    <h3 class="ts-detail-section-title" style="margin:0">AI root cause</h3>
                                    <button type="button" class="ts-ai-explain-btn" :disabled="issueAnalysisLoading"
                                        @click="analyseIssue(!!selectedIssue.ai_analysis)"
                                        x-text="issueAnalysisLoading ? 'Analysing…' : (selectedIssue.ai_analysis ? 'Regenerate' : '✨ Analyse')"></button>
                                </div>
                                <template x-if="selectedIssue.ai_analysis">
                                    <div>
                                        <div class="ts-ai-explain-body ts-issue-analysis" x-html="renderMarkdown(selectedIssue.ai_analysis)"></div>
                                        <div class="ts-issue-tile-sub" x-text="`Generated ${relativeTime(selectedIssue.ai_analysed_at)} from this issue's stack and source. Check it against the code before acting on it.`"></div>
                                    </div>
                                </template>
                                <template x-if="!selectedIssue.ai_analysis && !issueAnalysisNote">
                                    <div class="ts-issue-tile-sub">Sends the exception, stack and a few lines of source around the application frames to your configured LLM provider, with secrets and e-mail addresses masked.</div>
                                </template>
                                <div class="ts-issue-note" x-show="issueAnalysisNote" x-text="issueAnalysisNote"></div>
                            </section>

                            {{-- Recent occurrences --}}
                            <section class="ts-issue-section" x-show="(selectedIssue.events || []).length > 0">
                                <h3 class="ts-detail-section-title">Recent occurrences</h3>
                                <div class="ts-issue-events">
                                    <template x-for="event in selectedIssue.events" :key="event.entry_uuid + event.occurred_at">
                                        <div class="ts-issue-event">
                                            <div style="min-width:0">
                                                <div class="ts-issue-event-top">
                                                    <span x-text="fullTime(event.occurred_at)"></span>
                                                    <span x-show="event.user_id" x-text="`user ${event.user_id}`"></span>
                                                    <span x-show="event.release" class="ts-issue-mono" x-text="event.release"></span>
                                                </div>
                                                <div class="ts-issue-event-msg" x-text="event.culprit || event.message"></div>
                                            </div>
                                            <template x-if="event.in_telescope && event.batch_id">
                                                <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" @click="openOccurrence(event)"
                                                    title="Open the full request / job timeline in Explore">Open batch</button>
                                            </template>
                                            <template x-if="!event.in_telescope">
                                                <span class="ts-issue-pruned" title="Telescope has pruned the entries of this occurrence">pruned</span>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </section>

                        </div>
                    </template>
                </aside>
            </div>
        </div>
