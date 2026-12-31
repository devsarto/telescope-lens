package main

import (
	"context"
	"encoding/json/v2"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"time"

	"lensd/internal/db"
	"lensd/internal/pipeline"
)

type counts func(ctx context.Context) (map[string]int64, error)

// statusTimeout is short, so that the page can still answer when the database cannot. It is the only thing that ends
// a query: a client that leaves must not, because the driver then closes the one connection.
const statusTimeout = 3 * time.Second

type statusPage struct {
	file    *db.File
	pipe    *pipeline.Pipeline
	waiting []waiting // the first that has a reason is shown
	parts   []counts
}

// waiting says why messages wait, and since when. The reason is empty when they do not.
type waiting func() (reason string, since time.Time)

// serveStatus answers GET /status as JSON until ctx is done: the numbers of each part, whether storing waits, and
// how large the database is. Only this server can reach it, and it shows nothing from inside a message, because it
// has no login. When the port is taken the program goes on without it: storing messages matters more.
func serveStatus(ctx context.Context, port int, log *slog.Logger, page statusPage) {
	listener, err := net.Listen("tcp4", fmt.Sprintf("127.0.0.1:%d", port))
	if err != nil {
		log.Error("no status page", "error", err)
		return
	}
	log.Info("status page", "url", "http://"+listener.Addr().String()+"/status")

	routes := http.NewServeMux()
	routes.HandleFunc("GET /status", page.write)
	server := &http.Server{Handler: onlyLocal(routes), ReadTimeout: 5 * time.Second, WriteTimeout: 10 * time.Second}
	context.AfterFunc(ctx, func() { server.Close() })
	if err := server.Serve(listener); err != nil && ctx.Err() == nil {
		log.Error("the status page stopped", "error", err)
	}
}

// onlyLocal refuses a web page that reaches this port through a domain of its own, which it can point at
// 127.0.0.1. The browser still sends that domain's name.
func onlyLocal(next http.Handler) http.Handler {
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		host, _, err := net.SplitHostPort(r.Host)
		if err != nil {
			host = r.Host // without a port
		}
		if host != "127.0.0.1" && host != "localhost" {
			http.Error(w, "only for this server", http.StatusForbidden)
			return
		}
		next.ServeHTTP(w, r)
	})
}

// write answers with status 500 when the numbers cannot be read, and then says so beside the rest.
func (p statusPage) write(w http.ResponseWriter, r *http.Request) {
	all := map[string]any{}
	code := http.StatusOK
	if err := errors.Join(p.readCounts(context.WithoutCancel(r.Context()), all), p.readSize(all)); err != nil {
		code = http.StatusInternalServerError
		all["error"] = err.Error()
	}
	all["waiting"] = ""
	for _, part := range p.waiting {
		if reason, since := part(); reason != "" {
			all["waiting"], all["waiting_since"] = reason, since.UTC().Format(time.RFC3339)
			break
		}
	}
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(code)
	_ = json.MarshalWrite(w, all, json.Deterministic(true)) // fails only when the reader has left
}

func (p statusPage) readCounts(ctx context.Context, all map[string]any) error {
	ctx, cancel := context.WithTimeout(ctx, statusTimeout)
	defer cancel()
	for _, part := range p.parts {
		numbers, err := part(ctx)
		if err != nil {
			p.pipe.NoteTrouble(ctx, err)
			return err
		}
		for name, n := range numbers {
			all[name] = n
		}
	}
	return nil
}

func (p statusPage) readSize(all map[string]any) error {
	size, err := p.file.Size()
	if err != nil {
		return err
	}
	all["db_bytes"], all["db_max_bytes"] = size, p.file.MaxSize()
	all["db_limit_unreachable"] = p.file.LimitUnreachable()
	return nil
}
