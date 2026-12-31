        // ─── Helpers ───────────────────────────────────────
        // A mail entry's addresses: Telescope writes each field as { address: name }; older
        // shapes listed { address, name } or plain addresses. withNames gives "Name <address>".
        mailAddresses(field, withNames = false) {
            if (!field) return [];
            if (typeof field === 'string') return [field];
            const pairs = Array.isArray(field)
                ? field.map(f => typeof f === 'string' ? [f, null] : [f.address, f.name])
                : Object.entries(field);
            return pairs.filter(([a]) => a).map(([a, n]) => withNames && n ? `${n} <${a}>` : a);
        },

        // A job with several attempts has a row per run, all with the job's uuid.
        rowKey(entry) {
            return entry.run_batch_id ? `${entry.uuid}@${entry.run_batch_id}` : entry.uuid;
        },

        entryTitle(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'request':        return `${c.method || '?'} ${c.uri || c.path || ''}`;
                case 'exception':      return c.class || c.exception || 'Exception';
                case 'query':          return (c.sql || '').substring(0, 120);
                case 'job':            return c.name || c.job || 'Job';
                case 'log':            return (c.message || '').substring(0, 120);
                case 'cache':          return `${(c.type || 'cache').toUpperCase()} ${c.key || ''}`;
                case 'command':        return c.command || 'Artisan command';
                case 'schedule':       return c.command || 'Scheduled task';
                case 'gate':           return `${c.result ? c.result.toUpperCase() : '?'}: ${c.ability || ''}`;
                case 'model':          return `${c.model || c.table || 'Model'} ${c.action || ''}`;
                case 'notification':   return c.notification || c.class || 'Notification';
                case 'event':          return c.name || c.event || 'Event';
                case 'mail':           return c.subject || c.mailable || 'Mail';
                case 'redis':          return c.command || 'Redis';
                case 'client_request': return `${c.method || '?'} ${c.uri || c.url || ''}`;
                case 'view':           return c.name || c.view || 'View';
                case 'span':           return c.name || 'Span';
                default:               return entry.type;
            }
        },

        entrySub(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'request':
                    return [
                        c.response_status,
                        c.duration != null ? fmtMs(c.duration) : null,
                        c.controller_action || null,
                    ].filter(Boolean).join(' · ');
                case 'exception':
                    return (c.message || '').substring(0, 100);
                case 'query':
                    return [
                        c.connection || null,
                        c.time != null ? fmtMs(c.time) : null,
                        c.slow ? '⚠ SLOW' : null,
                    ].filter(Boolean).join(' · ');
                case 'job':
                    return [c.status || null, c.queue || null, c.connection || null].filter(Boolean).join(' · ');
                case 'log': {
                    const cf = c.context?.file;
                    if (cf) {
                        const short = cf.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
                        return short + (c.context?.line ? `:${c.context.line}` : '');
                    }
                    return '';
                }
                case 'cache':
                    return [c.type ? c.type.toUpperCase() : null, c.key ? `"${String(c.key).substring(0,40)}"` : null].filter(Boolean).join(' ');
                case 'command':
                    return c.exit_code != null ? `exit: ${c.exit_code}` : '';
                case 'schedule':
                    return c.expression || '';
                case 'model':
                    return [c.action || null, (c.model || '').split('\\').pop() || null].filter(Boolean).join(' on ');
                case 'event':
                    return (c.name || '').split('\\').pop() || '';
                case 'gate':
                    return [c.result ? c.result.toUpperCase() : null, c.ability || null].filter(Boolean).join(': ');
                case 'redis':
                    return c.time != null ? fmtMs(c.time) : '';
                case 'client_request':
                    return [c.response_status || null, c.duration != null ? fmtMs(c.duration) : null].filter(Boolean).join(' · ');
                case 'mail':
                    return this.mailAddresses(c.to).join(', ').substring(0, 60);
                case 'notification':
                    return c.channel || '';
                case 'view':
                    return c.name || '';
                case 'span':
                    return this.spanSub(c);
                default:
                    return '';
            }
        },

        /** "420ms · failed: StripeException" — what ran inside is on the timeline toggle. */
        spanSub(c) {
            return [
                c.duration != null ? fmtMs(c.duration) : null,
                c.status === 'error' ? `failed: ${String(c.exception || 'error').split('\\').pop()}` : null,
            ].filter(Boolean).join(' · ');
        },

        // ─── Batch card helpers ────────────────────────────────
        /** A job row's outcome: of the attempt it stands for, or of the job. Null when not a job. */
        jobOutcome(entry) {
            if (entry.type !== 'job') return null;
            const c = entry.content || {};
            // An attempt past the 10th is kept only while it is the latest (JobContent::LAST_ATTEMPT).
            const last    = c.lens_attempt_last?.attempt === entry.run_attempt ? c.lens_attempt_last : null;
            const outcome = (entry.run_attempt ? (c[`lens_attempt_${entry.run_attempt}`] || last)?.outcome : null) || c.status;
            return outcome ? { key: outcome === 'pending' ? 'queued' : outcome, label: this.jobOutcomeLabel(outcome) } : null;
        },

        batchCardSub(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'request':
                    return [
                        c.duration != null ? fmtMs(c.duration) : null,
                        c.controller_action || null,
                        c.ip_address || null,
                    ].filter(Boolean).join(' · ');
                case 'exception':
                    return (c.message || '').substring(0, 80);
                case 'job': {
                    // How the attempt ended is its pill (jobOutcome); here, where it ran and which try it was.
                    const attempt = entry.run_attempt ?? c.attempt;
                    return [
                        c.connection === 'sync' ? 'sync' : [c.connection, c.queue || 'default'].filter(Boolean).join(' · '),
                        attempt != null ? `attempt ${attempt}${c.tries ? ` of ${c.tries}` : ''}` : null,
                    ].filter(Boolean).join(' · ');
                }
                case 'command':
                    return c.exit_code != null ? `exit: ${c.exit_code}` : '';
                case 'log': {
                    const cf = c.context?.file;
                    if (cf) {
                        const short = cf.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
                        return short + (c.context?.line ? `:${c.context.line}` : '');
                    }
                    return (c.level || '').toUpperCase();
                }
                case 'schedule':
                    return [c.expression || null, c.description || null].filter(Boolean).join(' — ');
                default:
                    return this.entrySub(entry);
            }
        },

        // ─── Right-side meta on each row (timing, status) ──────
        accRowMeta(entry) {
            const c = entry.content || {};
            switch (entry.type) {
                case 'query':
                    return c.time != null
                        ? (c.slow ? '⚠ ' : '') + fmtMs(c.time)
                        : '';
                case 'request':
                    return [
                        c.response_status || null,
                        c.duration != null ? fmtMs(c.duration) : null,
                    ].filter(Boolean).join(' ');
                case 'client_request':
                    return [
                        c.response_status || null,
                        c.duration != null ? fmtMs(c.duration) : null,
                    ].filter(Boolean).join(' ');
                case 'redis':
                    return c.time != null ? fmtMs(c.time) : '';
                case 'job':
                    return c.status || '';
                case 'gate':
                    return c.result ? c.result.toUpperCase() : '';
                case 'cache':
                    return c.type ? c.type.toUpperCase() : '';
                case 'model':
                    return c.action || '';
                case 'log':
                    return c.level ? c.level.toUpperCase() : '';
                case 'exception':
                    return c.line ? `line ${c.line}` : '';
                case 'span':
                    return [c.status === 'error' ? 'FAILED' : null, c.duration != null ? fmtMs(c.duration) : null].filter(Boolean).join(' ');
                default:
                    return '';
            }
        },

        sortedBatchStats(stats, ownType = null) {
            const HIDDEN = new Set(['gate', 'model', 'cache', 'redis', 'view', 'dump']);
            return Object.entries(stats)
                .filter(([type]) => !HIDDEN.has(type) && type !== ownType)
                .sort(([, a], [, b]) => b - a);
        },

        chipLabel(type, count) {
            return `${type} ×${count}`;
        },

        treeRowSummary(row) {
            return this.entryTitle(row);
        },

        treeRowMeta(row) {
            const c = row.content || {};
            if (row.type === 'query') return c.time ? `${c.time}ms` : '';
            if (row.type === 'request') return c.response_status || '';
            if (row.type === 'gate') return c.result || '';
            if (row.type === 'cache') return c.type || '';
            return row.sequence ? `#${row.sequence}` : '';
        },

        originLabel(origin) {
            if (!origin) return '';
            const file = (origin.file || '').replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
            const fileLine = origin.line ? `${file}:${origin.line}` : file;

            // Prefer Class@method for max debuggability when the backtrace gave us them.
            if (origin.class && origin.function) {
                const shortClass = String(origin.class).split('\\').pop();
                return `${shortClass}@${origin.function} · ${fileLine}`;
            }
            if (origin.function) {
                return `${origin.function}() · ${fileLine}`;
            }

            // Fallback: derive a class-ish name from the filename for readability.
            const m = file.match(/([A-Za-z0-9_]+)\.php$/);
            if (m) return `${m[1]} · ${fileLine}`;

            return fileLine;
        },

        /**
         * Split origin metadata into granular parts for color-coded rendering:
         *   classname  = "OrderController"   — indigo
         *   method     = "store"             — sky/cyan
         *   line       = "42"               — amber
         *   file       = "app/.../X.php"    — muted secondary
         * Also returns legacy `primary` for use in title attributes.
         */
        originParts(origin) {
            if (!origin) return { classname: '', method: '', line: '', file: '', primary: '' };
            const file = (origin.file || '').replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
            const line = origin.line ? String(origin.line) : '';
            const classname = origin.class ? String(origin.class).split('\\').pop() : '';
            const method = origin.function || '';
            // Derive classname from filename as fallback when no class info
            let derived = classname;
            if (!classname && !method) {
                const m = file.match(/([A-Za-z0-9_]+)\.php$/);
                if (m) derived = m[1];
            }
            // Legacy primary string for title/tooltip
            let primary = '';
            if (classname && method) primary = `${classname}@${method}`;
            else if (method) primary = `${method}()`;
            else primary = derived;
            return { classname: classname || derived, method, line, file, primary };
        },

        /** Trim absolute path to show from app/ or vendor/ */
        shortPath(filePath) {
            if (!filePath) return '';
            return filePath.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/');
        },

        /** Human-readable milliseconds */
        formatDuration(ms) {
            return fmtMs(ms);
        },

        /** The entry in Telescope's own dashboard; null for types it has no page for (spans). */
        telescopeDetailUrl(entry) {
            const route = TYPE_ROUTES[entry.type];
            return route ? `${TELESCOPE_PATH}/${route}/${entry.uuid}` : null;
        },

        typeColor(type) {
            return TYPE_COLORS[type] || '#9ca3af';
        },

        /** Inline style for type badges and chips — unified with timeline colors. */
        typeBadgeStyle(type) {
            const c = this.typeColor(type);
            return `background:${c}22;color:${c};border:1px solid ${c}44`;
        },

        statusClass(status) {
            if (!status) return '';
            const s = parseInt(status);
            if (s < 300) return 'ts-status-2xx';
            if (s < 400) return 'ts-status-3xx';
            if (s < 500) return 'ts-status-4xx';
            return 'ts-status-5xx';
        },

        relativeTime(ts) {
            if (!ts) return '';
            const d = new Date(ts);
            const diff = (Date.now() - d.getTime()) / 1000;
            if (diff < 60)    return `${Math.floor(diff)}s ago`;
            if (diff < 3600)  return `${Math.floor(diff / 60)}m ago`;
            if (diff < 86400) return `${Math.floor(diff / 3600)}h ago`;
            return d.toLocaleDateString();
        },

        // ─── Stack trace helpers ───────────────────────────

        /** Last segment of a fully-qualified class name. */
        shortClassName(fqcn) {
            if (!fqcn) return '';
            return fqcn.split('\\').pop();
        },

        /** Everything before the last backslash. */
        namespaceOf(fqcn) {
            if (!fqcn) return '';
            const parts = fqcn.split('\\');
            return parts.length > 1 ? parts.slice(0, -1).join('\\') : '';
        },

        /** Extract vendor/package from an absolute file path. */
        vendorPackage(filePath) {
            if (!filePath) return 'vendor';
            const m = (filePath || '').match(/vendor\/([^/]+\/[^/]+)/);
            return m ? m[1] : 'vendor';
        },

        /**
         * Parse a raw PHP string trace (format: "#N /abs/path(line): Class->method()")
         * into the same frame shape used by parsed Telescope stacks.
         * Skips pure Illuminate/Symfony frames; marks app code by /app/ not in /vendor/.
         */
        parseRawTrace(traceStr) {
            if (!traceStr || typeof traceStr !== 'string') return [];
            const frames = [];
            for (const line of traceStr.split('\n')) {
                const m = line.match(/^#\d+\s+(.+?)\((\d+)\):\s+(.+)$/);
                if (!m) continue;
                const file    = m[1];
                const lineNum = parseInt(m[2]);
                const call    = m[3]; // "Class->method()" or "Class::method()"

                // Skip pure framework internals to reduce noise
                if (file.includes('/Illuminate/Pipeline/') || file.includes('/Symfony/')) continue;

                let cls = null, fn = null;
                const arrow  = call.match(/^(.+)->([^(]+)/);
                const static_ = call.match(/^(.+)::([^(]+)/);
                if (arrow)   { cls = arrow[1];   fn = arrow[2]; }
                else if (static_) { cls = static_[1]; fn = static_[2]; }

                const isApp = file.includes('/app/') && !file.includes('/vendor/');
                frames.push({
                    file:        file.replace(/.*\/app\//, 'app/').replace(/.*\/vendor\//, 'vendor/'),
                    line:        lineNum,
                    function:    fn,
                    class:       cls,
                    is_app_code: isApp,
                });
            }
            return frames.slice(0, 25);
        },

        /** CSS class suffix for a log level. */
        logLevelClass(level) {
            const l = (level || '').toLowerCase();
            if (l === 'alert') return 'alert-lvl';
            return l || 'info';
        },
