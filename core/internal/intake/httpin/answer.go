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

	"lensd/internal/client"
	"lensd/internal/event"
	"lensd/internal/intake"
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
	h.allow(w.Header(), origin)
	if r.Method == http.MethodOptions {
		w.WriteHeader(http.StatusNoContent)
		return
	}
	if r.Method != http.MethodPost {
		http.Error(w, "use POST", http.StatusMethodNotAllowed)
		return
	}
	key := h.format.Key(r)
	if !slices.Contains(h.settings.Keys, key) {
		h.deny(w, r, "unknown key")
		return
	}

	address := client.Address(r)
	if !client.IsHidden(r) {
		h.sawClients.Store(true)
	}
	if wait := h.requests.Take(address, time.Now()); wait > 0 {
		h.limitAddress(w, wait)
		return
	}
	// Before reading, which is what costs. Requests without an error are not counted here, only refused.
	if wait := h.addressErrors.Look(address, time.Now()); wait > 0 {
		h.limitAddress(w, wait)
		return
	}
	if wait := h.errors.Look(key, time.Now()); wait > 0 {
		h.limit(w, wait)
		return
	}
	if !h.room.enter(r.Context(), address) {
		h.busy(w)
		return
	}
	defer h.room.leave(address)

	e, skipped, err := h.read(w, r)
	h.counts.add(countSkipped, skipped)
	if err != nil {
		h.refuse(w, err)
		return
	}
	if e != nil {
		// The address first: one that is over its limit takes nothing from the key.
		if wait := h.addressErrors.Take(address, time.Now()); wait > 0 {
			h.limitAddress(w, wait)
			return
		}
		if wait := h.errors.Take(key, time.Now()); wait > 0 {
			h.limit(w, wait)
			return
		}
		if err := h.store(r.Context(), out, *e); err != nil {
			h.log.Error("cannot store a message that came over HTTP", "error", err)
			h.busy(w)
			return
		}
	}
	if skipped > 0 {
		w.Header().Set(h.format.WhenSkipped[0], h.format.WhenSkipped[1])
	}
	w.Header().Set("Content-Type", "application/json")
	_, _ = io.WriteString(w, "{}")
}

// allow lets the page read the answer. Without it the SDK would not see Retry-After.
func (h *HTTP) allow(header http.Header, origin string) {
	header.Set("Access-Control-Allow-Origin", origin)
	header.Set("Access-Control-Allow-Methods", "POST")
	header.Set("Access-Control-Allow-Headers", "Content-Type, Content-Encoding, "+h.format.KeyHeader)
	header.Set("Access-Control-Expose-Headers", "Retry-After, "+h.format.WhenSkipped[0])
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

// store tries again for a few seconds, because no SDK would: one that is told to wait throws away all that
// happens until then.
func (h *HTTP) store(request context.Context, out intake.Sink, e event.Event) error {
	// Not stopped when the client leaves: a page that is being closed sends its last error and goes.
	ctx, cancel := context.WithTimeout(context.WithoutCancel(request), h.retryFor+storeTimeout)
	defer cancel()
	for end := time.Now().Add(h.retryFor); ; sleep(ctx, 250*time.Millisecond) {
		err := out.Store(ctx, []event.Event{e}, remember(e.ID, time.Now()))
		if errors.Is(err, errRepeated) {
			h.counts.add(countRepeated, 1)
			return nil
		}
		if err == nil || time.Now().After(end) {
			return err
		}
	}
}

func (h *HTTP) deny(w http.ResponseWriter, r *http.Request, reason string) {
	h.counts.add(countDenied, 1)
	h.log.Warn("request over HTTP not allowed", "reason", reason, "origin", fmt.Sprintf("%.200s", r.Header.Get("Origin")))
	http.Error(w, reason, http.StatusForbidden)
}

// limitAddress says once when the limit is probably shared by everybody.
func (h *HTTP) limitAddress(w http.ResponseWriter, wait time.Duration) {
	if !h.sawClients.Load() {
		h.hint.Do(func() {
			h.log.Warn("all visitors probably share the limit of one address: no request had X-Forwarded-For, so let the proxy add it")
		})
	}
	h.limit(w, wait)
}

func (h *HTTP) limit(w http.ResponseWriter, wait time.Duration) {
	h.counts.add(countLimited, 1)
	w.Header().Set("Retry-After", strconv.Itoa(int((wait+time.Second-1)/time.Second)))
	http.Error(w, "too many", http.StatusTooManyRequests)
}

// busy says nothing about waiting. With Retry-After an SDK would drop every error until then, and without it
// only this one.
func (h *HTTP) busy(w http.ResponseWriter) {
	h.counts.add(countBusy, 1)
	http.Error(w, "try again", http.StatusServiceUnavailable)
}

var errEncoding = errors.New("this content encoding is not known, use gzip")

func (h *HTTP) refuse(w http.ResponseWriter, err error) {
	h.counts.add(countRefused, 1)
	h.log.Warn("message over HTTP refused", "reason", err)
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
