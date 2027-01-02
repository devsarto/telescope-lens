package web

import (
	"context"
	"database/sql"
	"log/slog"
	"net"
	"net/http"
	"strconv"
	"sync/atomic"
	"time"

	"lensd/internal/alert"
	"lensd/internal/backup"
	"lensd/internal/client"
	"lensd/internal/deploy"
	"lensd/internal/explain"
	"lensd/internal/issue"
	"lensd/internal/metric"
	"lensd/internal/schedule"
	"lensd/internal/trace"
)

const (
	maxConnections = 200
	maxFailed      = 10  // logins in a minute for each client address
	maxPages       = 600 // in a minute for each session: pages loaded without a pause take the time that storing needs
	// queryTimeout is for all that one page reads, or a login writes.
	queryTimeout = 5 * time.Second
	// namesTimeout is for the numbers of a month: 30 MB, which a slow disk needs longer for. writeTimeout must be later.
	namesTimeout = 15 * time.Second
	// hintTimeout is for a help that a page can do without.
	hintTimeout = 500 * time.Millisecond
	// latestTime is for a filter that finds little, when messages are large or the disk is slow: storing waits for its
	// turn on the processor meanwhile.
	latestTime = 500 * time.Millisecond

	maxTests    = 5  // of connections in a minute for each session
	maxAllTests = 15 // and for all together: each waits for a service somewhere
	maxTasks    = 10 // in a minute for each session: somebody goes through a list of issues
	maxAllTasks = 20 // and for all together: this also bounds the memory for their answers
	// testTimeout is for the service. The queries around a test can take three times queryTimeout, and all of it has to
	// end before writeTimeout, which cuts the answer off.
	testTimeout  = 12 * time.Second
	writeTimeout = 30 * time.Second
)

type Settings struct {
	Address string // where to listen, such as 127.0.0.1:4880; empty turns this package off
	Inbox   string // shown to a new user
	AddUser string // the command that adds a user, for the log while there is none: it has paths of this server
	Alerts  alert.Settings
	Backups *backup.Backups // the one that runs: it knows what is being made

	Explainer *explain.Explainer // the one that runs: it asks what is begun here
}

type Web struct {
	settings Settings
	reader   *sql.DB
	writer   *sql.DB
	log      *slog.Logger
	issues   *issue.Issues
	traces   *trace.Trace
	metrics  *metric.Metrics
	alerts   *alert.Alerts
	deploys  *deploy.Deploys
	schedule *schedule.Schedule
	changes  *issue.Issues // writes; the five above only read
	setUp    *alert.Alerts // writes: connections

	failed      *client.PerMinute
	loaded      *client.PerMinute // pages, by session
	tests       *client.PerMinute // of connections, by session
	allTests    *client.PerMinute // with one name for all
	tasks       *client.PerMinute // that somebody wants to have made, by session
	allTasks    *client.PerMinute
	checking    chan struct{} // holds one: a password is being checked
	connections atomic.Int64

	namesTimeout, hintTimeout, latestTime, searchTime, idTime, testTimeout time.Duration
}

// New makes the dashboard. Pages are read through reader. writer is for users, sessions and what somebody changes.
func New(settings Settings, reader, writer *sql.DB, log *slog.Logger) *Web {
	changes := issue.New(writer, nil)
	changes.Merged = func(ctx context.Context, tx *sql.Tx, from, into int64) error {
		return metric.Merge(ctx, tx, metric.Issue, strconv.FormatInt(from, 10), strconv.FormatInt(into, 10))
	}
	return &Web{
		settings: settings, reader: reader, writer: writer, log: log,
		deploys: deploy.New(reader), schedule: schedule.New(reader), issues: issue.New(reader, nil), traces: trace.New(reader), metrics: metric.New(reader), changes: changes,
		alerts: alert.New(reader, log, settings.Alerts), setUp: alert.New(writer, log, settings.Alerts),
		failed:   client.NewPerMinute(maxFailed),
		loaded:   client.NewPerMinute(maxPages),
		tests:    client.NewPerMinute(maxTests),
		allTests: client.NewPerMinute(maxAllTests),
		tasks:    client.NewPerMinute(maxTasks),
		allTasks: client.NewPerMinute(maxAllTasks),
		checking: make(chan struct{}, 1),

		namesTimeout: namesTimeout, hintTimeout: hintTimeout, latestTime: latestTime, searchTime: searchTime, idTime: idTime, testTimeout: testTimeout,
	}
}

