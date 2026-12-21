        {{-- ─── Releases: what each release brought, and what came back in it ─────── --}}
        <section class="ts-view ts-pg" x-show="view === 'releases'" x-cloak>
            @include('telescope-lens::partials.page-head', ['page' => 'releases', 'title' => 'Releases', 'periods' => [],
                'sub' => 'Each release your application reported: the issues first seen in it, and those that came back in it.'])

            <div class="ts-pg-body">
                @include('telescope-lens::partials.page-state', ['page' => 'releases'])

                <template x-if="pages.releases.data">
                    <div style="display: contents">
                        <div class="ts-pg-note" x-show="!pages.releases.data.releases.length">
                            No release reported yet. Lens reads it from <code>TELESCOPE_LENS_RELEASE</code>, or from the git commit it runs on;
                            <code>php artisan telescope-lens:release</code> in your deploy script marks when one was deployed.
                        </div>

                        <div class="ts-perf-table-wrap" x-show="pages.releases.data.releases.length" :class="{ 'ts-stale': pages.releases.status === 'refreshing' }">
                            <table class="ts-perf-table ts-pg-table">
                                <thead>
                                    <tr>
                                        <th class="left" scope="col">Release</th>
                                        <th class="left ts-col-wide" scope="col">Environment</th>
                                        <th class="left" scope="col">Deployed</th>
                                        <th class="left ts-col-wide" scope="col">Last seen</th>
                                        <th scope="col" title="Issues first seen in this release">New issues</th>
                                        <th scope="col" title="Unresolved issues whose latest event came from this release">Still open here</th>
                                    </tr>
                                </thead>
                                <template x-for="r in pages.releases.data.releases" :key="releaseKey(r)">
                                    <tbody :class="{ open: releaseOpen === releaseKey(r) }">
                                        <tr class="ts-perf-row" @click="toggleRelease(r)">
                                            <td class="left">
                                                <button type="button" class="ts-pg-rowbtn" data-nav-row :aria-expanded="releaseOpen === releaseKey(r)" @click.stop="toggleRelease(r)">
                                                    <svg class="ts-pg-chev" width="10" height="10" viewBox="0 0 10 10" aria-hidden="true"><path d="M3.5 2l3 3-3 3" stroke="currentColor" stroke-width="1.5" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                                    <span class="ts-pg-name" x-text="r.version"></span>
                                                </button>
                                                <span class="ts-pg-meta" x-show="r.app" x-text="r.app"></span>
                                            </td>
                                            <td class="left ts-col-wide" x-text="r.environment"></td>
                                            <td class="left" :title="r.deployed_at ? fullTime(r.deployed_at) : 'Not marked as deployed: first seen ' + relativeTime(r.first_seen_at)"
                                                x-text="r.deployed_at ? relativeTime(r.deployed_at) : `first seen ${relativeTime(r.first_seen_at)}`"></td>
                                            <td class="left ts-col-wide" x-text="relativeTime(r.last_seen_at)"></td>
                                            <td :class="{ 'ts-perf-bad': r.new_issues > 0 }" x-text="r.new_issues"></td>
                                            <td x-text="r.open_issues"></td>
                                        </tr>
                                        <template x-if="releaseOpen === releaseKey(r)">
                                            <tr class="ts-pg-detail">
                                                <td colspan="6">
                                                    <p class="ts-pg-empty" x-show="releaseIssues.loading">Loading…</p>
                                                    <div class="ts-pg-note error" role="alert" x-show="releaseIssues.error">
                                                        <span x-text="`Couldn't load this release's issues (${releaseIssues.error}).`"></span>
                                                        <button type="button" @click="releaseOpen = null; toggleRelease(r)">Try again</button>
                                                    </div>
                                                    <template x-for="part in [['new', 'First seen in this release'], ['regressed', 'Came back in this release']]" :key="part[0]">
                                                        <div x-show="!releaseIssues.loading && !releaseIssues.error" style="margin-bottom: 12px">
                                                            <div class="ts-pg-detail-head"><strong x-text="part[1]"></strong><span x-text="releaseIssues[part[0]].length"></span></div>
                                                            <p class="ts-pg-empty" x-show="!releaseIssues[part[0]].length" x-text="part[0] === 'new' ? 'No issue started in this release.' : 'No resolved issue came back in this release.'"></p>
                                                            <div class="ts-perf-table-wrap" x-show="releaseIssues[part[0]].length">
                                                                {{-- Fixed columns: the two lists line up --}}
                                                                <table class="ts-perf-table" style="table-layout: fixed">
                                                                    <colgroup><col><col style="width: 110px"><col class="ts-col-wide" style="width: 110px"><col class="ts-col-wide" style="width: 140px"></colgroup>
                                                                    <tbody>
                                                                        <template x-for="i in releaseIssues[part[0]]" :key="i.id">
                                                                            <tr class="ts-perf-row" tabindex="0" data-nav-row @click="openIssue(i.id)" @keydown.enter="openIssue(i.id)" title="Open the issue">
                                                                                <td class="left" style="white-space: normal">
                                                                                    <span class="ts-pg-name" x-text="i.short_class"></span>
                                                                                    <span class="ts-pg-err" x-text="i.message"></span>
                                                                                    <span class="ts-pg-cellsub" x-text="[i.culprit, i.status !== 'unresolved' ? i.status : ''].filter(Boolean).join(' · ')"></span>
                                                                                </td>
                                                                                <td x-text="plural(i.occurrences, 'event')"></td>
                                                                                <td class="ts-col-wide" x-text="plural(i.users, 'user')"></td>
                                                                                <td class="ts-col-wide" x-text="part[0] === 'new' ? `first ${relativeTime(i.first_seen_at)}` : `back ${relativeTime(i.regressed_at)}`"></td>
                                                                            </tr>
                                                                        </template>
                                                                    </tbody>
                                                                </table>
                                                            </div>
                                                        </div>
                                                    </template>
                                                </td>
                                            </tr>
                                        </template>
                                    </tbody>
                                </template>
                            </table>
                        </div>
                    </div>
                </template>
            </div>
        </section>
