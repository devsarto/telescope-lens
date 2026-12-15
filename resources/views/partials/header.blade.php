    <header class="ts-app-header">
        <div class="ts-app-header-inner">
            <a href="{{ $telescope_path }}" class="ts-brand">
                <span class="ts-brand-mark" aria-hidden="true">
                    <svg width="18" height="18" viewBox="0 0 20 20" fill="currentColor">
                        <path d="M10 12.5a2.5 2.5 0 100-5 2.5 2.5 0 000 5z"/>
                        <path fill-rule="evenodd" d="M.664 10.59a1.651 1.651 0 010-1.186A10.004 10.004 0 0110 3c4.257 0 7.893 2.66 9.336 6.41.147.381.146.804 0 1.186A10.004 10.004 0 0110 17c-4.257 0-7.893-2.66-9.336-6.41zM14 10a4 4 0 11-8 0 4 4 0 018 0z" clip-rule="evenodd"/>
                    </svg>
                </span>
                <span class="ts-brand-copy">
                    <span class="ts-brand-title">
                        Telescope Lens
                        <span class="ts-version-pill">v{{ $lens_version }}</span>
                    </span>
                    <span class="ts-brand-subtitle">Issues, alerts, search and tracing on top of Telescope</span>
                </span>
            </a>

            <nav class="ts-view-switch" aria-label="View" x-show="issuesEnabled" x-cloak>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'explore' }" @click="setView('explore')">Explore</button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'issues' }" @click="setView('issues')">
                    Issues
                    <span class="ts-view-count" :class="{ zero: !issueCounts.unresolved }" x-text="compactNumber(issueCounts.unresolved || 0)"
                        :title="`${issueCounts.unresolved || 0} unresolved`"></span>
                </button>
                <button type="button" class="ts-view-btn" :class="{ active: view === 'performance' }" @click="setView('performance')">Performance</button>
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
                <a href="{{ $telescope_path }}" class="ts-back-link">Back to Telescope</a>
            </div>
        </div>
    </header>
