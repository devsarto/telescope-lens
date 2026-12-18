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

            </div>

            {{-- One row of filter menus: each shows how many issues every choice would leave. --}}
            <div class="ts-fbar" @keydown.escape="openIssueMenu = ''">
                <template x-for="def in issueFilterDefs()" :key="def.key">
                    <div class="ts-fmenu" @click.outside="openIssueMenu === def.key && (openIssueMenu = '')">
                        <button type="button" class="ts-fpill" :class="{ active: issueFilters[def.key] }"
                            :aria-expanded="openIssueMenu === def.key" @click="openIssueMenu = openIssueMenu === def.key ? '' : def.key">
                            <span class="ts-fpill-label" x-text="def.label"></span>
                            <span class="ts-fpill-value" x-show="issueFilters[def.key]" x-text="def.name(issueFilters[def.key])"></span>
                            <svg width="10" height="10" viewBox="0 0 10 10" aria-hidden="true"><path d="M2 3.5 5 6.5 8 3.5" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
                        </button>
                        <div class="ts-fmenu-list" x-show="openIssueMenu === def.key" x-cloak role="menu">
                            <button type="button" class="ts-fmenu-item" :class="{ on: !issueFilters[def.key] }" @click="setIssueFilter(def.key, ''); openIssueMenu = ''">
                                <span x-text="def.any"></span>
                            </button>
                            <template x-for="opt in def.options" :key="opt.value">
                                <button type="button" class="ts-fmenu-item" :class="{ on: issueFilters[def.key] === opt.value }"
                                    @click="setIssueFilter(def.key, opt.value); openIssueMenu = ''">
                                    <span class="ts-fmenu-dot" x-show="def.key === 'level'" :class="`lvl-${opt.value}`"></span>
                                    <span x-text="def.name(opt.value)"></span>
                                    <span class="ts-fmenu-count" x-text="compactNumber(opt.count)"></span>
                                </button>
                            </template>
                            <div class="ts-fmenu-empty" x-show="def.options.length === 0">Nothing to filter by yet</div>
                        </div>
                    </div>
                </template>

                <span class="ts-issue-chip" x-show="issueFilters.tag" x-cloak>
                    <span x-text="issueFilters.tag"></span>
                    <button type="button" @click="setIssueFilter('tag', '')" aria-label="Remove tag filter">×</button>
                </span>
                <button type="button" class="ts-fclear" x-show="issueFiltersActive()" x-cloak @click="clearIssueFilters()">Clear all</button>

                <div class="ts-fmenu ts-fsort" @click.outside="openIssueMenu === 'sort' && (openIssueMenu = '')">
                    <button type="button" class="ts-fpill" :aria-expanded="openIssueMenu === 'sort'" @click="openIssueMenu = openIssueMenu === 'sort' ? '' : 'sort'">
                        <span class="ts-fpill-label">Sort</span>
                        <span class="ts-fpill-value" x-text="issueSorts[issueSort]"></span>
                        <svg width="10" height="10" viewBox="0 0 10 10" aria-hidden="true"><path d="M2 3.5 5 6.5 8 3.5" fill="none" stroke="currentColor" stroke-width="1.4"/></svg>
                    </button>
                    <div class="ts-fmenu-list ts-fmenu-right" x-show="openIssueMenu === 'sort'" x-cloak role="menu">
                        <template x-for="(label, key) in issueSorts" :key="key">
                            <button type="button" class="ts-fmenu-item" :class="{ on: issueSort === key }" @click="issueSort = key; openIssueMenu = ''; loadIssues()">
                                <span x-text="label"></span>
                            </button>
                        </template>
                    </div>
                </div>
            </div>

            <div class="ts-panels" @mouseup="endResize()" @mouseleave="endResize()" @mousemove="onResize($event)">

                {{-- ─── Issue list ─────────────────────────────── --}}
                <section class="ts-results-panel">
                    <div class="ts-results-header">
                        <span class="ts-issue-count-head">
                            <label class="ts-issue-check" x-show="issues.length > 0" title="Select all shown">
                                <input type="checkbox" :checked="issues.length > 0 && selectedIssueIds.length === issues.length"
                                    :indeterminate="selectedIssueIds.length > 0 && selectedIssueIds.length < issues.length" @change="toggleAllIssues()">
                            </label>
                            <span x-text="issuesLoading ? 'Loading…' : `${issuesTotal} issue${issuesTotal === 1 ? '' : 's'}`"></span>
                        </span>
                        <span class="ts-issue-legend">occurrences per hour, last 24h</span>
                    </div>

                    <div class="ts-issue-bulk" x-show="selectedIssueIds.length > 0" x-cloak>
                        <span x-text="`${selectedIssueIds.length} selected`"></span>
                        <button type="button" class="ts-btn ts-btn-primary ts-btn-sm" :disabled="bulkBusy" @click="bulkIssues('resolved')">Resolve</button>
                        <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" :disabled="bulkBusy" @click="bulkIssues('ignored')">Ignore</button>
                        <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" :disabled="bulkBusy" @click="bulkIssues('unresolved')">Reopen</button>
                        <button type="button" class="ts-btn ts-btn-danger ts-btn-sm" :disabled="bulkBusy" @click="bulkIssues('delete')">Delete</button>
                        <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" @click="selectedIssueIds = []">Cancel</button>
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
                      <div class="ts-issue-row-wrap">
                        <label class="ts-issue-check" :title="`Select #${issue.id}`">
                            <input type="checkbox" :checked="selectedIssueIds.includes(issue.id)" @change="toggleIssueSelected(issue.id)">
                        </label>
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
                                    <span x-show="issue.assignee" class="ts-issue-assignee" x-text="issue.assignee ? `→ ${issue.assignee}` : ''"></span>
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
                                    <span class="ts-issue-users" x-show="issue.users_affected > 0" x-text="`${compactNumber(issue.users_affected)} user${issue.users_affected === 1 ? '' : 's'}`"></span>
                                </div>
                                <div class="ts-acc-time" x-text="relativeTime(issue.last_seen_at)" :title="fullTime(issue.last_seen_at)"></div>
                            </div>
                        </button>
                      </div>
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
                        <div class="ts-overview">
                            <h3 class="ts-overview-title">Last 24 hours</h3>
                            <div class="ts-overview-stats">
                                <div class="ts-ostat"><span class="ts-ostat-n" x-text="compactNumber(issueOverview.events_24h || 0)"></span><span class="ts-ostat-l">occurrences</span></div>
                                <div class="ts-ostat"><span class="ts-ostat-n" x-text="issueOverview.new_24h || 0"></span><span class="ts-ostat-l">new issues</span></div>
                                <div class="ts-ostat" :class="{ warn: issueOverview.regressed_24h > 0 }"><span class="ts-ostat-n" x-text="issueOverview.regressed_24h || 0"></span><span class="ts-ostat-l">came back</span></div>
                                <div class="ts-ostat"><span class="ts-ostat-n" x-text="issueOverview.unresolved || 0"></span><span class="ts-ostat-l">open now</span></div>
                            </div>

                            <div class="ts-overview-levels" x-show="Object.keys(issueOverview.by_level || {}).length">
                                <span class="ts-ostat-l">Open issues by level</span>
                                <div class="ts-levelbar">
                                    <template x-for="lvl in overviewLevels()" :key="lvl.level">
                                        <span class="ts-levelbar-seg" :class="[`lvl-${lvl.level}`, { dim: issueFilters.level && issueFilters.level !== lvl.level }]" :style="`flex-grow:${lvl.n}`" :title="`${lvl.n} open ${lvl.level}`"></span>
                                    </template>
                                </div>
                                <div class="ts-levelbar-legend">
                                    <template x-for="lvl in overviewLevels()" :key="lvl.level">
                                        <button type="button" class="ts-levelbar-key" @click="pickOverviewLevel(lvl.level)"
                                            :class="{ active: issueFilters.level === lvl.level }" :aria-pressed="issueFilters.level === lvl.level"
                                            :title="issueFilters.level === lvl.level && issueStatus === 'unresolved' ? 'Show every level again' : `Show the ${lvl.n} open ${lvl.level} issues`">
                                            <span class="ts-fmenu-dot" :class="`lvl-${lvl.level}`"></span>
                                            <span x-text="`${lvl.level} ${lvl.n}`"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>

                            <h3 class="ts-overview-title">Loudest</h3>
                            <div class="ts-overview-empty" x-show="!(issueOverview.loudest || []).length">Nothing happened in the last 24 hours.</div>
                            <template x-for="item in (issueOverview.loudest || [])" :key="item.id">
                                <button type="button" class="ts-loud" @click="selectIssue(item.id)">
                                    <span class="ts-fmenu-dot" :class="`lvl-${item.level}`"></span>
                                    <span class="ts-loud-main">
                                        <span class="ts-loud-class" x-text="item.short_class"></span>
                                        <span class="ts-loud-msg" x-text="item.message"></span>
                                        <span class="ts-loud-where" x-text="[item.culprit, item.environment].filter(Boolean).join(' · ')"></span>
                                    </span>
                                    <span class="ts-loud-n" x-text="compactNumber(item.events_24h)"></span>
                                </button>
                            </template>
                            <p class="ts-overview-hint">Pick an issue on the left, or press <kbd>j</kbd> / <kbd>k</kbd>.</p>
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
                                    <template x-if="selectedIssue.status === 'unresolved' && selectedIssue.last_release">
                                        <button class="ts-btn ts-btn-muted" :disabled="issueBusy" @click="changeIssueStatus('resolved', true)"
                                            :title="`Occurrences from ${selectedIssue.last_release} are expected; only a later release reopens it`">Resolve in next release</button>
                                    </template>
                                    <template x-if="selectedIssue.status === 'unresolved'">
                                        <button class="ts-btn ts-btn-muted" :disabled="issueBusy" @click="issueSnoozeOpen = !issueSnoozeOpen"
                                            title="Ignore it until a time, a number of occurrences or of affected users">Snooze…</button>
                                    </template>
                                    <template x-if="selectedIssue.status === 'unresolved'">
                                        <button class="ts-btn ts-btn-muted" :disabled="issueBusy" @click="changeIssueStatus('ignored')"
                                            title="Keep counting, but stop alerting and hide from the open list">Ignore</button>
                                    </template>
                                    <template x-if="selectedIssue.status !== 'unresolved'">
                                        <button class="ts-btn ts-btn-muted" :disabled="issueBusy" @click="changeIssueStatus('unresolved')">Reopen</button>
                                    </template>
                                    <button class="ts-btn ts-btn-muted" :disabled="issueBusy" @click="deleteIssue()" title="Delete this issue and its history">Delete</button>
                                </div>
                            </div>

                            <div class="ts-issue-snooze" x-show="issueSnoozeOpen" x-cloak>
                                <div class="ts-issue-snooze-row">
                                    <span>For</span>
                                    <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" @click="snoozeFor(1)">1 hour</button>
                                    <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" @click="snoozeFor(24)">24 hours</button>
                                    <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" @click="snoozeFor(24 * 7)">1 week</button>
                                </div>
                                <div class="ts-issue-snooze-row">
                                    <span>Or until</span>
                                    <input type="datetime-local" class="ts-filter-input" x-model="issueSnooze.until" aria-label="Until">
                                    <input type="number" min="1" class="ts-filter-input ts-issue-num" x-model="issueSnooze.occurrences" placeholder="N more times" aria-label="More occurrences">
                                    <input type="number" min="1" class="ts-filter-input ts-issue-num" x-model="issueSnooze.users" placeholder="N more users" aria-label="More affected users">
                                    <button type="button" class="ts-btn ts-btn-primary ts-btn-sm" :disabled="!issueSnooze.until && !issueSnooze.occurrences && !issueSnooze.users" @click="snoozeIssue()">Snooze</button>
                                </div>
                                <div class="ts-issue-tile-sub">Whichever comes first wakes it up as unresolved, with an alert.</div>
                            </div>

                            <div class="ts-issue-note danger" x-show="issueNotice" x-text="issueNotice"></div>

                            {{-- Ownership and links --}}
                            <div class="ts-issue-owner">
                                <label class="ts-issue-owner-field">
                                    <span>Assignee</span>
                                    <input class="ts-filter-input" :value="selectedIssue.assignee || ''" list="ts-assignees" placeholder="Nobody"
                                        @change="assignIssue($event.target.value)" @keyup.enter="$event.target.blur()">
                                    <datalist id="ts-assignees"><template x-for="who in issueFacets.assignees" :key="who"><option :value="who"></option></template></datalist>
                                </label>
                                <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" x-show="LENS_USER && selectedIssue.assignee !== LENS_USER" @click="assignToMe()">Assign to me</button>
                                <span class="ts-issue-owner-gap"></span>
                                <template x-if="selectedIssue.external_url">
                                    <a class="ts-btn ts-btn-muted ts-btn-sm" :href="selectedIssue.external_url" target="_blank" rel="noopener">Open ticket ↗</a>
                                </template>
                                <template x-for="target in (selectedIssue.trackers || [])" :key="target">
                                    <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" :disabled="issueBusy" @click="createTicket(target)"
                                        x-text="target === 'jira' ? 'Create Jira ticket' : 'Create GitHub issue'"></button>
                                </template>
                            </div>

                            <div class="ts-issue-note" x-show="selectedIssue.snoozed" x-cloak x-text="snoozeText(selectedIssue.snoozed)"></div>

                            {{-- Numbers --}}
                            <div class="ts-issue-tiles">
                                <div class="ts-issue-tile">
                                    <div class="ts-issue-tile-label">Occurrences</div>
                                    <div class="ts-issue-tile-value" x-text="selectedIssue.occurrences.toLocaleString()"></div>
                                </div>
                                <div class="ts-issue-tile">
                                    <div class="ts-issue-tile-label">Users affected</div>
                                    <div class="ts-issue-tile-value" x-text="selectedIssue.users_affected > 0 ? selectedIssue.users_affected.toLocaleString() : '—'"></div>
                                    <div class="ts-issue-tile-sub" x-show="!(selectedIssue.users_affected > 0)">no signed-in user or visitor</div>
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
                                <span x-text="selectedIssue.resolve_in_next_release
                                    ? 'Occurrences from that release are expected; a later release that still has it reopens it, with an alert.'
                                    : 'It reopens automatically, with an alert, if it happens again.'"></span>
                            </div>
                            <div class="ts-issue-note danger" x-show="selectedIssue.is_regression">
                                Came back <span x-text="relativeTime(selectedIssue.regressed_at)"></span> after being resolved<span x-show="selectedIssue.regressions > 1" x-text="` (${selectedIssue.regressions} times in total)`"></span>.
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
                                    <tr x-show="selectedIssue.sample?.user_id"><td class="ts-kv-key">User</td><td class="ts-kv-val" x-text="String(selectedIssue.sample?.user_id).startsWith('guest:') ? 'A guest (identified by a hash of their IP address)' : `id ${selectedIssue.sample?.user_id}`"></td></tr>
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

                            {{-- What caused it --}}
                            <section class="ts-issue-section" x-show="(selectedIssue.sample?.chain || []).length > 0">
                                <h3 class="ts-detail-section-title">Caused by</h3>
                                <template x-for="(link, i) in (selectedIssue.sample?.chain || [])" :key="i">
                                    <div class="ts-issue-chain">
                                        <div class="ts-issue-mono" x-text="link.class"></div>
                                        <div x-text="link.message || '(no message)'"></div>
                                        <div class="ts-issue-tile-sub ts-issue-mono" x-show="link.file" x-text="link.file + (link.line ? ':' + link.line : '')"></div>
                                    </div>
                                </template>
                            </section>

                            {{-- Tags --}}
                            <section class="ts-issue-section" x-show="Object.keys(selectedIssue.tags || {}).length > 0">
                                <h3 class="ts-detail-section-title">Tags <span class="ts-issue-tile-sub">click a value to filter the list</span></h3>
                                <div class="ts-issue-tags">
                                    <template x-for="key in Object.keys(selectedIssue.tags || {})" :key="key">
                                        <div class="ts-issue-tag">
                                            <div class="ts-issue-tag-key" x-text="key"></div>
                                            <template x-for="v in selectedIssue.tags[key]" :key="v.value">
                                                <button type="button" class="ts-issue-tag-row" @click="filterByTag(key, v.value)" :title="`${v.times.toLocaleString()} occurrences`">
                                                    <span class="ts-issue-tag-bar" :style="`width:${v.share}%`"></span>
                                                    <span class="ts-issue-tag-value" x-text="v.value"></span>
                                                    <span class="ts-issue-tag-share" x-text="`${v.share}%`"></span>
                                                </button>
                                            </template>
                                        </div>
                                    </template>
                                </div>
                            </section>

                            {{-- Breadcrumbs --}}
                            <section class="ts-issue-section" x-show="(selectedIssue.sample?.breadcrumbs || []).length > 0">
                                <h3 class="ts-detail-section-title">What happened before <span class="ts-issue-tile-sub">latest occurrence</span></h3>
                                <div class="ts-issue-crumbs">
                                    <template x-for="(crumb, i) in (selectedIssue.sample?.breadcrumbs || [])" :key="i">
                                        <div class="ts-issue-crumb">
                                            <span class="ts-issue-crumb-type" :class="crumb.type" x-text="crumb.type"></span>
                                            <span class="ts-issue-crumb-msg" x-text="crumb.message"></span>
                                            <span class="ts-issue-crumb-meta" x-text="[crumb.data?.status, crumb.data?.ms != null ? crumb.data.ms + 'ms' : null, crumb.data?.level].filter(v => v != null).join(' · ')"></span>
                                            <span class="ts-issue-crumb-time" x-text="breadcrumbTime(crumb, i, selectedIssue.sample.breadcrumbs)"></span>
                                        </div>
                                    </template>
                                </div>
                            </section>

                            {{-- Context the application attached --}}
                            <section class="ts-issue-section" x-show="selectedIssue.sample?.context">
                                <h3 class="ts-detail-section-title">Context</h3>
                                <pre class="ts-issue-context" x-text="JSON.stringify(selectedIssue.sample?.context, null, 2)"></pre>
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
                                                    <template x-if="frameUrl(frame)">
                                                        <a :href="frameUrl(frame)" target="_blank" rel="noopener" title="Open in the repository"><span x-text="frame.file"></span><span x-show="frame.line" x-text="':' + frame.line" class="ts-stack-line-badge"></span> ↗</a>
                                                    </template>
                                                    <template x-if="!frameUrl(frame)">
                                                        <span><span x-text="frame.file"></span><span x-show="frame.line" x-text="':' + frame.line" class="ts-stack-line-badge"></span></span>
                                                    </template>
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

                            {{-- Failing test --}}
                            <section class="ts-issue-section">
                                <div class="ts-issue-section-head">
                                    <h3 class="ts-detail-section-title" style="margin:0">Failing test</h3>
                                    <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" :disabled="issueTest.loading"
                                        x-show="issueTest.id !== selectedIssue.id || !issueTest.source"
                                        @click="writeFailingTest()" x-text="issueTest.loading ? 'Writing…' : 'Write test'"></button>
                                    <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" x-show="issueTest.id === selectedIssue.id && issueTest.source"
                                        @click="copyToClipboard($el, issueTest.source)">Copy</button>
                                </div>
                                <template x-if="issueTest.id === selectedIssue.id && issueTest.source">
                                    <pre class="ts-issue-context ts-issue-test" x-text="issueTest.source"></pre>
                                </template>
                                <div class="ts-issue-tile-sub" x-show="issueTest.id !== selectedIssue.id || !issueTest.source">A Pest test that replays this issue's recorded request or command and fails while its exception is still reported. No AI; secrets are masked. Save it under tests/ and run it.</div>
                                <div class="ts-issue-note" x-show="issueTest.id === selectedIssue.id && issueTest.error" x-text="issueTest.error"></div>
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
                                                    <span x-show="event.user_id" x-text="String(event.user_id).startsWith('guest:') ? 'guest' : `user ${event.user_id}`"></span>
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

                            {{-- Activity and comments --}}
                            <section class="ts-issue-section">
                                <h3 class="ts-detail-section-title">Activity</h3>
                                <div class="ts-issue-comment-box">
                                    <textarea class="ts-filter-input" rows="2" x-model="issueComment" placeholder="Add a comment — what you found, who is on it…"
                                        @keydown.meta.enter="commentOnIssue()" @keydown.ctrl.enter="commentOnIssue()"></textarea>
                                    <button type="button" class="ts-btn ts-btn-primary ts-btn-sm" :disabled="issueBusy || !issueComment.trim()" @click="commentOnIssue()">Comment</button>
                                </div>
                                <template x-for="a in (selectedIssue.activity || [])" :key="a.id">
                                    <div class="ts-issue-activity" :class="{ comment: a.action === 'comment' }">
                                        <div class="ts-issue-activity-head">
                                            <strong x-text="a.actor || 'Telescope Lens'"></strong>
                                            <span x-text="activityText(a)"></span>
                                            <span class="ts-issue-tile-sub" x-text="relativeTime(a.at)" :title="fullTime(a.at)"></span>
                                        </div>
                                        <div class="ts-issue-activity-body" x-show="a.body" x-text="a.body"></div>
                                        <a class="ts-issue-tile-sub" x-show="a.action === 'linked' && a.data?.url" :href="a.data?.url" target="_blank" rel="noopener" x-text="a.data?.url"></a>
                                    </div>
                                </template>
                                <div class="ts-issue-tile-sub" x-show="!(selectedIssue.activity || []).length">Nothing yet.</div>
                            </section>

                            {{-- Merge --}}
                            <section class="ts-issue-section">
                                <h3 class="ts-detail-section-title">Merge duplicates</h3>
                                <div class="ts-issue-comment-box">
                                    <input class="ts-filter-input" x-model="issueMergeIds" placeholder="Issue numbers to fold into this one, e.g. 12, 31" @keyup.enter="mergeIntoIssue()">
                                    <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" :disabled="issueBusy || !issueMergeIds.trim()" @click="mergeIntoIssue()">Merge</button>
                                </div>
                                <template x-for="m in (selectedIssue.merged || [])" :key="m.fingerprint">
                                    <div class="ts-issue-merged">
                                        <span x-text="m.title || m.fingerprint"></span>
                                        <button type="button" class="ts-btn ts-btn-muted ts-btn-sm" @click="unmergeIssue(m.fingerprint)" title="Future occurrences open their own issue again">Split off</button>
                                    </div>
                                </template>
                            </section>

                        </div>
                    </template>
                </aside>
            </div>
        </div>
