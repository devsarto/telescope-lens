            {{-- ─── Filter panel (horizontal, below the toolbar). Selects apply at once; text fields on Enter or blur. --}}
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
                    <select class="ts-filter-select" x-model="filters.time_range" @change="onRangeChange()">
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
                    <input class="ts-filter-input" type="date" x-model="filters.date_from" @change="onDateChange()"
                        :max="filters.date_to || null" @click="$el.showPicker()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">To</label>
                    <input class="ts-filter-input" type="date" x-model="filters.date_to" @change="onDateChange()"
                        :min="filters.date_from || null" @click="$el.showPicker()" />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">User ID</label>
                    <input class="ts-filter-input" placeholder="e.g. 42" x-model.trim="filters.user_id"
                        @change="search()" title="The signed-in user's id. Applies on Enter or when you leave the field." />
                </div>

                <div class="ts-filter-group">
                    <label class="ts-filter-label">Tag</label>
                    <input class="ts-filter-input" placeholder="e.g. Auth:1" x-model.trim="filters.tag"
                        @change="search()" title="An exact Telescope tag. Applies on Enter or when you leave the field." />
                </div>

                <div class="ts-filter-group" x-show="filterApplies('status')">
                    <label class="ts-filter-label">Status</label>
                    <input class="ts-filter-input" placeholder="e.g. 500" x-model.trim="filters.status"
                        @change="search()" title="An HTTP status such as 500, or a job status such as failed. Applies on Enter or when you leave the field." />
                </div>

                <div class="ts-filter-group" x-show="filterApplies('method')">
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

                <div class="ts-filter-group" x-show="filterApplies('log_level')">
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
                    <label class="ts-filter-label">Per page</label>
                    <select class="ts-filter-select" x-model="filters.limit" @change="search()">
                        <option value="25">25</option>
                        <option value="50">50</option>
                        <option value="100">100</option>
                    </select>
                </div>
            </aside>
