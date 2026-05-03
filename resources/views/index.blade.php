<!DOCTYPE html>
<html lang="en" x-data="telescopeSarto()" x-init="init()">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Telescope Lens — DevSarto</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <style>
        [x-cloak] { display: none !important; }
        .entry-badge-request      { @apply bg-blue-100 text-blue-800; }
        .entry-badge-query        { @apply bg-yellow-100 text-yellow-800; }
        .entry-badge-exception    { @apply bg-red-100 text-red-800; }
        .entry-badge-job          { @apply bg-purple-100 text-purple-800; }
        .entry-badge-log          { @apply bg-gray-100 text-gray-700; }
        .entry-badge-cache        { @apply bg-green-100 text-green-800; }
        .entry-badge-command      { @apply bg-indigo-100 text-indigo-800; }
        .entry-badge-gate         { @apply bg-pink-100 text-pink-800; }
        .entry-badge-model        { @apply bg-teal-100 text-teal-800; }
        .entry-badge-notification { @apply bg-orange-100 text-orange-800; }
        .entry-badge-event        { @apply bg-cyan-100 text-cyan-800; }
        .entry-badge-mail         { @apply bg-lime-100 text-lime-800; }
        .entry-badge-schedule     { @apply bg-violet-100 text-violet-800; }
        .entry-badge-redis        { @apply bg-rose-100 text-rose-800; }
        .entry-badge-client_request { @apply bg-sky-100 text-sky-800; }
        .scrollbar-thin::-webkit-scrollbar { width: 4px; }
        .scrollbar-thin::-webkit-scrollbar-track { background: #f1f5f9; }
        .scrollbar-thin::-webkit-scrollbar-thumb { background: #94a3b8; border-radius: 2px; }
        pre { white-space: pre-wrap; word-break: break-word; }
    </style>
</head>
<body class="bg-slate-50 min-h-screen font-sans text-slate-800">

<!-- Top Nav -->
<nav class="bg-white border-b border-slate-200 px-4 py-3 flex items-center gap-3 sticky top-0 z-40 shadow-sm">
    <div class="flex items-center gap-2 min-w-max">
        <span class="text-xl">🔭</span>
        <span class="font-bold text-slate-900 text-base">Telescope</span>
        <span class="font-bold text-indigo-600 text-base">Sarto</span>
        <span class="text-xs text-slate-400 ml-1">by DevSarto</span>
    </div>

    <!-- Search bar -->
    <div class="flex-1 flex gap-2 max-w-2xl mx-auto">
        <div class="relative flex-1">
            <span class="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400">
                <template x-if="!semanticMode"><span>🔍</span></template>
                <template x-if="semanticMode"><span>🧠</span></template>
            </span>
            <input
                type="text"
                x-model="query"
                @keyup.enter="doSearch()"
                :placeholder="semanticMode ? 'Natural language: e.g. payment gateway timeout errors last 24h' : 'Filter by content, type, URI…'"
                class="w-full pl-9 pr-4 py-2 border border-slate-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400 focus:border-transparent"
            />
        </div>
        <button @click="doSearch()" :disabled="loading"
            class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white text-sm font-medium rounded-lg transition">
            <span x-show="!loading">Search</span>
            <span x-show="loading">…</span>
        </button>
        <button @click="clearAll()"
            class="px-3 py-2 text-slate-500 hover:text-slate-700 hover:bg-slate-100 text-sm rounded-lg transition" title="Clear all">
            ✕
        </button>
    </div>

    <!-- Semantic toggle -->
    <label class="flex items-center gap-2 cursor-pointer min-w-max">
        <div class="relative">
            <input type="checkbox" class="sr-only" x-model="semanticMode">
            <div class="w-10 h-5 rounded-full transition" :class="semanticMode ? 'bg-indigo-500' : 'bg-slate-300'"></div>
            <div class="absolute top-0.5 left-0.5 w-4 h-4 bg-white rounded-full shadow transition-transform"
                 :class="semanticMode ? 'translate-x-5' : ''"></div>
        </div>
        <span class="text-xs font-medium" :class="semanticMode ? 'text-indigo-600' : 'text-slate-500'">
            AI Search
        </span>
    </label>
</nav>

<div class="flex h-[calc(100vh-57px)]">

    <!-- ── Left sidebar: Filters ── -->
    <aside class="w-64 min-w-[15rem] bg-white border-r border-slate-200 flex flex-col overflow-y-auto scrollbar-thin">
        <div class="p-4 border-b border-slate-100">
            <h2 class="text-xs font-semibold text-slate-500 uppercase tracking-wider mb-3">Filters</h2>

            <!-- Type -->
            <div class="mb-3">
                <label class="block text-xs text-slate-500 mb-1">Entry Type</label>
                <select x-model="filters.type" @change="doSearch()"
                    class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400">
                    <option value="">All types</option>
                    <template x-for="t in availableTypes" :key="t.type">
                        <option :value="t.type" x-text="`${t.type} (${t.count.toLocaleString()})`"></option>
                    </template>
                </select>
            </div>

            <!-- Time range -->
            <div class="mb-3">
                <label class="block text-xs text-slate-500 mb-1">Time Range</label>
                <div class="grid grid-cols-4 gap-1">
                    <template x-for="tr in ['1h','24h','7d','30d']" :key="tr">
                        <button @click="setTimeRange(tr)"
                            :class="filters.time_range === tr ? 'bg-indigo-600 text-white' : 'bg-slate-100 text-slate-600 hover:bg-slate-200'"
                            class="text-xs py-1 rounded transition" x-text="tr">
                        </button>
                    </template>
                </div>
            </div>

            <!-- Custom date range -->
            <div class="mb-3">
                <label class="block text-xs text-slate-500 mb-1">From Date</label>
                <input type="date" x-model="filters.date_from" @change="doSearch()"
                    class="w-full text-xs border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
            </div>
            <div class="mb-3">
                <label class="block text-xs text-slate-500 mb-1">To Date</label>
                <input type="date" x-model="filters.date_to" @change="doSearch()"
                    class="w-full text-xs border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
            </div>

            <!-- User ID -->
            <div class="mb-3">
                <label class="block text-xs text-slate-500 mb-1">User ID</label>
                <input type="number" x-model="filters.user_id" @keyup.enter="doSearch()" placeholder="e.g. 1"
                    class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
            </div>

            <!-- User email -->
            <div class="mb-3">
                <label class="block text-xs text-slate-500 mb-1">User Email</label>
                <input type="email" x-model="filters.user_email" @keyup.enter="doSearch()" placeholder="user@mail.com"
                    class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
            </div>

            <!-- Tag autocomplete -->
            <div class="mb-3 relative">
                <label class="block text-xs text-slate-500 mb-1">Tag</label>
                <input type="text" x-model="tagInput" @input.debounce.300ms="fetchTagSuggestions()"
                    @keyup.enter="filters.tag = tagInput; tagSuggestions=[]; doSearch()"
                    placeholder="Auth:1, App\Models\Order…"
                    class="w-full text-xs border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
                <div x-show="tagSuggestions.length" x-cloak
                    class="absolute z-10 w-full bg-white border border-slate-200 rounded shadow-lg mt-1 max-h-40 overflow-y-auto">
                    <template x-for="s in tagSuggestions" :key="s.tag">
                        <button @click="filters.tag = s.tag; tagInput = s.tag; tagSuggestions = []; doSearch()"
                            class="w-full text-left px-3 py-1.5 text-xs hover:bg-indigo-50 truncate"
                            x-text="`${s.tag} (${s.count})`"></button>
                    </template>
                </div>
            </div>

            <!-- Type-specific: HTTP status -->
            <template x-if="filters.type === 'request' || filters.type === 'client_request' || !filters.type">
                <div class="mb-3">
                    <label class="block text-xs text-slate-500 mb-1">HTTP Status</label>
                    <input type="number" x-model="filters.status" @keyup.enter="doSearch()" placeholder="e.g. 500"
                        class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
                </div>
            </template>

            <!-- Type-specific: HTTP method -->
            <template x-if="filters.type === 'request' || !filters.type">
                <div class="mb-3">
                    <label class="block text-xs text-slate-500 mb-1">HTTP Method</label>
                    <select x-model="filters.method" @change="doSearch()"
                        class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400">
                        <option value="">Any</option>
                        <option>GET</option><option>POST</option><option>PUT</option>
                        <option>PATCH</option><option>DELETE</option>
                    </select>
                </div>
            </template>

            <!-- Type-specific: log level -->
            <template x-if="filters.type === 'log' || !filters.type">
                <div class="mb-3">
                    <label class="block text-xs text-slate-500 mb-1">Log Level</label>
                    <select x-model="filters.level" @change="doSearch()"
                        class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400">
                        <option value="">Any</option>
                        <option>debug</option><option>info</option><option>warning</option>
                        <option>error</option><option>critical</option>
                    </select>
                </div>
            </template>

            <!-- Type-specific: slow query -->
            <template x-if="filters.type === 'query' || !filters.type">
                <div class="mb-3 flex items-center gap-2">
                    <input type="checkbox" id="slow" x-model="filters.slow" @change="doSearch()" class="rounded"/>
                    <label for="slow" class="text-xs text-slate-600 cursor-pointer">Slow queries only</label>
                </div>
            </template>

            <!-- URI contains -->
            <template x-if="filters.type === 'request' || !filters.type">
                <div class="mb-3">
                    <label class="block text-xs text-slate-500 mb-1">URI contains</label>
                    <input type="text" x-model="filters.uri_contains" @keyup.enter="doSearch()" placeholder="/api/orders"
                        class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
                </div>
            </template>

            <!-- SQL contains -->
            <template x-if="filters.type === 'query' || !filters.type">
                <div class="mb-3">
                    <label class="block text-xs text-slate-500 mb-1">SQL contains</label>
                    <input type="text" x-model="filters.sql_contains" @keyup.enter="doSearch()" placeholder="select * from orders"
                        class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
                </div>
            </template>

            <!-- Exception class -->
            <template x-if="filters.type === 'exception' || !filters.type">
                <div class="mb-3">
                    <label class="block text-xs text-slate-500 mb-1">Exception class</label>
                    <input type="text" x-model="filters.exception_class" @keyup.enter="doSearch()" placeholder="RuntimeException"
                        class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
                </div>
            </template>

            <!-- Batch ID -->
            <div class="mb-3">
                <label class="block text-xs text-slate-500 mb-1">Batch ID</label>
                <input type="text" x-model="filters.batch_id" @keyup.enter="doSearch()" placeholder="uuid…"
                    class="w-full text-xs border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400"/>
            </div>

            <!-- Index only -->
            <div class="mb-3 flex items-center gap-2">
                <input type="checkbox" id="index_only" x-model="filters.index_only" @change="doSearch()" class="rounded"/>
                <label for="index_only" class="text-xs text-slate-600 cursor-pointer">Index-only entries</label>
            </div>

            <!-- Limit -->
            <div class="mb-1">
                <label class="block text-xs text-slate-500 mb-1">Results limit</label>
                <select x-model="filters.limit" @change="doSearch()"
                    class="w-full text-sm border border-slate-200 rounded px-2 py-1.5 focus:outline-none focus:ring-1 focus:ring-indigo-400">
                    <option value="25">25</option>
                    <option value="50" selected>50</option>
                    <option value="100">100</option>
                </select>
            </div>
        </div>

        <!-- Active filter chips -->
        <div class="p-3 border-b border-slate-100">
            <template x-if="activeFilterCount > 0">
                <div>
                    <div class="text-xs text-slate-400 mb-1.5" x-text="`${activeFilterCount} filter(s) active`"></div>
                    <button @click="clearFilters()" class="text-xs text-red-500 hover:text-red-700 underline">Clear filters</button>
                </div>
            </template>
            <template x-if="activeFilterCount === 0">
                <div class="text-xs text-slate-400 italic">No active filters</div>
            </template>
        </div>

        <!-- Stats -->
        <div class="p-4 mt-auto text-xs text-slate-400 space-y-1">
            <div x-text="`${total.toLocaleString()} result(s)`"></div>
            <div x-show="searchType" x-text="`Mode: ${searchType}`"></div>
            <div x-show="processedQuery && processedQuery !== query" class="truncate" x-text="`Intent: ${processedQuery}`"></div>
        </div>
    </aside>

    <!-- ── Main: Entry list ── -->
    <main class="flex-1 flex overflow-hidden">

        <!-- Entry list panel -->
        <div class="flex-1 overflow-y-auto scrollbar-thin bg-slate-50"
             :class="selectedEntry ? 'hidden lg:block lg:w-1/2 lg:flex-none' : 'w-full'">

            <!-- List header -->
            <div class="sticky top-0 bg-white border-b border-slate-200 px-4 py-2 flex items-center justify-between">
                <span class="text-xs text-slate-500" x-text="`${entries.length} of ${total.toLocaleString()} entries`"></span>
                <div class="flex gap-2">
                    <button @click="loadMore()" x-show="hasMore && !loading"
                        class="text-xs text-indigo-600 hover:underline">Load more ↓</button>
                    <div x-show="loading" class="text-xs text-slate-400 animate-pulse">Loading…</div>
                </div>
            </div>

            <!-- Empty state -->
            <template x-if="!loading && entries.length === 0">
                <div class="flex flex-col items-center justify-center h-64 text-slate-400">
                    <span class="text-4xl mb-3">🔍</span>
                    <p class="text-sm">No entries found</p>
                    <p class="text-xs mt-1">Try adjusting your filters or search query</p>
                </div>
            </template>

            <!-- Entries -->
            <div class="divide-y divide-slate-100">
                <template x-for="entry in entries" :key="entry.uuid">
                    <div @click="selectEntry(entry)"
                        :class="selectedEntry?.uuid === entry.uuid ? 'bg-indigo-50 border-l-4 border-indigo-500' : 'hover:bg-white border-l-4 border-transparent'"
                        class="px-4 py-3 cursor-pointer transition group">

                        <div class="flex items-start gap-2">
                            <!-- Type badge -->
                            <span :class="`entry-badge-${entry.type}`"
                                class="text-xs font-medium px-2 py-0.5 rounded-full mt-0.5 min-w-max">
                                <span x-text="entry.type"></span>
                            </span>

                            <div class="flex-1 min-w-0">
                                <!-- Main line -->
                                <p class="text-sm text-slate-800 truncate font-medium" x-text="entryTitle(entry)"></p>
                                <!-- Sub line -->
                                <p class="text-xs text-slate-500 truncate mt-0.5" x-text="entrySummary(entry)"></p>

                                <!-- Meta row -->
                                <div class="flex items-center gap-3 mt-1">
                                    <span class="text-xs text-slate-400" x-text="formatTime(entry.created_at)"></span>
                                    <template x-if="entry.batch_id">
                                        <button @click.stop="filterByBatch(entry.content?.updated_batch_id || entry.batch_id)"
                                            class="text-xs text-indigo-400 hover:text-indigo-600 font-mono truncate max-w-[8rem]"
                                            x-text="`batch: ${(entry.content?.updated_batch_id || entry.batch_id).substring(0,8)}…`" title="Filter by this batch"></button>
                                    </template>
                                    <template x-if="entry.type === 'exception'">
                                        <span class="text-xs text-red-400">⚠</span>
                                    </template>
                                    <template x-if="!entry.should_display_on_index">
                                        <span class="text-xs text-slate-300" title="Not shown on index">hidden</span>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>
            </div>

            <!-- Load more button at bottom -->
            <div x-show="hasMore && entries.length > 0" class="p-4 text-center">
                <button @click="loadMore()" :disabled="loading"
                    class="px-4 py-2 text-sm text-indigo-600 border border-indigo-200 rounded-lg hover:bg-indigo-50 disabled:opacity-50 transition">
                    Load more entries
                </button>
            </div>
        </div>

        <!-- ── Detail panel ── -->
        <div x-show="selectedEntry" x-cloak
            class="w-full lg:w-1/2 bg-white border-l border-slate-200 flex flex-col overflow-hidden">

            <!-- Detail header -->
            <div class="flex items-center justify-between px-4 py-3 border-b border-slate-200 bg-white sticky top-0">
                <div class="flex items-center gap-2 min-w-0">
                    <button @click="selectedEntry = null; entryDetail = null"
                        class="text-slate-400 hover:text-slate-600 lg:hidden mr-1">←</button>
                    <template x-if="selectedEntry">
                        <span :class="`entry-badge-${selectedEntry.type}`"
                            class="text-xs font-medium px-2 py-0.5 rounded-full">
                            <span x-text="selectedEntry?.type"></span>
                        </span>
                    </template>
                    <span class="text-xs font-mono text-slate-400 truncate" x-text="selectedEntry?.uuid"></span>
                </div>
                <div class="flex items-center gap-2">
                    <template x-if="selectedEntry?.batch_id">
                        <button @click="filterByBatch(effectiveBatchId())"
                            class="text-xs text-indigo-500 hover:underline" title="Show all entries in this batch">
                            Show batch
                        </button>
                    </template>
                    <button @click="selectedEntry = null; entryDetail = null"
                        class="hidden lg:block text-slate-400 hover:text-slate-600 text-lg leading-none">×</button>
                </div>
            </div>

            <!-- Detail content -->
            <div class="overflow-y-auto scrollbar-thin flex-1 p-4 space-y-4">
                <template x-if="detailLoading">
                    <div class="text-center py-8 text-slate-400 animate-pulse">Loading detail…</div>
                </template>

                <template x-if="entryDetail && !detailLoading">
                    <div>
                        <!-- Metadata -->
                        <div class="grid grid-cols-2 gap-2 text-xs mb-4">
                            <div class="bg-slate-50 rounded p-2">
                                <div class="text-slate-400 mb-0.5">Created</div>
                                <div class="font-medium" x-text="entryDetail.entry.created_at"></div>
                            </div>
                            <div class="bg-slate-50 rounded p-2">
                                <div class="text-slate-400 mb-0.5">Display on index</div>
                                <div class="font-medium" x-text="entryDetail.entry.should_display_on_index ? '✓ Yes' : '✗ No'"></div>
                            </div>
                            <template x-if="entryDetail.entry.batch_id">
                                <div class="bg-slate-50 rounded p-2 col-span-2">
                                    <div class="text-slate-400 mb-0.5">Batch ID</div>
                                    <div class="font-mono text-xs break-all" x-text="entryDetail.entry.batch_id"></div>
                                </div>
                            </template>
                            <template x-if="entryDetail.entry.family_hash">
                                <div class="bg-slate-50 rounded p-2 col-span-2">
                                    <div class="text-slate-400 mb-0.5">Family hash</div>
                                    <div class="font-mono text-xs break-all" x-text="entryDetail.entry.family_hash"></div>
                                </div>
                            </template>
                        </div>

                        <!-- Content -->
                        <div class="mb-4">
                            <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">Content</h3>
                            <div class="bg-slate-900 rounded-lg overflow-hidden">
                                <pre class="text-green-400 text-xs p-4 overflow-x-auto max-h-96 scrollbar-thin"
                                    x-text="JSON.stringify(entryDetail.entry.content, null, 2)"></pre>
                            </div>
                        </div>

                        <!-- Same batch -->
                        <template x-if="entryDetail.related.same_batch.length > 0">
                            <div class="mb-4">
                                <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">
                                    Same batch (<span x-text="entryDetail.related.same_batch.length"></span> entries)
                                </h3>
                                <div class="space-y-1">
                                    <template x-for="rel in entryDetail.related.same_batch" :key="rel.uuid">
                                        <button @click="loadEntryDetail(rel)"
                                            class="w-full flex items-center gap-2 text-left text-xs p-2 rounded hover:bg-slate-50 transition">
                                            <span :class="`entry-badge-${rel.type}`"
                                                class="text-xs px-1.5 py-0.5 rounded-full font-medium" x-text="rel.type"></span>
                                            <span class="font-mono text-slate-400 truncate" x-text="rel.uuid.substring(0,12) + '…'"></span>
                                            <span class="text-slate-400 ml-auto" x-text="formatTime(rel.created_at)"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </template>

                        <!-- Same family -->
                        <template x-if="entryDetail.related.same_family.length > 0">
                            <div class="mb-4">
                                <h3 class="text-xs font-semibold text-slate-500 uppercase tracking-wide mb-2">
                                    Same family (<span x-text="entryDetail.related.same_family.length"></span> occurrences)
                                </h3>
                                <div class="space-y-1">
                                    <template x-for="rel in entryDetail.related.same_family" :key="rel.uuid">
                                        <button @click="loadEntryDetail(rel)"
                                            class="w-full flex items-center gap-2 text-left text-xs p-2 rounded hover:bg-slate-50 transition">
                                            <span :class="`entry-badge-${rel.type}`"
                                                class="text-xs px-1.5 py-0.5 rounded-full font-medium" x-text="rel.type"></span>
                                            <span class="font-mono text-slate-400 truncate" x-text="rel.uuid.substring(0,12) + '…'"></span>
                                            <span class="text-slate-400 ml-auto" x-text="formatTime(rel.created_at)"></span>
                                        </button>
                                    </template>
                                </div>
                            </div>
                        </template>
                    </div>
                </template>
            </div>
        </div>
    </main>
</div>

<script>
function telescopeSarto() {
    return {
        // State
        query: '',
        semanticMode: false,
        loading: false,
        detailLoading: false,
        entries: [],
        total: 0,
        hasMore: false,
        lastSequence: null,
        searchType: '',
        processedQuery: '',
        selectedEntry: null,
        entryDetail: null,
        availableTypes: [],
        tagInput: '',
        tagSuggestions: [],

        filters: {
            type: '',
            time_range: '',
            date_from: '',
            date_to: '',
            user_id: '',
            user_email: '',
            tag: '',
            status: '',
            method: '',
            level: '',
            slow: false,
            uri_contains: '',
            sql_contains: '',
            exception_class: '',
            batch_id: '',
            index_only: false,
            limit: '50',
        },

        get activeFilterCount() {
            return Object.entries(this.filters).filter(([k, v]) => {
                if (k === 'limit') return false;
                if (k === 'index_only' || k === 'slow') return v === true;
                return v !== '' && v !== false;
            }).length;
        },

        async init() {
            await this.loadTypes();
            await this.doSearch();
        },

        async loadTypes() {
            try {
                const r = await fetch('{{ url(config("telescope-lens.route.prefix", "telescope-lens") . "/types") }}');
                const d = await r.json();
                this.availableTypes = d.types || [];
            } catch (e) { console.warn('types load failed', e); }
        },

        buildParams(extraParams = {}) {
            const p = new URLSearchParams();
            Object.entries(this.filters).forEach(([k, v]) => {
                if (k === 'limit') { p.set('limit', v); return; }
                if (k === 'slow' || k === 'index_only') { if (v) p.set(k, 'true'); return; }
                if (v !== '' && v !== false) p.set(k, v);
            });
            Object.entries(extraParams).forEach(([k, v]) => p.set(k, v));
            return p;
        },

        async doSearch(append = false) {
            this.loading = true;
            if (!append) {
                this.entries = [];
                this.lastSequence = null;
                this.hasMore = false;
            }

            try {
                let url, params;

                if (this.semanticMode && this.query.trim()) {
                    params = this.buildParams({ q: this.query });
                    url = '{{ url(config("telescope-lens.route.prefix", "telescope-lens") . "/search") }}?' + params;
                } else {
                    params = this.buildParams(this.query.trim() ? { q: this.query } : {});
                    if (append && this.lastSequence) params.set('before_sequence', this.lastSequence);
                    url = '{{ url(config("telescope-lens.route.prefix", "telescope-lens") . "/entries") }}?' + params;
                }

                const r = await fetch(url);
                const d = await r.json();

                const newEntries = d.entries || [];

                if (append) {
                    this.entries.push(...newEntries);
                } else {
                    this.entries = newEntries;
                }

                this.total = d.total ?? newEntries.length;
                this.searchType = d.type || '';
                this.processedQuery = d.processed_query || '';
                this.hasMore = newEntries.length >= parseInt(this.filters.limit);

                if (newEntries.length > 0) {
                    this.lastSequence = null; // will be fetched from last entry on next load
                }

            } catch (e) {
                console.error('Search failed', e);
            } finally {
                this.loading = false;
            }
        },

        async loadMore() {
            if (!this.entries.length) return;
            // Get sequence of last entry for cursor
            const last = this.entries[this.entries.length - 1];
            // Fetch detail to get sequence, or just use index
            const params = this.buildParams();
            params.set('before_sequence', last._sequence || '');

            // Simpler: just append with offset not supported — use before_sequence
            // We need to store sequence on entries; fetch a bit differently
            await this.loadMoreEntries();
        },

        async loadMoreEntries() {
            this.loading = true;
            try {
                // fetch the last entry's actual sequence from DB via a detail call
                const last = this.entries[this.entries.length - 1];
                const r2 = await fetch(`{{ url(config("telescope-lens.route.prefix", "telescope-lens") . "/entries") }}/${last.uuid}`);
                const d2 = await r2.json();
                // Telescope entries have sequence — we don't expose it in detail... use another approach
                // Instead use: offset via total already fetched
                const params = this.buildParams(this.query.trim() ? { q: this.query } : {});
                params.set('limit', this.filters.limit);
                // Fall back: request with before_sequence if we stored it
                if (this.lastSequence) params.set('before_sequence', this.lastSequence);

                const r = await fetch('{{ url(config("telescope-lens.route.prefix", "telescope-lens") . "/entries") }}?' + params);
                const d = await r.json();
                const newEntries = (d.entries || []).filter(e => !this.entries.find(ex => ex.uuid === e.uuid));
                this.entries.push(...newEntries);
                this.hasMore = newEntries.length >= parseInt(this.filters.limit);
            } catch(e) {
                console.error(e);
            } finally {
                this.loading = false;
            }
        },

        setTimeRange(tr) {
            if (this.filters.time_range === tr) {
                this.filters.time_range = '';
            } else {
                this.filters.time_range = tr;
                this.filters.date_from = '';
                this.filters.date_to = '';
            }
            this.doSearch();
        },

        filterByBatch(batchId) {
            this.filters.batch_id = batchId;
            this.query = '';
            this.doSearch();
        },

        async selectEntry(entry) {
            this.selectedEntry = entry;
            await this.loadEntryDetail(entry);
        },

        async loadEntryDetail(entry) {
            this.detailLoading = true;
            this.entryDetail = null;
            this.selectedEntry = entry;
            try {
                const r = await fetch(`{{ url(config("telescope-lens.route.prefix", "telescope-lens") . "/entries") }}/${entry.uuid}`);
                this.entryDetail = await r.json();
            } catch(e) {
                console.error('detail load failed', e);
            } finally {
                this.detailLoading = false;
            }
        },

        async fetchTagSuggestions() {
            if (this.tagInput.length < 2) { this.tagSuggestions = []; return; }
            try {
                const r = await fetch(`{{ url(config("telescope-lens.route.prefix", "telescope-lens") . "/tags") }}?q=${encodeURIComponent(this.tagInput)}`);
                const d = await r.json();
                this.tagSuggestions = (d.tags || []).slice(0, 8);
            } catch(e) { this.tagSuggestions = []; }
        },

        clearFilters() {
            Object.keys(this.filters).forEach(k => {
                if (k === 'limit') return;
                this.filters[k] = (k === 'slow' || k === 'index_only') ? false : '';
            });
            this.tagInput = '';
            this.doSearch();
        },

        clearAll() {
            this.query = '';
            this.clearFilters();
        },

        // ── Entry display helpers ──

        entryTitle(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'request':
                    return `${c.method || 'GET'} ${c.uri || '/'}`;
                case 'query':
                    return c.sql ? c.sql.substring(0, 100) : 'SQL Query';
                case 'exception':
                    return c.class || 'Exception';
                case 'job':
                    return c.displayName || c.job || 'Job';
                case 'log':
                    return c.message ? c.message.substring(0, 100) : 'Log entry';
                case 'cache':
                    return `${(c.type || 'cache').toUpperCase()} ${c.key || ''}`;
                case 'command':
                    return c.command || 'Artisan command';
                case 'gate':
                    return `${c.result || 'checked'}: ${c.ability || 'ability'}`;
                case 'model':
                    return `${c.action || 'model'}: ${(c.model || '').split('\\').pop()}`;
                case 'notification':
                    return (c.notification || '').split('\\').pop() || 'Notification';
                case 'event':
                    return (c.name || '').split('\\').pop() || 'Event';
                case 'mail':
                    return c.subject || (c.mailable || '').split('\\').pop() || 'Mail';
                case 'schedule':
                    return c.command || 'Scheduled task';
                case 'client_request':
                    return `${c.method || 'GET'} ${c.uri || '/'}`;
                default:
                    return entry.type;
            }
        },

        entrySummary(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'request': {
                    const parts = [];
                    if (c.response_status) parts.push(`${c.response_status}`);
                    if (c.duration) parts.push(`${c.duration}ms`);
                    if (c.ip_address) parts.push(c.ip_address);
                    if (c.user?.email) parts.push(`👤 ${c.user.email}`);
                    return parts.join(' · ');
                }
                case 'query': {
                    const parts = [];
                    if (c.time) parts.push(`${c.time}ms`);
                    if (c.slow) parts.push('🐌 SLOW');
                    if (c.connection) parts.push(c.connection);
                    return parts.join(' · ');
                }
                case 'exception':
                    return c.message ? c.message.substring(0, 120) : '';
                case 'job':
                    return [c.status, c.queue].filter(Boolean).join(' · ');
                case 'log':
                    return c.level ? `[${c.level.toUpperCase()}]` : '';
                case 'cache':
                    return c.key || '';
                default:
                    return '';
            }
        },

        formatTime(ts) {
            if (!ts) return '';
            const d = new Date(ts);
            const now = new Date();
            const diff = Math.floor((now - d) / 1000);
            if (diff < 60) return `${diff}s ago`;
            if (diff < 3600) return `${Math.floor(diff/60)}m ago`;
            if (diff < 86400) return `${Math.floor(diff/3600)}h ago`;
            return d.toLocaleDateString();
        },
    };
}
</script>
</body>
</html>
