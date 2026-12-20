    <header class="ts-app-header">
        <div class="ts-app-header-inner">
            <a href="{{ request()->url() }}" class="ts-brand">
                <span class="ts-brand-mark" aria-hidden="true">
                    <svg width="20" height="20" viewBox="0 0 20 20" fill="none">
                        <circle cx="10" cy="10" r="7.25" stroke="currentColor" stroke-width="1.6"/>
                        <circle cx="10" cy="10" r="3.2" fill="currentColor"/>
                        <path d="M5.9 6.1A5.9 5.9 0 0 1 9.4 4.2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" opacity=".55"/>
                    </svg>
                </span>
                <span class="ts-brand-copy">
                    <span class="ts-brand-title">
                        Telescope Lens
                        <span class="ts-version-pill">v{{ $lens_version }}</span>
                    </span>
                    <span class="ts-brand-subtitle">Errors, performance, search and tracing for your Laravel app</span>
                </span>
            </a>

            <nav class="ts-view-switch" aria-label="Pages" x-show="issuesEnabled" x-cloak>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'overview' }" :aria-current="view === 'overview' ? 'page' : null" @click="setView('overview')">Overview</button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'issues' }" :aria-current="view === 'issues' ? 'page' : null" @click="setView('issues')">
                    Issues
                    <span class="ts-view-count" :class="{ zero: !issueCounts.unresolved }" x-text="compactNumber(issueCounts.unresolved || 0)"
                        :title="`${issueCounts.unresolved || 0} unresolved`"></span>
                </button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'explore' }" :aria-current="view === 'explore' ? 'page' : null" @click="setView('explore')">Explore</button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'releases' }" :aria-current="view === 'releases' ? 'page' : null" @click="setView('releases')">Releases</button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'performance' }" :aria-current="view === 'performance' ? 'page' : null" @click="setView('performance')">Performance</button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'jobs' }" :aria-current="view === 'jobs' ? 'page' : null" @click="setView('jobs')">
                    Jobs
                    <span class="ts-view-count" x-show="badges.jobs" x-text="badges.jobs" :title="`${badges.jobs} job classes failed in the last 24 hours`"></span>
                </button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'http' }" :aria-current="view === 'http' ? 'page' : null" @click="setView('http')">HTTP</button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'queries' }" :aria-current="view === 'queries' ? 'page' : null" @click="setView('queries')">Queries</button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'alerts' }" :aria-current="view === 'alerts' ? 'page' : null" @click="setView('alerts')">
                    Alerts
                    <span class="ts-view-count" x-show="badges.alerts" x-text="badges.alerts" :title="`${badges.alerts} alerts did not get through in the last 24 hours`"></span>
                </button>
            </nav>

            <div class="ts-header-actions">
                <button class="ts-theme-toggle" @click="toggleDark()" type="button">
                    <template x-if="darkMode">
                        <svg width="13" height="13" fill="currentColor" viewBox="0 0 20 20"><path d="M10 2a1 1 0 011 1v1a1 1 0 11-2 0V3a1 1 0 011-1zm4.243 2.757a1 1 0 010 1.414l-.707.707a1 1 0 11-1.414-1.414l.707-.707a1 1 0 011.414 0zM18 9a1 1 0 110 2h-1a1 1 0 110-2h1zm-2.757 5.243a1 1 0 010-1.414l.707-.707a1 1 0 111.414 1.414l-.707.707a1 1 0 01-1.414 0zM10 17a1 1 0 01-1-1v-1a1 1 0 112 0v1a1 1 0 01-1 1zm-4.243-2.757a1 1 0 010-1.414l-.707-.707a1 1 0 011.414-1.414l.707.707a1 1 0 010 1.414zM3 11a1 1 0 110-2H2a1 1 0 110 2h1zm2.757-5.243a1 1 0 010 1.414l-.707.707A1 1 0 113.636 6.464l.707-.707a1 1 0 011.414 0zM10 7a3 3 0 100 6 3 3 0 000-6z"/></svg>
                    </template>
                    <template x-if="!darkMode">
                        <svg width="13" height="13" fill="currentColor" viewBox="0 0 20 20"><path d="M17.293 13.293A8 8 0 016.707 2.707a8.001 8.001 0 1010.586 10.586z"/></svg>
                    </template>
                    <span x-text="darkMode ? 'Light' : 'Dark'"></span>
                </button>
            </div>
        </div>
    </header>
