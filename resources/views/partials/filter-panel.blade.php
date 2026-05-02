            {{-- ─── Filter panel (now horizontal below toolbar) ──────── --}}
            <aside class="ts-filter-panel">
                <div class="ts-filter-group">
                    <label class="ts-filter-label">Type</label>
                    <select class="ts-filter-select" x-model="filters.type" @change="onTypeChange()">
                        <option value="">All</option>
                        <template x-for="t in types" :key="t.type">
                            <option :value="t.type" x-text="`${t.type} (${t.count})`"></option>
                        </template>
                    </select>
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Range</label>
                    <select class="ts-filter-select" x-model="filters.time_range" @change="search()">
                        <option value="">All time</option>
                        <option value="15m">15 min</option>
                        <option value="1h">1 hour</option>
                        <option value="6h">6 hours</option>
                        <option value="24h">24 hours</option>
                        <option value="7d">7 days</option>
                    </select>
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">From</label>
                    <input class="ts-filter-input" type="date" x-model="filters.date_from" @change="search()"
                        @click="$el.showPicker()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">To</label>
                    <input class="ts-filter-input" type="date" x-model="filters.date_to" @change="search()"
                        @click="$el.showPicker()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">User ID</label>
                    <input class="ts-filter-input" placeholder="e.g. 42" x-model="filters.user_id"
                        @keyup.enter="search()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Tag</label>
                    <input class="ts-filter-input" placeholder="e.g. Auth:1" x-model="filters.tag"
                        @keyup.enter="search()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Status</label>
                    <input class="ts-filter-input" placeholder="200, 500…" x-model="filters.status"
                        @keyup.enter="search()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Method</label>
                    <select class="ts-filter-select" x-model="filters.method" @change="search()">
                        <option value="">Any</option>
                        <option>GET</option>
                        <option>POST</option>
                        <option>PUT</option>
                        <option>PATCH</option>
                        <option>DELETE</option>
                    </select>
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Level</label>
                    <select class="ts-filter-select" x-model="filters.log_level" @change="search()">
                        <option value="">Any</option>
                        <option>debug</option>
                        <option>info</option>
                        <option>warning</option>
                        <option>error</option>
                        <option>critical</option>
                    </select>
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Limit</label>
                    <select class="ts-filter-select" x-model="filters.limit" @change="search()">
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                </div>
            </aside>
