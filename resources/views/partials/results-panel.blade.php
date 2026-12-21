                <section class="ts-results-panel" id="ts-results">
                    {{-- Opened from a page (a job's attempt, a host's calls, a query's statements): what this is, and the way back --}}
                    <div class="ts-xctx" x-show="exploreContext" x-cloak role="status">
                        <span><strong x-text="exploreContext?.label"></strong> <span x-show="exploreContext?.detail" x-text="'· ' + exploreContext?.detail"></span></span>
                        <span class="ts-xctx-actions">
                            <button type="button" class="ts-link" @click="leaveExploreContext()" x-text="'← Back to ' + ({ jobs: 'Jobs', http: 'Outbound HTTP', queries: 'Queries', overview: 'Overview', releases: 'Releases', alerts: 'Alerts' }[exploreContext?.back] || 'the page')"></button>
                            <button type="button" class="ts-link" @click="leaveExploreContext(true)">Show all entries</button>
                        </span>
                    </div>
                    <div class="ts-results-header">
                        <span x-text="loading ? 'Loading…' : resultsSummary()"></span>
                        <div style="display:flex;gap:.5rem;align-items:center">
                            <span x-show="resultType === 'classic_search'" style="font-size:.7rem;background:#fef9c3;color:#854d0e;padding:.1rem .5rem;border-radius:.25rem" title="SQL LIKE search — no AI or Qdrant">SQL search</span>
                            <span x-show="resultType === 'ai_search'" style="font-size:.7rem;background:#e0e7ff;color:#3730a3;padding:.1rem .5rem;border-radius:.25rem" title="AI vector search via Qdrant">✨ AI search</span>
                            <span x-show="resultType === 'fallback_search'" style="font-size:.7rem;background:#ffedd5;color:#9a3412;padding:.1rem .5rem;border-radius:.25rem" title="AI failed — fell back to SQL LIKE search">fallback</span>
                        </div>
                    </div>

                    <template x-if="loading && entries.length === 0">
                        <div class="ts-loading"><div class="ts-spinner"></div> Loading…</div>
                    </template>

                    <template x-if="!loading && searchError">
                        <div class="ts-empty ts-search-error" role="alert">
                            <span x-text="searchError"></span>
                            <button class="ts-btn ts-btn-muted ts-btn-sm" @click="search()">Try again</button>
                        </div>
                    </template>

                    <template x-if="!loading && !searchError && entries.length === 0">
                        <div class="ts-empty" style="display:flex;flex-direction:column;align-items:center;gap:.5rem;padding:2rem">
                            <svg width="28" height="28" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24" style="opacity:.35"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z"/></svg>
                            <span class="ts-empty-text" x-text="hasActiveSearch() ? 'Nothing matches this search and these filters.' : 'No entries recorded yet.'"></span>
                            <button class="ts-btn ts-btn-muted ts-btn-sm" x-show="hasActiveSearch()" @click="resetAll()" style="margin-top:.25rem">Clear search &amp; filters</button>
                        </div>
                    </template>

                    {{-- ═══ BATCH CARDS ═══ --}}
                    <template x-for="entry in entries" :key="rowKey(entry)">
                        <button
                            class="ts-entry-row ts-batch-card"
                            :class="{ selected: selectedEntry && rowKey(selectedEntry) === rowKey(entry) }"
                            @click="selectEntry(entry)"
                        >
                             <div class="ts-acc-top">
                                <span class="ts-badge" :style="typeBadgeStyle(entry.type)" x-text="entry.type"></span>
                                <template x-if="entry.type === 'log' && entry.content?.level">
                                    <span class="ts-log-level-pill" :class="`ts-log-pill-${logLevelClass(entry.content.level)}`" x-text="(entry.content.level || '').toUpperCase()"></span>
                                </template>
                                <span class="ts-acc-title" x-text="entryTitle(entry)"></span>
                                <span class="ts-acc-time" x-text="relativeTime(entry.created_at)"></span>
                            </div>
                            <div class="ts-acc-sub">
                                <span class="ts-outcome" x-show="jobOutcome(entry)" :class="jobOutcome(entry)?.key" x-text="jobOutcome(entry)?.label" style="margin-right: 6px"></span>
                                <span x-text="batchCardSub(entry)"></span>
                            </div>
                            <div class="ts-acc-chips" x-show="entry.batch_stats && Object.keys(entry.batch_stats).length > 0">
                                <template x-for="[type, count] in sortedBatchStats(entry.batch_stats || {}, entry.type)" :key="type">
                                    <span class="ts-chip" :style="typeBadgeStyle(type)" x-text="chipLabel(type, count)"></span>
                                </template>
                            </div>
                        </button>
                    </template>

                    {{-- Load more --}}
                    <template x-if="hasMore && !loading">
                        <button class="ts-load-more" @click="loadMore()">Load more…</button>
                    </template>
                    <template x-if="loadingMore">
                        <div class="ts-loading" style="justify-content:center"><div class="ts-spinner"></div> Loading more…</div>
                    </template>
                </section>
