const LENS_PREFIX     = '{{ $lens_prefix }}';
const TELESCOPE_PATH  = '{{ $telescope_path }}';
const AI_AVAILABLE    = {{ $ai_available ? 'true' : 'false' }};
const ISSUES_ENABLED  = {{ $issues_enabled ? 'true' : 'false' }};
const LENS_USER       = @json($lens_user ?? '');

const TYPE_ROUTES = {
    request:        'requests',
    query:          'queries',
    exception:      'exceptions',
    job:            'jobs',
    log:            'logs',
    cache:          'cache',
    command:        'commands',
    gate:           'gates',
    model:          'models',
    notification:   'notifications',
    event:          'events',
    mail:           'mail',
    schedule:       'schedule',
    redis:          'redis',
    client_request: 'client-requests',
    view:           'views',
    dump:           'dumps',
    batch:          'batches',
};

const TYPE_COLORS = {
    request:        '#3b82f6',
    exception:      '#ef4444',
    query:          '#f59e0b',
    model:          '#22c55e',
    cache:          '#a855f7',
    log:            '#9ca3af',
    gate:           '#f97316',
    job:            '#14b8a6',
    event:          '#6366f1',
    command:        '#64748b',
    notification:   '#ec4899',
    schedule:       '#10b981',
    mail:           '#f97316',
    redis:          '#ef4444',
    client_request: '#0ea5e9',
    view:           '#16a34a',
    span:           '#8b5cf6',
};

// Timeline entries → the span each ran in (see _spanParents in detail methods).
const SPAN_PARENTS = new WeakMap();

// ─── Utility: format milliseconds ───────────────────────────────────────
function fmtMs(ms) {
    if (ms == null || ms === '') return '';
    const n = parseFloat(ms);
    if (isNaN(n)) return '';
    if (n === 0) return '< 1ms';
    return n < 1    ? `${(n * 1000).toFixed(0)}µs`
         : n < 1000 ? `${n % 1 === 0 ? n : n.toFixed(2)}ms`
         : `${(n / 1000).toFixed(2)}s`;
}
