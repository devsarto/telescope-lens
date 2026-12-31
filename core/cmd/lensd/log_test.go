package main

import (
	"fmt"
	"log/slog"
	"strings"
	"testing"
	"time"
)

func TestLogIsQuiet(t *testing.T) {
	t.Parallel()
	var out strings.Builder
	h := newQuietHandler(slog.NewTextHandler(&out, nil))
	began := time.Now()
	say := func(text string, after time.Duration) {
		if err := h.Handle(t.Context(), slog.NewRecord(began.Add(after), slog.LevelWarn, text, 0)); err != nil {
			t.Fatal(err)
		}
	}
	for range 1000 {
		say("refused", 0)
	}
	say("other", 0)
	say("refused", quietTime)

	lines := strings.Split(strings.TrimSpace(out.String()), "\n")
	if len(lines) != quietLines+2 {
		t.Fatalf("%d lines:\n%s", len(lines), out.String())
	}
	if want := fmt.Sprintf("not_shown_before=%d", 1000-quietLines); !strings.Contains(lines[len(lines)-1], want) {
		t.Errorf("got %s, want %s", lines[len(lines)-1], want)
	}
}
