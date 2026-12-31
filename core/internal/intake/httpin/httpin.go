package httpin

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net"
	"net/http"
	"slices"
	"sync/atomic"
	"time"

	"lensd/internal/event"
	"lensd/internal/intake"
)

// Format is what one kind of SDK sends.
type Format struct {
	Path string                     // a pattern of http.ServeMux, without a method
	Key  func(*http.Request) string // the public key in a request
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

	storeTimeout = 20 * time.Second
	stopTimeout  = 5 * time.Second

	saveEvery   = 10 * time.Second
	forgetEvery = time.Hour
)

type HTTP struct {
	settings Settings
	format   Format
	db       *sql.DB
	log      *slog.Logger
	counts   counter

	requests    *perMinute // by address
	errors      *perMinute // by key
	room        room
	connections atomic.Int64
	readTimeout time.Duration
}

// New makes a listener for one format. store is only read; everything is written through the Sink.
func New(settings Settings, format Format, store *sql.DB, log *slog.Logger) *HTTP {
	return &HTTP{
		settings: settings, format: format, db: store, log: log,
		counts:      counter{waiting: map[string]int{}},
		requests:    newPerMinute(settings.AddressLimit),
		errors:      newPerMinute(settings.KeyLimit),
		room:        room{by: map[string]int{}},
		readTimeout: 10 * time.Second,
	}
}

// Run answers requests until ctx is done, and then finishes those it has begun. Without an address it does
// nothing.
func (h *HTTP) Run(ctx context.Context, out intake.Sink) error {
	if h.settings.Address == "" {
		return nil
	}
	listener, err := net.Listen("tcp", h.settings.Address)
	if err != nil {
		return fmt.Errorf("listen for browser errors: %w", err)
	}
	h.log.Info("listening for browser errors", "address", listener.Addr().String())

	server := &http.Server{
		Handler:           h.routes(out),
		ReadHeaderTimeout: h.readTimeout / 2,
		ReadTimeout:       h.readTimeout,
		WriteTimeout:      h.readTimeout + waitForRoom + storeTimeout,
		IdleTimeout:       time.Minute,
		MaxHeaderBytes:    16 << 10,
		ConnState:         h.limitConnections,
		ErrorLog:          slog.NewLogLogger(slog.DiscardHandler, 0), // what clients do wrong
	}
	stopped := make(chan struct{})
	context.AfterFunc(ctx, func() {
		defer close(stopped)
		late, cancel := context.WithTimeout(context.Background(), stopTimeout)
		defer cancel()
		if server.Shutdown(late) != nil {
			server.Close()
		}
	})
	go h.tidy(ctx, out)
	if err := server.Serve(listener); !errors.Is(err, http.ErrServerClosed) {
		return fmt.Errorf("browser errors: %w", err)
	}
	<-stopped
	h.save(context.WithoutCancel(ctx), out)
	return nil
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

// tidy saves the counts and forgets old messages now and then.
func (h *HTTP) tidy(ctx context.Context, out intake.Sink) {
	save, clean := time.NewTicker(saveEvery), time.NewTicker(forgetEvery)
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
				h.log.Error("cannot forget old browser errors, trying again later", "error", err)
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

func (h *HTTP) isKnown(key string) bool { return slices.Contains(h.settings.Keys, key) }
