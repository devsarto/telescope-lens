package main

import (
	"context"
	"encoding/json/v2"
	"fmt"
	"log/slog"
	"maps"
	"net"
	"net/http"
	"time"
)

type counts func(ctx context.Context) (map[string]int64, error)

// serveStatus answers GET /status with the numbers of each part as JSON, until ctx is done. Only this
// server can reach it, and it shows nothing from inside a message, because it has no login. When the
// port is taken the program goes on without it: storing messages matters more.
func serveStatus(ctx context.Context, port int, log *slog.Logger, parts ...counts) {
	listener, err := net.Listen("tcp4", fmt.Sprintf("127.0.0.1:%d", port))
	if err != nil {
		log.Error("no status page", "error", err)
		return
	}
	log.Info("status page", "url", "http://"+listener.Addr().String()+"/status")

	routes := http.NewServeMux()
	routes.HandleFunc("GET /status", func(w http.ResponseWriter, r *http.Request) { writeStatus(w, r, parts) })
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

func writeStatus(w http.ResponseWriter, r *http.Request, parts []counts) {
	all := map[string]int64{}
	for _, part := range parts {
		numbers, err := part(r.Context())
		if err != nil {
			http.Error(w, err.Error(), http.StatusInternalServerError)
			return
		}
		maps.Copy(all, numbers)
	}
	w.Header().Set("Content-Type", "application/json")
	_ = json.MarshalWrite(w, all, json.Deterministic(true)) // fails only when the reader has left
}
