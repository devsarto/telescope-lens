                {{-- ─── Detail panel ───────────────────────────── --}}
                <aside class="ts-detail-panel" x-ref="detailPanel">
                    <template x-if="!selectedEntry">
                        <div class="ts-detail-empty">
                            <svg width="32" height="32" fill="none" stroke="currentColor" stroke-width="1.5" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M8.625 12a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H8.25m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0H12m4.125 0a.375.375 0 11-.75 0 .375.375 0 01.75 0zm0 0h-.375M21 12c0 4.556-4.03 8.25-9 8.25a9.764 9.764 0 01-2.555-.337A5.972 5.972 0 015.41 20.97a5.969 5.969 0 01-.474-.065 4.48 4.48 0 00.978-2.025c.09-.457-.133-.901-.467-1.226C3.93 16.178 3 14.189 3 12c0-4.556 4.03-8.25 9-8.25s9 3.694 9 8.25z"/>
                            </svg>
                            <span>Select an entry to inspect</span>
                        </div>
                    </template>

                    <template x-if="selectedEntry">
                        <div style="display:flex;flex-direction:column;height:100%">
                            {{-- Tabs --}}
                            <div class="ts-detail-tabs">
                                <button class="ts-tab" :class="{active: detailTab==='entry'}" @click="detailTab='entry'">Entry</button>
                                <button
                                    class="ts-tab"
                                    :class="{active: detailTab==='batch-tree'}"
                                    @click="loadBatchTree()"
                                    x-show="selectedEntry && selectedEntry.batch_id"
                                >Batch Tree</button>
                                <button
                                    class="ts-tab"
                                    :class="{active: detailTab==='timeline'}"
                                    @click="loadTimeline()"
                                    x-show="selectedEntry && selectedEntry.batch_id"
                                >Timeline</button>
                                <button
                                    class="ts-tab"
                                    :class="{active: detailTab==='performance'}"
                                    @click="loadPerformance()"
                                    x-show="selectedEntry && selectedEntry.batch_id"
                                >Performance</button>
                                <button
                                    class="ts-tab"
                                    :class="{active: detailTab==='similar'}"
                                    @click="loadSimilarBatches()"
                                    x-show="selectedEntry && selectedEntry.batch_id"
                                    :title="!aiAvailable ? 'Requires AI/vector search to be configured' : 'Find similar batches using semantic similarity'"
                                    :style="!aiAvailable ? 'opacity:.45;cursor:not-allowed' : ''"
                                >✨ Similar</button>
                            </div>

                            @include('telescope-lens::partials.detail-tabs.entry')
                            @include('telescope-lens::partials.detail-tabs.batch-tree')
                            @include('telescope-lens::partials.detail-tabs.timeline')
                            @include('telescope-lens::partials.detail-tabs.performance')
                            @include('telescope-lens::partials.detail-tabs.similar')

                        </div>
                    </template>
                </aside>
