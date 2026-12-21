        // ─── Type-specific entry view ──────────────────────

        /**
         * Build an array of display sections for the Entry detail panel.
         * Each section: { type: 'kv'|'code'|'list'|'preview'|'stack'|'alert', title, ... }
         */
        entryView(entry) {
            if (!entry) return [];
            const c = entry.content || {};
            const sections = [];

            const kv = (title, rows) => {
                const items = rows.filter(r => r.val != null && r.val !== '' && r.val !== undefined);
                if (items.length) sections.push({ type: 'kv', title, items });
            };
            const code = (title, val) => {
                if (val == null) return;
                if (typeof val === 'object' && !Array.isArray(val) && !Object.keys(val).length) return;
                if (val === '' || val === '[]') return;
                sections.push({ type: 'code', title, val });
            };
            const list = (title, items) => {
                if (Array.isArray(items) && items.length) sections.push({ type: 'list', title, items });
            };
            const stack = (title, frames) => {
                if (frames && frames.length) sections.push({ type: 'stack', title, val: frames });
            };

            switch (entry.type) {
                case 'request':
                    kv('Request', [
                        { key: 'Method',     val: c.method },
                        { key: 'URI',        val: c.uri },
                        { key: 'Status',     val: c.response_status },
                        { key: 'Duration',   val: c.duration != null ? `${c.duration}ms` : null },
                        { key: 'Memory',     val: c.memory   != null ? `${c.memory}MB`   : null },
                        { key: 'Controller', val: c.controller_action },
                        { key: 'IP',         val: c.ip_address },
                        { key: 'Hostname',   val: c.hostname },
                    ]);
                    if (c.user?.id) kv('User', [
                        { key: 'ID',    val: c.user.id },
                        { key: 'Name',  val: c.user.name },
                        { key: 'Email', val: c.user.email },
                    ]);
                    list('Middleware', c.middleware);
                    code('Request Headers',  c.headers);
                    if (c.payload && c.payload !== '[]') code('Payload', c.payload);
                    if (c.session && Object.keys(c.session || {}).length) code('Session', c.session);
                    code('Response Headers', c.response_headers);
                    code('Response',         c.response);
                    break;

                case 'exception':
                    kv('Exception', [
                        { key: 'Class',       val: c.class },
                        { key: 'Message',     val: c.message },
                        { key: 'File',        val: c.file },
                        { key: 'Line',        val: c.line },
                        { key: 'Occurrences', val: c.occurrences },
                        { key: 'Hostname',    val: c.hostname },
                    ]);
                    if (c.user?.id) kv('User', [
                        { key: 'ID',    val: c.user.id },
                        { key: 'Name',  val: c.user.name },
                        { key: 'Email', val: c.user.email },
                    ]);
                    if (c.context && Object.keys(c.context || {}).length) code('Context', c.context);
                    if (c.line_preview && Object.keys(c.line_preview || {}).length)
                        sections.push({ type: 'preview', title: 'Line Preview', val: c.line_preview, highlight: c.line });
                    stack('Stack Trace', entry.stack);
                    break;

                case 'log': {
                    // Prominent level-colored message banner
                    sections.push({ type: 'alert', level: this.logLevelClass(c.level), levelLabel: (c.level || '').toUpperCase(), message: c.message });

                    kv('Log', [
                        { key: 'Level',    val: (c.level || '').toUpperCase() },
                        { key: 'Hostname', val: c.hostname },
                    ]);
                    if (c.user?.id) kv('User', [
                        { key: 'ID',    val: c.user.id },
                        { key: 'Name',  val: c.user.name },
                        { key: 'Email', val: c.user.email },
                    ]);

                    const ctx = c.context || {};
                    if (typeof ctx === 'object' && Object.keys(ctx).length) {
                        // User nested in context
                        if (ctx.user?.id && !c.user?.id) kv('User', [
                            { key: 'ID',    val: ctx.user.id },
                            { key: 'Name',  val: ctx.user.name },
                            { key: 'Email', val: ctx.user.email },
                        ]);

                        // Error details embedded in context (e.g. caught exception re-logged)
                        if (ctx.message || ctx.file) kv('Error Context', [
                            { key: 'Message', val: ctx.message },
                            { key: 'File',    val: ctx.file ? ctx.file.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/') : null },
                            { key: 'Line',    val: ctx.line },
                            { key: 'Code',    val: ctx.code },
                        ]);

                        // Raw string trace in context → parse into beautiful stack
                        if (typeof ctx.trace === 'string') {
                            const parsed = this.parseRawTrace(ctx.trace);
                            stack('Stack Trace', parsed);
                        }

                        // Other interesting context fields (exclude already-shown meta)
                        const skip = new Set(['user', 'trace', 'message', 'file', 'line', 'code', 'previous']);
                        const remaining = Object.fromEntries(Object.entries(ctx).filter(([k]) => !skip.has(k)));
                        if (Object.keys(remaining).length) code('Context', remaining);
                    } else if (typeof ctx === 'string' || (ctx && !Object.keys(ctx).length)) {
                        // Scalar context
                        code('Context', ctx);
                    }
                    break;
                }

                case 'query':
                    kv('Query', [
                        { key: 'Connection', val: c.connection || c.driver },
                        { key: 'Time',       val: c.time != null ? `${c.time}ms` : null },
                        { key: 'Slow',       val: c.slow ? 'Yes ⚠' : null },
                        { key: 'File',       val: entry.origin?.file },
                        { key: 'Line',       val: entry.origin?.line },
                    ]);
                    code('SQL', c.sql || c.query);
                    if (Array.isArray(c.bindings) && c.bindings.length) code('Bindings', c.bindings);
                    break;

                case 'job':
                    kv('Job', [
                        { key: 'Name',       val: c.name || c.displayName },
                        { key: 'Status',     val: c.status },
                        { key: 'Queue',      val: c.queue },
                        { key: 'Connection', val: c.connection },
                        { key: 'Attempt',    val: c.attempt },
                        { key: 'Tries',      val: c.tries },
                        { key: 'Timeout',    val: c.timeout },
                    ]);
                    // Telescope writes the failure as { message, trace, line, line_preview }.
                    if (c.exception) kv('Failure', [{ key: 'Error', val: c.exception.message ?? c.exception }]);
                    if (c.data) code('Data', c.data);
                    break;

                case 'event':
                    kv('Event', [{ key: 'Name', val: c.name }]);
                    if ((c.payload ?? c.data) != null) code('Payload', c.payload ?? c.data);
                    if (c.listeners?.length)   code('Listeners', c.listeners.map(l => l?.name ? `${l.name}${l.queued ? ' (queued)' : ''}` : l));
                    break;

                case 'cache':
                    kv('Cache', [
                        { key: 'Type',       val: c.type },
                        { key: 'Key',        val: c.key },
                        { key: 'Expiration', val: c.expiration },
                    ]);
                    if (c.value != null) code('Value', c.value);
                    break;

                case 'gate':
                    kv('Gate', [
                        { key: 'Ability',   val: c.ability },
                        { key: 'Result',    val: c.result },
                        { key: 'Arguments', val: c.arguments ? JSON.stringify(c.arguments) : null },
                    ]);
                    if (c.user?.id) kv('User', [
                        { key: 'ID',   val: c.user.id },
                        { key: 'Name', val: c.user.name },
                    ]);
                    break;

                case 'model':
                    kv('Model', [
                        { key: 'Model',  val: c.model },
                        { key: 'Action', val: c.action },
                    ]);
                    if (c.changes    && Object.keys(c.changes    || {}).length) code('Changes',    c.changes);
                    if (c.properties && Object.keys(c.properties || {}).length) code('Properties', c.properties);
                    break;

                case 'notification':
                    kv('Notification', [
                        { key: 'Class',      val: c.notification },
                        { key: 'Notifiable', val: c.notifiable },
                        { key: 'Channel',    val: c.channel },
                        { key: 'Queued',     val: c.queued != null ? (c.queued ? 'Yes' : 'No') : null },
                    ]);
                    break;

                case 'mail':
                    kv('Mail', [
                        { key: 'Subject', val: c.subject },
                        { key: 'Mailer',  val: c.mailer },
                        { key: 'From',    val: this.mailAddresses(c.from, true).join(', ') || null },
                        { key: 'To',      val: this.mailAddresses(c.to, true).join(', ') || null },
                        { key: 'Cc',      val: this.mailAddresses(c.cc, true).join(', ') || null },
                        { key: 'Bcc',     val: this.mailAddresses(c.bcc, true).join(', ') || null },
                        { key: 'Queued',  val: c.queued != null ? (c.queued ? 'Yes' : 'No') : null },
                    ]);
                    if (c.html) code('Preview (HTML)', c.html);
                    break;

                case 'redis':
                    code('Command', [c.command, ...(Array.isArray(c.parameters) ? c.parameters : [])].join(' '));
                    break;

                case 'client_request':
                    kv('HTTP Client', [
                        { key: 'Method',   val: c.method },
                        { key: 'URI',      val: c.uri },
                        { key: 'Status',   val: c.response_status },
                        { key: 'Duration', val: c.duration != null ? `${c.duration}ms` : null },
                    ]);
                    code('Request Headers',  c.request_headers || c.headers);
                    if (c.payload) code('Request Body', c.payload);
                    code('Response Headers', c.response_headers);
                    code('Response',         c.response);
                    break;

                case 'command':
                    kv('Artisan Command', [
                        { key: 'Command',   val: c.command },
                        { key: 'Exit Code', val: c.exit_code },
                    ]);
                    if (c.arguments && Object.keys(c.arguments || {}).length) code('Arguments', c.arguments);
                    if (c.options   && Object.keys(c.options   || {}).length) code('Options',   c.options);
                    if (c.output) code('Output', c.output);
                    break;

                case 'span':
                    kv('Span', [
                        { key: 'Name',      val: c.name },
                        { key: 'Duration',  val: c.duration != null ? fmtMs(c.duration) : null },
                        { key: 'Status',    val: c.status === 'error' ? 'Failed' : 'OK' },
                        { key: 'Exception', val: c.exception },
                        { key: 'Inside',    val: Array.isArray(c.children) ? `${c.children.length} entries` : null },
                    ]);
                    if (c.attributes && Object.keys(c.attributes).length) code('Attributes', c.attributes);
                    break;

                case 'schedule':
                    kv('Scheduled Task', [
                        { key: 'Command',     val: c.command },
                        { key: 'Expression',  val: c.expression },
                        { key: 'Description', val: c.description },
                        { key: 'Timezone',    val: c.timezone },
                    ]);
                    if (c.output) code('Output', c.output);
                    break;

                case 'view':
                    kv('View', [
                        { key: 'Name',   val: c.name },
                        { key: 'Path',   val: c.path },
                        { key: 'Locale', val: c.locale },
                    ]);
                    if (c.data && Object.keys(c.data || {}).length) code('Data', c.data);
                    break;

                default:
                    code('Content', c);
            }
            return sections;
        },

        /**
         * Copy a value to the clipboard with non-destructive button feedback.
         * Stores the original innerHTML on the element so the icon survives
         * the temporary "Copied" swap (the previous version overwrote
         * textContent and erased the SVG permanently).
         */
        async copyToClipboard(btn, val) {
            const text = typeof val === 'string' ? val : JSON.stringify(val, null, 2);
            try {
                await navigator.clipboard.writeText(text);
            } catch (_) { return; }
            if (btn._tsCopyTimer) {
                clearTimeout(btn._tsCopyTimer);
            } else {
                btn._tsOrigHtml = btn.innerHTML;
            }
            btn.classList.add('copied');
            btn.innerHTML = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg><span>Copied</span>';
            btn._tsCopyTimer = setTimeout(() => {
                btn.classList.remove('copied');
                btn.innerHTML = btn._tsOrigHtml;
                btn._tsCopyTimer = null;
            }, 1400);
        },
