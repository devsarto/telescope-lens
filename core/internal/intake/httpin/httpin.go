package httpin

import (
	"context"
	"database/sql"
	"errors"
	"io"
	"log/slog"
	"net"
	"net/http"
	"sync"
	"sync/atomic"
	"time"

	"lensd/internal/client"
	"lensd/internal/event"
	"lensd/internal/intake"
)

// Format is what one kind of SDK sends.
type Format struct {
	Path string                     // a pattern of http.ServeMux, without a method
	Key  func(*http.Request) string // the public key in a request
	// KeyHeader is a header the key can be in. A browser asks before it sends one.
	KeyHeader string
	// Read returns the message in a body, or nil when it has none that Lens uses, and how many things it
	// passed over.
	Read func(body io.Reader, now time.Time) (e *event.Event, skipped int, err error)
	// WhenSkipped is a header, name and value, for the answer when something was passed over.
	WhenSkipped [2]string
}

const (
	maxConnections = 1000
	maxBody        = 2 << 20 // as it is sent
	maxUnpacked    = 4 << 20

	storeTimeout = 10 * time.Second
	stopTimeout  = 5 * time.Second
	rememberFor  = 24 * time.Hour
)

type HTTP struct {
	settings Settings
	format   Format
	db       *sql.DB
	log      *slog.Logger
	counts   counter

	requests      *client.PerMinute // by address
	errors        *client.PerMinute // by key
	addressErrors *client.PerMinute // by address
	room          room
	connections   atomic.Int64
	listening     atomic.Int64 // 0 or 1
	sawClients    atomic.Bool  // a request said which client it is from
	hint          sync.Once    // about sawClients

	// How long things take, shorter in tests.
	readTimeout time.Duration
	retryFor    time.Duration // storing a message that failed
	listenEvery time.Duration // trying a port that is taken
	saveEvery   time.Duration // the counts
	forgetEvery time.Duration // old ids
}

// New makes a listener for one format. store is only read; everything is written through the Sink.
func New(settings Settings, format Format, store *sql.DB, log *slog.Logger) *HTTP {
	return &HTTP{
		settings: settings, format: format, db: store, log: log,
		counts:        counter{waiting: map[string]int{}},
		requests:      client.NewPerMinute(settings.AddressLimit),
		errors:        client.NewPerMinute(settings.KeyLimit),
		addressErrors: client.NewPerMinute(max(1, settings.KeyLimit/10)),
		room:          room{by: map[string]int{}, wait: 5 * time.Second},
		readTimeout:   10 * time.Second,
		retryFor:      5 * time.Second,
		listenEvery:   10 * time.Second,
		saveEvery:     10 * time.Second,
		forgetEvery:   time.Hour,
	}
}

// Run answers requests until ctx is done, and then finishes those it has begun. Without an address it does
// nothing.
func (h *HTTP) Run(ctx context.Context, out intake.Sink) error {
	if h.settings.Address == "" {
		return nil
	}
	var tidying sync.WaitGroup
	tidying.Go(func() { h.tidy(ctx, out) })
	for ctx.Err() == nil {
		if err := h.serve(ctx, out); err != nil {
			h.log.Error("messages over HTTP are off, trying again", "error", err)
			sleep(ctx, h.listenEvery)
		}
	}
	tidying.Wait()
	h.save(context.WithoutCancel(ctx), out)
	return nil
}

// serve returns nil only when ctx is done and every request was finished or given up.
func (h *HTTP) serve(ctx context.Context, out intake.Sink) error {
	listener, err := net.Listen("tcp", h.settings.Address)
	if err != nil {
		return err
	}
	h.listening.Store(1)
	defer h.listening.Store(0)
	h.log.Info("listening for messages over HTTP", "address", listener.Addr().String())

	server := &http.Server{
		Handler:           h.routes(out),
		ReadHeaderTimeout: h.readTimeout / 2,
		ReadTimeout:       h.readTimeout,
		WriteTimeout:      h.readTimeout + h.room.wait + h.retryFor + storeTimeout,
		IdleTimeout:       time.Minute,
		MaxHeaderBytes:    16 << 10,
		ConnState:         h.limitConnections,
		ErrorLog:          slog.NewLogLogger(slog.DiscardHandler, 0), // what clients do wrong
	}
	stopped := make(chan struct{})
	forgetStop := context.AfterFunc(ctx, func() {
		defer close(stopped)
		late, cancel := context.WithTimeout(context.Background(), stopTimeout)
		defer cancel()
		if server.Shutdown(late) != nil {
			server.Close()
		}
	})
	err = server.Serve(listener)
	if forgetStop() { // it ended by itself
		return errors.Join(err, server.Close())
	}
	<-stopped
	return nil
}

// sleep ends early when ctx is done.
func sleep(ctx context.Context, wait time.Duration) {
	select {
	case <-ctx.Done():
	case <-time.After(wait):
	}
}

func (h *HTTP) limitConnections(c net.Conn, state http.ConnState) {
	switch state {
	case http.StateNew:
		if h.connections.Add(1) > maxConnections {
			c.Close()
		}
	case http.StateClosed, http.StateHijacked:
		h.connections.Add(-1)
	}
}

// tidy saves the counts and forgets old messages now and then, until ctx is done.
func (h *HTTP) tidy(ctx context.Context, out intake.Sink) {
	save, clean := time.NewTicker(h.saveEvery), time.NewTicker(h.forgetEvery)
	defer save.Stop()
	defer clean.Stop()
	for {
		select {
		case <-ctx.Done():
			return
		case <-save.C:
			h.save(ctx, out)
		case <-clean.C:
			if err := out.Store(ctx, nil, forget(time.Now().Add(-rememberFor))); err != nil && ctx.Err() == nil {
				h.log.Error("cannot forget old messages, trying again later", "error", err)
			}
		}
	}
}

func (h *HTTP) save(ctx context.Context, out intake.Sink) {
	counts := h.counts.take()
	if len(counts) == 0 {
		return
	}
	if err := out.Store(ctx, nil, saveCounts(counts)); err != nil {
		for name, n := range counts {
			h.counts.add(name, n)
		}
	}
}
