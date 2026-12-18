                            {{-- Batch Tree tab --}}
                            <div class="ts-tab-content" x-show="detailTab === 'batch-tree'" x-cloak>
                                <template x-if="batchTreeLoading">
                                    <div class="ts-loading"><div class="ts-spinner"></div> Loading batch…</div>
                                </template>
                                <template x-if="!batchTreeLoading && batchTree">
                                    <div>
                                        {{-- Query performance summary --}}
                                        <template x-if="batchTree.query_summary && batchTree.query_summary.total_queries > 0">
                                            <div class="ts-perf-summary">
                                                <span class="ts-perf-pill" x-text="`${batchTree.query_summary.total_queries} queries`"></span>
                                                <span class="ts-perf-pill" x-text="`${batchTree.query_summary.total_db_ms}ms DB`"></span>
                                                <template x-if="batchTree.query_summary.slow_count > 0">
                                                    <span class="ts-perf-pill danger" x-text="`${batchTree.query_summary.slow_count} slow`"></span>
                                                </template>
                                                <template x-if="batchTree.query_summary.duplicate_groups > 0">
                                                    <span class="ts-perf-pill warn" x-text="`${batchTree.query_summary.duplicate_groups} dup group(s)`"></span>
                                                </template>
                                                <template x-if="batchTree.query_summary.n_plus_one > 0">
                                                    <span class="ts-perf-pill danger" x-text="`${batchTree.query_summary.n_plus_one} N+1`"></span>
                                                </template>
                                            </div>
                                        </template>

                                        {{-- Primary entry --}}
                                        <div class="ts-tree-primary">
                                            <div style="display:flex;justify-content:space-between;align-items:center">
                                                <div style="display:flex;align-items:center;gap:.5rem">
                                                    <span class="ts-badge" :style="typeBadgeStyle(batchTree.primary.type)" x-text="batchTree.primary.type"></span>
                                                    <span style="font-size:.8125rem;font-weight:500" x-text="entryTitle(batchTree.primary)"></span>
                                                </div>
                                                <a x-show="telescopeDetailUrl(batchTree.primary)" :href="telescopeDetailUrl(batchTree.primary)" target="_blank" class="ts-detail-link">↗</a>
                                            </div>
                                            <div class="ts-sub-text" style="margin-top:.25rem" x-text="entrySub(batchTree.primary)"></div>
                                            <div style="font-size:.7rem;color:#9ca3af;margin-top:.25rem" x-text="`${batchTree.total} entries in batch` + (batchTree.truncated ? ` (showing first ${batchTree.limit})` : '')"></div>
                                        </div>

                                        {{-- Grouped sections --}}
                                        <template x-for="[type, rows] in Object.entries(batchTree.grouped)" :key="type">
                                            <div class="ts-tree-section">
                                                <button
                                                    class="ts-tree-section-header"
                                                    @click="toggleTreeSection(type)"
                                                >
                                                    <div style="display:flex;align-items:center;gap:.5rem">
                                                        <span class="ts-badge" :style="typeBadgeStyle(type)" x-text="type"></span>
                                                        <span x-text="rows.length + ' ' + (rows.length === 1 ? 'entry' : 'entries')"></span>
                                                    </div>
                                                    <span x-text="openTreeSections.includes(type) ? '▲' : '▼'"></span>
                                                </button>
                                                <template x-if="openTreeSections.includes(type)">
                                                    <div>
                                                        <template x-for="row in rows" :key="row.uuid">
                                                            <div>
                                                                <div
                                                                    class="ts-tree-row"
                                                                    @click="toggleTreeRow(row.uuid)"
                                                                    style="cursor:pointer"
                                                                >
                                                                    <div class="ts-tree-row-content">
                                                                        <div style="display:flex;align-items:center;gap:.25rem;flex-wrap:wrap">
                                                                            <span x-text="treeRowSummary(row)"></span>
                                                                            <span class="ts-tree-badges">
                                                                                <template x-if="row.type === 'log' && row.content?.level">
                                                                                    <span class="ts-log-level-pill" :class="`ts-log-pill-${logLevelClass(row.content.level)}`" x-text="(row.content.level || '').toUpperCase()"></span>
                                                                                </template>
                                                                                <template x-if="row.is_slow"><span class="ts-badge-slow">SLOW</span></template>
                                                                                <template x-if="row.is_n_plus_one"><span class="ts-badge-n1">N+1</span></template>
                                                                                <template x-if="!row.is_n_plus_one && row.duplicate_count > 1">
                                                                                    <span class="ts-badge-dup" x-text="`DUP×${row.duplicate_count}`"></span>
                                                                                </template>
                                                                            </span>
                                                                        </div>
                                                                        <template x-if="row.origin">
                                                                            <div class="ts-origin-stack" :title="originLabel(row.origin)" x-data="{ op: originParts(row.origin) }">
                                                                                <div class="ts-origin-primary-row" x-show="op.classname || op.method">
                                                                                    <span class="ts-origin-class" x-show="op.classname" x-text="op.classname"></span><span class="ts-origin-at" x-show="op.classname && op.method">@</span><span class="ts-origin-method" x-show="op.method" x-text="op.method"></span><span class="ts-origin-lineno" x-show="op.line" x-text="':' + op.line"></span>
                                                                                </div>
                                                                                <div class="ts-origin-secondary" x-show="op.file" x-text="op.file"></div>
                                                                            </div>
                                                                        </template>
                                                                    </div>
                                                                    <div style="display:flex;gap:.375rem;align-items:center">
                                                                        <span class="ts-tree-row-meta" x-text="treeRowMeta(row)"></span>
                                                                        <a x-show="telescopeDetailUrl(row)" :href="telescopeDetailUrl(row)" target="_blank" class="ts-detail-link ts-btn-sm" @click.stop>↗</a>
                                                                    </div>
                                                                </div>
                                                                <template x-if="expandedTreeRows.includes(row.uuid)">
                                                                    <div class="ts-code-block" style="margin-top:.25rem" @click.stop>
                                                                        <button class="ts-copy-btn" @click.stop="copyToClipboard($el, row.content)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                                                        <pre class="ts-tree-expanded" x-text="JSON.stringify(row.content, null, 2)"></pre>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </template>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
