package alert

import (
	"context"
	"database/sql"
	"errors"
	"log/slog"
	"time"
	"unicode/utf8"
)

const (
	// maxListed is how many issues one notice lists.
	maxListed = 20
	// maxWaiting keeps the outbox small when a service is dead for a day.
	maxWaiting = 1000
	// In bytes, so that what waits stays small too. Who wants to read more opens the issue.
	maxMessage = 500
	maxText    = 200 // of each other text
)

// ErrRefused is for an answer that will hardly change when the same is sent again.
var ErrRefused = errors.New("refused")

// Channel is a service that takes notices. Its errors must not contain the address. One that wraps ErrRefused is
// tried a few times only.
type Channel interface {
	Send(ctx context.Context, n Notice) error
}

// Notice is what people are told at once.
type Notice struct {
	Issues []Issue
	More   int // how many there are besides Issues
}

// Issue is how an issue was when it appeared or came back. Fields without a value are not known.
type Issue struct {
	ID          int64     `json:"id"`
	Class       string    `json:"class"`
	Message     string    `json:"message,omitzero"`
	Place       string    `json:"place,omitzero"`
	Environment string    `json:"environment,omitzero"`
	Release     string    `json:"release,omitzero"`
	CameBack    bool      `json:"came_back"` // it was resolved
	FirstSeen   time.Time `json:"first_seen"`
	Count       int64     `json:"count"`
}

// Alerts is the outbox and what empties it.
type Alerts struct {
	db      *sql.DB
	log     *slog.Logger
	connect func(address string) Channel
	sending sending
}

// New needs to know how to reach the service at an address.
func New(store *sql.DB, log *slog.Logger, connect func(address string) Channel) *Alerts {
	return &Alerts{db: store, log: log, connect: connect}
}

// Note writes the issues to the outbox, when there is an address to send them to.
func (a *Alerts) Note(ctx context.Context, tx *sql.Tx, issues []Issue) error {
	address, err := readAddress(ctx, tx)
	if err != nil || address == "" {
		return err
	}
	waiting, err := countWaiting(ctx, tx)
	if err != nil {
		return err
	}
	room := min(len(issues), max(0, maxWaiting-waiting))
	now := time.Now().UnixMilli()
	for _, issue := range issues[:room] {
		if err := insert(ctx, tx, note{Since: now, Issue: issue.shortened()}); err != nil {
			return err
		}
	}
	if over := len(issues) - room; over > 0 {
		a.log.Error("alerts given up, too many are waiting", "issues", over)
		return countGivenUp(tx, over)
	}
	return nil
}

func (i Issue) shortened() Issue {
	i.Message = shorten(i.Message, maxMessage)
	for _, text := range []*string{&i.Class, &i.Place, &i.Environment, &i.Release} {
		*text = shorten(*text, maxText)
	}
	return i
}

// shorten never cuts inside a character.
func shorten(text string, limit int) string {
	if len(text) <= limit {
		return text
	}
	for limit > 0 && !utf8.RuneStart(text[limit]) {
		limit--
	}
	return text[:limit] + "…"
}
