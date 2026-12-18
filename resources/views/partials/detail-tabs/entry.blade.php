                            <div class="ts-tab-content" x-show="detailTab === 'entry'">
                                <div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:.75rem">
                                    <div>
                                        <span class="ts-badge" :style="typeBadgeStyle(selectedEntry.type)" x-text="selectedEntry.type"></span>
                                        <span x-show="selectedEntry.content && selectedEntry.content.response_status" class="ts-status" :class="statusClass(selectedEntry.content.response_status)" x-text="selectedEntry.content.response_status" style="margin-left:.375rem"></span>
                                    </div>
                                    <a x-show="telescopeDetailUrl(selectedEntry)" :href="telescopeDetailUrl(selectedEntry)" target="_blank" class="ts-detail-link">
                                        Open in Telescope ↗
                                    </a>
                                </div>
                                {{-- Type-specific rich view --}}
                                <template x-for="(section, si) in entryView(selectedEntry)" :key="si">
                                    <div>
                                        <template x-if="section.type === 'kv'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-kv-table">
                                                    <template x-for="item in section.items" :key="item.key">
                                                        <div style="display:contents">
                                                            <span class="ts-kv-key" x-text="item.key"></span>
                                                            <span class="ts-kv-val" x-text="item.val"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                        <template x-if="section.type === 'code'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-code-block">
                                                    <button class="ts-copy-btn" @click.stop="copyToClipboard($el, section.val)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                                    <pre class="ts-json" style="max-height:280px" x-text="typeof section.val === 'string' ? section.val : JSON.stringify(section.val, null, 2)"></pre>
                                                </div>
                                            </div>
                                        </template>
                                        <template x-if="section.type === 'list'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-badge-list">
                                                    <template x-for="(item, li) in section.items" :key="li">
                                                        <span class="ts-chip-plain" x-text="item"></span>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                        <template x-if="section.type === 'preview'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-preview-block">
                                                    <template x-for="pair in Object.entries(section.val)" :key="pair[0]">
                                                        <div class="ts-preview-line" :class="{ active: parseInt(pair[0]) === section.highlight }">
                                                            <span class="ts-preview-line-num" x-text="pair[0]"></span>
                                                            <span class="ts-preview-line-code" x-text="pair[1]"></span>
                                                        </div>
                                                    </template>
                                                </div>
                                            </div>
                                        </template>
                                        <template x-if="section.type === 'stack'">
                                            <div>
                                                <div class="ts-detail-section-title" x-text="section.title"></div>
                                                <div class="ts-stack-wrap">
                                                    <div class="ts-stack-header" @click.stop="entryStackExpanded = !entryStackExpanded">
                                                        <span>
                                                            <span x-text="entryStackExpanded ? '▼' : '▶'"></span>
                                                            Stack trace
                                                            <span x-text="`(${section.val.length} frames)`"></span>
                                                        </span>
                                                        <div style="display:flex;gap:.5rem">
                                                            <span x-text="`${section.val.filter(f=>f.is_app_code).length} app`" style="color:#6366f1;font-weight:700"></span>
                                                            <span x-text="`${section.val.filter(f=>!f.is_app_code).length} vendor`" style="color:#9ca3af"></span>
                                                        </div>
                                                    </div>
                                                    <template x-if="entryStackExpanded">
                                                        <div>
                                                            <template x-for="(frame, idx) in section.val" :key="idx">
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
                                            </div>
                                        </template>
                                        {{-- Log level alert banner --}}
                                        <template x-if="section.type === 'alert'">
                                            <div class="ts-log-alert" :class="`ts-log-${section.level === 'alert' ? 'alert-lvl' : section.level}`">
                                                <div class="ts-log-alert-header">
                                                    <span class="ts-log-alert-label" x-text="section.levelLabel || (section.level || '').toUpperCase()"></span>
                                                </div>
                                                <div class="ts-log-alert-message" x-text="section.message"></div>
                                            </div>
                                        </template>
                                    </div>
                                </template>
                                {{-- Raw JSON toggle --}}
                                <div style="margin-top:.75rem">
                                    <button class="ts-detail-link" style="background:none;border:none;cursor:pointer;padding:0;font-size:.78rem" @click.stop="showRawEntry=!showRawEntry" x-text="showRawEntry ? '▼ Hide raw JSON' : '▶ Show raw JSON'"></button>
                                    <template x-if="showRawEntry">
                                        <div class="ts-code-block" style="margin-top:.5rem">
                                            <button class="ts-copy-btn" @click.stop="copyToClipboard($el, selectedEntry.content)" type="button"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>Copy</span></button>
                                            <pre class="ts-json" x-text="JSON.stringify(selectedEntry.content, null, 2)"></pre>
                                        </div>
                                    </template>
                                </div>
                                <div x-show="selectedEntry.batch_id" class="ts-batch-id-line">
                                    Batch: <code style="font-size:.72rem" x-text="selectedEntry.batch_id"></code>
                                    &nbsp;·&nbsp;
                                    <a href="#" @click.prevent="filters.batch_id = selectedEntry.batch_id; search()" class="ts-detail-link">Filter batch</a>
                                </div>
                            </div>
