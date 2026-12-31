package main

import (
	"context"
	"log/slog"
	"sync"
	"time"
)

// Each text can be logged this often in this time.
const (
	quietLines = 10
	quietTime  = time.Minute
)

// quietHandler limits how often the same text is logged, so that an SDK that writes nothing but bad
// messages cannot fill the disk with their reasons. What was left out is said on the next line with
// that text.
type quietHandler struct {
	slog.Handler
	mutex sync.Mutex
	texts map[string]*spell // few: the texts are constants in our code
}

type spell struct {
	began time.Time
	lines int
}

func newQuietHandler(out slog.Handler) *quietHandler {
	return &quietHandler{Handler: out, texts: map[string]*spell{}}
}

func (h *quietHandler) Handle(ctx context.Context, record slog.Record) error {
	show, hidden := h.count(record)
	if !show {
		return nil
	}
	if hidden > 0 {
		record.AddAttrs(slog.Int("not_shown_before", hidden))
	}
	return h.Handler.Handle(ctx, record)
}

func (h *quietHandler) count(record slog.Record) (show bool, hidden int) {
	h.mutex.Lock()
	defer h.mutex.Unlock()
	s := h.texts[record.Message]
	if s == nil || record.Time.Sub(s.began) >= quietTime {
		if s != nil {
			hidden = max(0, s.lines-quietLines)
		}
		s = &spell{began: record.Time}
		h.texts[record.Message] = s
	}
	s.lines++
	return s.lines <= quietLines, hidden
}

// A logger made with With counts for itself.
func (h *quietHandler) WithAttrs(attrs []slog.Attr) slog.Handler {
	return newQuietHandler(h.Handler.WithAttrs(attrs))
}

func (h *quietHandler) WithGroup(name string) slog.Handler {
	return newQuietHandler(h.Handler.WithGroup(name))
}