func (w *Web) routes() http.Handler {
	routes := http.NewServeMux()
	routes.HandleFunc("GET /assets/{file}", serveAsset)
	routes.HandleFunc("GET /login", w.showLogin)
	routes.HandleFunc("POST /login", w.login)
	routes.HandleFunc("POST /logout", w.logout)
	w.addApp(routes)
	routes.HandleFunc("GET /issues", w.page(w.listIssues))
	routes.HandleFunc("GET /issues/{id}", w.page(w.showIssue))
	routes.HandleFunc("POST /issues/{id}/resolve", w.change(w.resolveIssue))
	routes.HandleFunc("POST /issues/{id}/reopen", w.change(w.reopenIssue))
	w.addSections(routes)
	w.addConnections(routes)
	w.addBackup(routes)
	w.addExplain(routes)
	routes.HandleFunc("POST /issues/{id}/tasks/{connection}", w.forUser(w.makeTask))
	routes.HandleFunc("GET "+searchPath, w.forUser(w.search))
	routes.HandleFunc("GET "+searchPath+"/issues", w.page(w.searchIssues))
	routes.HandleFunc("/", w.page(func(*http.Request) (view, error) { return view{}, errNoPage }))
	protection := http.NewCrossOriginProtection()
	protection.SetDenyHandler(http.HandlerFunc(w.refuseForm))
	return withHeaders(protection.Handler(routes))
}

// withHeaders: the browser may load nothing but our own style sheet and pictures, and no other site may show a page
// of ours inside its own. With the policy "no-referrer" a browser would not say where our own forms come from, and
// without HTTPS they would then be refused as those of another site.
// withHeaders also limits what a request may bring. Every page that looks at its address with FormValue reads the body
// too, and Go writes a large form with files to the disk, without a limit and before anybody has logged in.
func withHeaders(next http.Handler) http.Handler {
	return http.HandlerFunc(func(rw http.ResponseWriter, r *http.Request) {
		h := rw.Header()
		h.Set("Content-Security-Policy", "default-src 'none'; style-src 'self'; script-src 'self'; font-src 'self'; img-src 'self'; "+
			"form-action 'self'; base-uri 'none'; frame-ancestors 'none'")
		h.Set("X-Content-Type-Options", "nosniff")
		h.Set("Referrer-Policy", "same-origin")
		h.Set("Cache-Control", "no-store")
		r.Body = http.MaxBytesReader(rw, r.Body, maxForm)
		next.ServeHTTP(rw, r)
	})
}

// Run answers requests until ctx is done. When it cannot, the program goes on without it: storing matters more.
func (w *Web) Run(ctx context.Context) {
	if w.settings.Address == "" {
		return
	}
	listener, err := net.Listen("tcp", w.settings.Address)
	if err != nil {
		w.log.Error("no dashboard", "error", err)
		return
	}
	w.log.Info("dashboard", "url", "http://"+listener.Addr().String())
	w.tellHowToAddUser(ctx)
	server := &http.Server{
		Handler:           w.routes(),
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       10 * time.Second,
		WriteTimeout:      writeTimeout,
		IdleTimeout:       time.Minute,
		MaxHeaderBytes:    16 << 10,
		ConnState:         w.limitConnections,
		ErrorLog:          slog.NewLogLogger(w.log.Handler(), slog.LevelError), // such as a handler that panics
	}
	context.AfterFunc(ctx, func() { server.Close() })
	if err := server.Serve(listener); err != nil && ctx.Err() == nil {
		w.log.Error("the dashboard stopped", "error", err)
	}
}

func (w *Web) tellHowToAddUser(ctx context.Context) {
	ctx, cancel := context.WithTimeout(ctx, queryTimeout)
	defer cancel()
	if some, err := hasUsers(ctx, w.reader); err == nil && !some {
		w.log.Info("nobody can log in to the dashboard yet", "add_a_user_with", w.settings.AddUser)
	}
}

// limitConnections leaves enough open files for storing, whoever connects here.
func (w *Web) limitConnections(c net.Conn, state http.ConnState) {
	switch state {
	case http.StateNew:
		if w.connections.Add(1) > maxConnections {
			c.Close()
		}
	case http.StateClosed, http.StateHijacked:
		w.connections.Add(-1)
	}
}

// limited gives the time limit for a page's queries. They go on when the browser leaves: ending one closes its
// connection to the database, and opening that again costs more than the query.
func limited(r *http.Request) (context.Context, context.CancelFunc) {
	return context.WithTimeout(context.WithoutCancel(r.Context()), queryTimeout)
}
