package httpin

import (
	"compress/gzip"
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"slices"
	"strconv"
	"strings"
	"time"

	"lensd/internal/event"
	"lensd/internal/intake"
)

// How long an SDK is asked to wait when the core has a problem of its own.
const (
	waitWhenFull   = 5 * time.Second
	waitWhenFailed = 30 * time.Second
)

func (h *HTTP) routes(out intake.Sink) http.Handler {
	routes := http.NewServeMux()
	routes.HandleFunc(h.format.Path, func(w http.ResponseWriter, r *http.Request) { h.answer(w, r, out) })
	return routes
}

// answer follows the order in the text of this package.
func (h *HTTP) answer(w http.ResponseWriter, r *http.Request, out intake.Sink) {
	origin := r.Header.Get("Origin")
	if !slices.Contains(h.settings.Origins, origin) {
		h.deny(w, r, "origin not allowed")
		return
	}
	allow(w.Header(), origin)
	if r.Method == http.MethodOptions {
		w.WriteHeader(http.StatusNoContent)
		return
	}
	if r.Method != http.MethodPost {
		http.Error(w, "use POST", http.StatusMethodNotAllowed)
		return
	}
	key := h.format.Key(r)
	if !h.isKnown(key) {
		h.deny(w, r, "unknown key")
		return
	}

	address := clientAddress(r)
	if wait := h.requests.take(address, time.Now()); wait > 0 {
		h.sendAway(w, http.StatusTooManyRequests, wait)
		return
	}
	if !h.room.enter(r.Context(), address) {
		h.sendAway(w, http.StatusServiceUnavailable, waitWhenFull)
		return
	}
	defer h.room.leave(address)

	e, skipped, err := h.read(w, r)
	h.counts.add(countSkipped, skipped)
	if err != nil {
		h.refuse(w, err)
		return
	}
	if e != nil && !h.store(w, r, out, key, *e) {
		return
	}
	if skipped > 0 {
		w.Header().Set(h.format.WhenSkipped[0], h.format.WhenSkipped[1])
	}
	w.Header().Set("Content-Type", "application/json")
	_, _ = io.WriteString(w, "{}")
}

// allow lets the page read the answer. Without it the SDK would not see Retry-After.
func allow(header http.Header, origin string) {
	header.Set("Access-Control-Allow-Origin", origin)
	header.Set("Access-Control-Allow-Methods", "POST")
	header.Set("Access-Control-Allow-Headers", "Content-Type, Content-Encoding, X-Sentry-Auth")
	header.Set("Access-Control-Expose-Headers", "Retry-After, X-Sentry-Rate-Limits")
	header.Set("Access-Control-Max-Age", "86400")
	header.Set("Vary", "Origin")
}

func (h *HTTP) read(w http.ResponseWriter, r *http.Request) (*event.Event, int, error) {
	var body io.Reader = http.MaxBytesReader(w, r.Body, maxBody)
	switch encoding := r.Header.Get("Content-Encoding"); encoding {
	case "", "identity":
	case "gzip":
		unpacked, err := gzip.NewReader(body)
		if err != nil {
			return nil, 0, fmt.Errorf("unpack: %w", err)
		}
		body = unpacked
	default:
		return nil, 0, fmt.Errorf("%w: %.20q", errEncoding, encoding)
	}
	return h.format.Read(&limited{from: body, left: maxUnpacked}, time.Now())
}

// store answers the request itself when it returns false.
func (h *HTTP) store(w http.ResponseWriter, r *http.Request, out intake.Sink, key string, e event.Event) bool {
	if wait := h.errors.take(key, time.Now()); wait > 0 {
		h.sendAway(w, http.StatusTooManyRequests, wait)
		return false
	}
	// Not stopped when the client leaves: a page that is being closed sends its last error and goes.
	ctx, cancel := context.WithTimeout(context.WithoutCancel(r.Context()), storeTimeout)
	defer cancel()
	err := out.Store(ctx, []event.Event{e}, remember(e.ID, time.Now()))
	if errors.Is(err, errRepeated) {
		h.counts.add(countRepeated, 1)
		return true
	}
	if err != nil {
		h.log.Error("cannot store a browser error", "error", err)
		h.sendAway(w, http.StatusServiceUnavailable, waitWhenFailed)
		return false
	}
	return true
}

func (h *HTTP) deny(w http.ResponseWriter, r *http.Request, reason string) {
	h.counts.add(countDenied, 1)
	h.log.Warn("browser request not allowed", "reason", reason, "origin", fmt.Sprintf("%.200s", r.Header.Get("Origin")))
	http.Error(w, reason, http.StatusForbidden)
}

func (h *HTTP) sendAway(w http.ResponseWriter, status int, wait time.Duration) {
	name := countBusy
	if status == http.StatusTooManyRequests {
		name = countLimited
	}
	h.counts.add(name, 1)
	w.Header().Set("Retry-After", strconv.Itoa(int((wait+time.Second-1)/time.Second)))
	http.Error(w, http.StatusText(status), status)
}

var errEncoding = errors.New("this content encoding is not known, use gzip")

func (h *HTTP) refuse(w http.ResponseWriter, err error) {
	h.counts.add(countRefused, 1)
	h.log.Warn("browser message refused", "reason", err)
	status := http.StatusBadRequest
	var tooLarge *http.MaxBytesError
	switch {
	case errors.As(err, &tooLarge), errors.Is(err, errTooLarge):
		status = http.StatusRequestEntityTooLarge
	case errors.Is(err, errEncoding):
		status = http.StatusUnsupportedMediaType
	}
	http.Error(w, strings.ToLower(http.StatusText(status)), status)
}
