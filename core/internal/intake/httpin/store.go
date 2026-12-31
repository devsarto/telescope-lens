package httpin

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"maps"
	"sync"
	"time"

	"lensd/internal/db"
)

const (
	countSkipped  = "http_skipped"  // things in a message that Lens does not use
	countRepeated = "http_repeated" // came again, and were stored before
	countRefused  = "http_refused"  // could not be read
	countDenied   = "http_denied"   // wrong key or origin
	countLimited  = "http_limited"  // too many in a minute
	countBusy     = "http_busy"     // no room, or storing failed

	// listening is not a count: 1 when messages can come in, and 0 when this is off or its port is taken.
	listening = "http_listening"
)

// counter keeps the counts in memory, because a flood must not cost a write each time. Run saves them
// every few seconds, so a kill can lose the last ones.
type counter struct {
	mutex   sync.Mutex
	waiting map[string]int
}

func (c *counter) add(name string, n int) {
	if n == 0 {
		return
	}
	c.mutex.Lock()
	defer c.mutex.Unlock()
	c.waiting[name] += n
}

// take returns what waits and begins again at 0.
func (c *counter) take() map[string]int {
	c.mutex.Lock()
	defer c.mutex.Unlock()
	taken := c.waiting
	c.waiting = map[string]int{}
	return taken
}

func (c *counter) copy() map[string]int {
	c.mutex.Lock()
	defer c.mutex.Unlock()
	return maps.Clone(c.waiting)
}

func saveCounts(counts map[string]int) func(tx *sql.Tx) error {
	return func(tx *sql.Tx) error {
		for name, n := range counts {
			if err := db.Count(tx, name, n); err != nil {
				return err
			}
		}
		return nil
	}
}

// Counts returns how many requests, or parts of one, were not stored and why, since the database was made.
func (h *HTTP) Counts(ctx context.Context) (map[string]int64, error) {
	counts, err := db.ReadCounts(ctx, h.db, countSkipped, countRepeated, countRefused, countDenied, countLimited, countBusy)
	if err != nil {
		return nil, err
	}
	for name, n := range h.counts.copy() {
		counts[name] += int64(n)
	}
	counts[listening] = h.listening.Load()
	return counts, nil
}

// keySeen begins a key in the table state, for each message of the last day. The value is when it came.
const keySeen = "http.seen."

var errRepeated = errors.New("this message was stored before")

// remember fails with errRepeated when the message was stored before, which undoes storing it now.
func remember(id string, now time.Time) func(tx *sql.Tx) error {
	return func(tx *sql.Tx) error {
		result, err := tx.Exec("INSERT INTO state VALUES (?, ?) ON CONFLICT DO NOTHING", keySeen+id, now.UnixMilli())
		if err != nil {
			return fmt.Errorf("remember message %s: %w", id, err)
		}
		if n, err := result.RowsAffected(); err != nil || n > 0 {
			return err
		}
		return errRepeated
	}
}

func forget(before time.Time) func(tx *sql.Tx) error {
	return func(tx *sql.Tx) error {
		// The keys that begin with keySeen: "/" is the character after ".".
		_, err := tx.Exec("DELETE FROM state WHERE key > 'http.seen.' AND key < 'http.seen/' AND value < ?", before.UnixMilli())
		if err != nil {
			return fmt.Errorf("forget old messages: %w", err)
		}
		return nil
	}
}
