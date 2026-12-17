            <div class="ts-toolbar">
                {{-- Search wrap: input + AI toggle pill --}}
                <div class="ts-search-wrap">
                    <input class="ts-search-input" x-model="query" @keyup.enter="search()"
                        :placeholder="semanticMode ?
                            '✨ Describe what you\'re looking for, e.g. payment errors for user 5 in last 24h…' :
                            'Search Telescope entries…'"
                        x-ref="searchInput" aria-label="Search entries" />
                    <button type="button" class="ts-search-clear" x-show="query" x-cloak
                        @click="query = ''; search(); $refs.searchInput.focus()" aria-label="Clear search" title="Clear search">&times;</button>
                    <button type="button" class="ts-ai-pill" :class="{ active: semanticMode, disabled: !aiAvailable }"
                        @click="aiAvailable ? (semanticMode = !semanticMode) : null"
                        :title="!aiAvailable ?
                            'AI search unavailable — no embedding provider configured. Set TELESCOPE_EMBEDDING_PROVIDER in your .env.' :
                            (semanticMode ? 'AI semantic search active — click to switch to classic SQL search' :
                                'Enable AI semantic search')"
                        :style="!aiAvailable ? 'opacity:.45;cursor:not-allowed' : ''">✨ AI</button>
                </div>
                <button class="ts-btn ts-btn-primary" @click="search()">Search</button>
                <button class="ts-btn ts-btn-muted" @click="resetAll()">Reset</button>
            </div>
