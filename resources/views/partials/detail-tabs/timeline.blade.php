                            {{-- Timeline tab --}}
                            <div class="ts-tab-content" x-show="detailTab === 'timeline'" x-cloak>
                                <template x-if="timelineLoading">
                                    <div class="ts-loading"><div class="ts-spinner"></div> Loading timeline…</div>
                                </template>
                                <template x-if="!timelineLoading && timeline">
                                    <div class="ts-timeline">
                                        {{-- Header --}}
                                        <div class="ts-tl-header">
                                            <div class="ts-tl-header-left">
                                                <span class="ts-tl-event-count" x-text="timeline.total + (timeline.total === 1 ? ' event' : ' events')"></span>
                                                <span class="ts-tl-truncated" title="Telescope stores times to the second, so start times are not known. Entries are in recorded order; each bar is how long that entry took, not when it ran.">bars: duration of each entry, not clock time</span>
                                                <span class="ts-tl-truncated" x-show="timeline.truncated" x-text="`(showing first ${timeline.limit})`"></span>
                                            </div>
                                            <div class="ts-tl-header-right">
                                                <span class="ts-tl-duration-pill"
                                                    :class="timeline.duration_ms > 3000 ? 'danger' : timeline.duration_ms > 1000 ? 'warn' : ''"
                                                    x-text="timeline.duration_measured ? `${fmtMs(timeline.duration_ms)} total` : (timeline.duration_ms > 0 ? `≈${fmtMs(timeline.duration_ms)} total` : 'under 1 s')"
                                                ></span>
                                                <button
                                                    type="button"
                                                    class="ts-timeline-order-btn"
                                                    @click="timelineOrder = timelineOrder === 'asc' ? 'desc' : 'asc'"
                                                    :title="timelineOrder === 'asc' ? 'Oldest first — click for newest first' : 'Newest first — click for oldest first'"
                                                    x-text="timelineOrder === 'asc' ? '↑ oldest' : '↓ newest'"
                                                ></button>
                                            </div>
                                        </div>

                                        {{-- Timeline items --}}
                                        <template x-for="(item, i) in sortedTimeline()" :key="item.uuid">
                                            <div>
                                                {{-- Root entry: pinned as "⚓ Root trigger" --}}
                                                <template x-if="timeline.primary_uuid && item.uuid === timeline.primary_uuid">
                                                    <div class="ts-timeline-root-item">
                                                        <div class="ts-timeline-root-label" x-text="item.type === 'job' || !exploreContext || exploreContext.back !== 'jobs' ? '⚓ Root trigger' : '⚓ Queued by'"></div>
                                                        <div class="ts-timeline-item" @click="toggleTimelineRow(item.uuid)">
                                                            <div class="ts-timeline-delta">
                                                                <template x-if="item.duration_own_ms != null">
                                                                    <div x-text="formatDuration(item.duration_own_ms)" style="color:#6366f1;font-weight:700"></div>
                                                                </template>
                                                            </div>
                                                            <div style="flex:1;min-width:0">
                                                                <div style="display:flex;gap:0;border-radius:.375rem;overflow:hidden">
                                                                    <div class="ts-timeline-type-bar" :style="`background:${typeColor(item.type)}`"></div>
                                                                    <div class="ts-timeline-body" style="flex:1;padding-left:.5rem">
                                                                        <div style="display:flex;align-items:center;gap:.375rem;margin-bottom:.15rem;flex-wrap:wrap">
                                                                            <span class="ts-badge" :style="typeBadgeStyle(item.type)" x-text="item.type"></span>
                                                                            <template x-if="item.is_slow"><span class="ts-badge-slow">SLOW</span></template>
                                                                        </div>
                                                                        <div class="ts-timeline-summary" x-text="entryTitle(item)"></div>
                                                                        <template x-if="item.type === 'log' && item.content?.level">
                                                                            <span class="ts-log-level-pill" :class="`ts-log-pill-${logLevelClass(item.content.level)}`" x-text="(item.content.level || '').toUpperCase()"></span>
                                                                        </template>
                                                                        <div class="ts-sub-text" x-text="entrySub(item)"></div>
                                                                        {{-- Phase 6 diagnostic chips --}}
                                                                        <div x-show="item.memory_kb || item.queue_wait_ms != null || item.traceparent" style="display:flex;flex-wrap:wrap;gap:.3rem;margin-top:.25rem">
                                                                            <template x-if="item.memory_kb">
                                                                                <span class="ts-perf-pill" x-text="`${(item.memory_kb/1024).toFixed(1)}MB`"></span>
                                                                            </template>
                                                                            <template x-if="item.queue_wait_ms != null">
                                                                                <span class="ts-perf-pill" x-text="`wait ${fmtMs(item.queue_wait_ms)}`"></span>
                                                                            </template>
                                                                            <template x-if="item.traceparent">
                                                                                <span class="ts-perf-pill" style="cursor:pointer;font-family:monospace" :title="item.traceparent" x-text="`trace:${String(item.traceparent).slice(3,11)}`"></span>
                                                                            </template>
                                                                        </div>
                                                                        {{-- Waterfall lives in the dedicated lane (3rd column of .ts-timeline-item) --}}
                                                                    </div>
                                                                </div>
                                                                <template x-if="expandedTimelineRows.includes(item.uuid)">
                                                                    <div class="ts-code-block" style="margin-top:.5rem" @click.stop>
                                                                        <button class="ts-copy-btn" @click.stop="copyToClipboard($el, item.content)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                                                        <pre class="ts-timeline-inline-json" x-text="JSON.stringify(item.content, null, 2)"></pre>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </template>

                                                {{-- Regular (non-root) entry --}}
                                                <template x-if="!timeline.primary_uuid || item.uuid !== timeline.primary_uuid">
                                                    <div>
                                                        <div class="ts-timeline-item" @click="toggleTimelineRow(item.uuid)">
                                                            <div class="ts-timeline-delta">
                                                                <div x-text="`#${entryOrder(item)}`" style="color:#9ca3af" title="Position in recorded order. Start times are not recorded."></div>
                                                                <template x-if="item.duration_own_ms != null">
                                                                    <div x-text="formatDuration(item.duration_own_ms)" class="ts-timeline-dur"></div>
                                                                </template>
                                                            </div>
                                                            <div class="ts-tl-content" :class="{ 'ts-tl-nested': item.depth > 0 }"
                                                                :style="item.depth > 0 ? `margin-left:${Math.min(item.depth, 6) * 1.1}rem` : ''">
                                                                <div style="display:flex;gap:0;border-radius:.375rem;overflow:hidden">
                                                                    <div class="ts-timeline-type-bar" :style="`background:${typeColor(item.type)}`"></div>
                                                                    <div class="ts-timeline-body" style="flex:1;padding-left:.5rem">
                                                                        <div style="display:flex;align-items:center;gap:.375rem;margin-bottom:.15rem;flex-wrap:wrap">
                                                                            <span class="ts-badge" :style="typeBadgeStyle(item.type)" x-text="item.type"></span>
                                                                            <template x-if="item.is_slow"><span class="ts-badge-slow">SLOW</span></template>
                                                                            <template x-if="item.type === 'span' && item.content?.status === 'error'"><span class="ts-badge-slow">FAILED</span></template>
                                                                            <template x-if="item.type === 'span' && spanChildCount(item) > 0">
                                                                                <button type="button" class="ts-span-toggle" @click.stop="toggleSpan(item.uuid)"
                                                                                    :aria-expanded="!collapsedSpans.includes(item.uuid)"
                                                                                    :title="collapsedSpans.includes(item.uuid) ? 'Show what ran inside' : 'Hide what ran inside'"
                                                                                    x-text="`${collapsedSpans.includes(item.uuid) ? '▸' : '▾'} ${spanChildCount(item)} inside`"></button>
                                                                            </template>
                                                                            <template x-if="item.is_n_plus_one"><span class="ts-badge-n1">N+1</span></template>
                                                                            <template x-if="!item.is_n_plus_one && item.duplicate_count > 1">
                                                                                <span class="ts-badge-dup" x-text="`DUP×${item.duplicate_count}`"></span>
                                                                            </template>
                                                                        </div>
                                                                        <div class="ts-timeline-summary" x-text="entryTitle(item)"></div>
                                                                        <template x-if="item.type === 'log' && item.content?.level">
                                                                            <span class="ts-log-level-pill" :class="`ts-log-pill-${logLevelClass(item.content.level)}`" x-text="(item.content.level || '').toUpperCase()"></span>
                                                                        </template>
                                                                        {{-- Origin: callable label above file:line for fast debugging --}}
                                                                        <template x-if="item.origin">
                                                                            <div class="ts-origin-stack" :title="originLabel(item.origin)" x-data="{ op: originParts(item.origin) }">
                                                                                <div class="ts-origin-primary-row" x-show="op.classname || op.method">
                                                                                    <span class="ts-origin-class" x-show="op.classname" x-text="op.classname"></span><span class="ts-origin-at" x-show="op.classname && op.method">@</span><span class="ts-origin-method" x-show="op.method" x-text="op.method"></span><span class="ts-origin-lineno" x-show="op.line" x-text="':' + op.line"></span>
                                                                                </div>
                                                                                <div class="ts-origin-secondary" x-show="op.file" x-text="op.file"></div>
                                                                            </div>
                                                                        </template>
                                                                        <template x-if="!item.origin && item.type === 'log'">
                                                                            <div class="ts-origin" style="opacity:.4;font-style:italic">call site not captured</div>
                                                                        </template>
                                                                        <div class="ts-sub-text" x-text="entrySub(item)"></div>
                                                                        {{-- Phase 6 diagnostic chips --}}
                                                                        <div x-show="item.memory_kb || item.queue_wait_ms != null || item.traceparent" style="display:flex;flex-wrap:wrap;gap:.3rem;margin-top:.25rem">
                                                                            <template x-if="item.memory_kb">
                                                                                <span class="ts-perf-pill" x-text="`${(item.memory_kb/1024).toFixed(1)}MB`"></span>
                                                                            </template>
                                                                            <template x-if="item.queue_wait_ms != null">
                                                                                <span class="ts-perf-pill" x-text="`wait ${fmtMs(item.queue_wait_ms)}`"></span>
                                                                            </template>
                                                                            <template x-if="item.traceparent">
                                                                                <span class="ts-perf-pill" style="cursor:pointer;font-family:monospace" :title="item.traceparent" x-text="`trace:${String(item.traceparent).slice(3,11)}`"></span>
                                                                            </template>
                                                                        </div>
                                                                        {{-- Decorative: the entry's duration is also in the text beside it. --}}
                                                                        <div class="ts-wf" aria-hidden="true">
                                                                            <span class="ts-wf-bar" x-show="waterfallPos(item).state !== 'missing'"
                                                                                :class="[item.type, waterfallPos(item).state, { failed: item.type === 'span' && item.content?.status === 'error' }]"
                                                                                :style="`width:${waterfallPos(item).width}%;--wf:${typeColor(item.type)}`"></span>
                                                                        </div>
                                                                        {{-- Pretty stack trace --}}
                                                                        <template x-if="item.stack && item.stack.length > 0">
                                                                            <div class="ts-stack-wrap" style="margin-top:.375rem" @click.stop>
                                                                                <div class="ts-stack-header" @click="toggleStackExpand(item.uuid)">
                                                                                    <span>
                                                                                        <span x-text="expandedStacks.includes(item.uuid) ? '▼' : '▶'"></span>
                                                                                        Stack trace
                                                                                        <span x-text="`(${item.stack.length} frames)`"></span>
                                                                                    </span>
                                                                                    <span x-text="`${item.stack.filter(f => f.is_app_code).length} app`" style="color:#6366f1;font-weight:600"></span>
                                                                                </div>
                                                                                <template x-if="expandedStacks.includes(item.uuid)">
                                                                                    <div>
                                                                                        <template x-for="(frame, idx) in item.stack" :key="idx">
                                                                                            <div class="ts-stack-frame" :class="frame.is_app_code ? 'app' : 'vendor'">
                                                                                                <div class="ts-stack-frame-gutter"></div>
                                                                                                <div class="ts-stack-frame-body">
                                                                                                    <template x-if="frame.is_app_code">
                                                                                                        <div>
                                                                                                            <div class="ts-stack-class-short" x-text="frame.class ? shortClassName(frame.class) : shortPath(frame.file)"></div>
                                                                                                            <div class="ts-stack-method-row">
                                                                                                                <span class="ts-stack-method" x-show="frame.function" x-text="frame.function + '()'"></span>
                                                                                                                <span class="ts-stack-ns" x-show="frame.class && namespaceOf(frame.class)" x-text="namespaceOf(frame.class)"></span>
                                                                                                            </div>
                                                                                                            <div class="ts-stack-location">
                                                                                                                <span x-text="shortPath(frame.file)"></span><span x-show="frame.line" x-text="':' + frame.line" class="ts-stack-line-badge"></span>
                                                                                                            </div>
                                                                                                        </div>
                                                                                                    </template>
                                                                                                    <template x-if="!frame.is_app_code">
                                                                                                        <div>
                                                                                                            <div class="ts-stack-func" x-text="(frame.class ? shortClassName(frame.class) + '::' : '') + (frame.function || '')"></div>
                                                                                                            <div class="ts-stack-loc" x-text="vendorPackage(frame.file)"></div>
                                                                                                        </div>
                                                                                                    </template>
                                                                                                </div>
                                                                                            </div>
                                                                                        </template>
                                                                                    </div>
                                                                                </template>
                                                                            </div>
                                                                        </template>
                                                                    </div>
                                                                </div>
                                                                <template x-if="expandedTimelineRows.includes(item.uuid)">
                                                                    <div class="ts-code-block" style="margin-top:.5rem" @click.stop>
                                                                        <button class="ts-copy-btn" @click.stop="copyToClipboard($el, item.content)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                                                        <pre class="ts-timeline-inline-json" x-text="JSON.stringify(item.content, null, 2)"></pre>
                                                                    </div>
                                                                </template>
                                                            </div>
                                                        </div>
                                                        <div class="ts-timeline-sep" x-show="i < sortedTimeline().length - 1"></div>
                                                    </div>
                                                </template>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                            </div>
