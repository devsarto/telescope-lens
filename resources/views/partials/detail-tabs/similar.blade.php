                            {{-- Similar Batches tab --}}
                            <div class="ts-tab-content" x-show="detailTab === 'similar'" x-cloak>
                                <template x-if="similarLoading">
                                    <div class="ts-loading"><div class="ts-spinner"></div> Finding similar batches…</div>
                                </template>
                                <template x-if="!similarLoading && similarBatches.length === 0 && similarLoaded">
                                    <div class="ts-empty" style="padding:1.5rem;text-align:center;color:#6b7280;font-size:.875rem">
                                        No similar batches found — or AI vector search is not configured.
                                    </div>
                                </template>
                                <template x-if="!similarLoading && similarBatches.length > 0">
                                    <div>
                                        <div style="font-size:.72rem;color:#6b7280;margin-bottom:.75rem">
                                            Batches most similar to this one (semantic search)
                                        </div>
                                        <template x-for="(similar, si) in similarBatches" :key="si">
                                            <button
                                                class="ts-entry-row"
                                                style="width:100%;text-align:left"
                                                @click="selectEntry(similar)"
                                            >
                                                <div class="ts-acc-top">
                                                    <span class="ts-badge" :style="typeBadgeStyle(similar.type)" x-text="similar.type"></span>
                                                    <span class="ts-acc-title" x-text="entryTitle(similar)"></span>
                                                    <span class="ts-acc-time" x-text="relativeTime(similar.created_at)"></span>
                                                </div>
                                                <div class="ts-acc-sub" x-text="entrySub(similar)"></div>
                                            </button>
                                        </template>
                                    </div>
                                </template>
                            </div>
