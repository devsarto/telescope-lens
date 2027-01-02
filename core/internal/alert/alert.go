package alert

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"log/slog"
	"strings"
	"sync"
	"time"
	"unicode/utf8"

	"lensd/internal/secret"
)

const (
	// maxListed is how many issues one notice lists.
	maxListed = 20
	// maxWaiting is for each connection, and keeps its outbox small when the service is dead for a day.
	maxWaiting = 1000
	// In bytes, so that what waits stays small too. Who wants to read more opens the issue.
	maxMessage = 500
	maxText    = 200 // of each other text
)

// ErrRefused is for an answer that will hardly change when the same is sent again.
var ErrRefused = errors.New("refused")

// Reason is what went wrong, for people. That it was refused is said by the rest of the text.
func Reason(err error) string {
	return strings.TrimPrefix(err.Error(), ErrRefused.Error()+": ")
}

// BusyError is for a service that says itself how long to wait before the next try.
type BusyError struct {
	Err   error
	Pause time.Duration
}

func (e *BusyError) Error() string { return e.Err.Error() }
func (e *BusyError) Unwrap() error { return e.Err }

// PartlyError is for a notice that was taken, but not for everybody it is for. It counts as sent and is not sent again:
// the others would get it twice.
type PartlyError struct{ Err error }

func (e *PartlyError) Error() string { return e.Err.Error() }
func (e *PartlyError) Unwrap() error { return e.Err }

// Channel is a service that takes notices. Its errors must not contain a secret, such as the address. After one that
// wraps ErrRefused it is tried a few times only.
type Channel interface {
	Send(ctx context.Context, n Notice) error
}

// Notice is what people are told at once.
type Notice struct {
	Issues  []Issue
	More    int      // how many there are besides Issues
	Link    string   // to all issues on the dashboard; empty when nobody has said where that is
	Summary *Summary // the numbers of a day; nil for news
	Message *Message // it comes alone, without issues; nil for everything else
}

// Message is not about an issue, but about Lens itself, such as that no backup was made, or about the scheduled tasks.
type Message struct {
	About  string `json:"about"`           // the page of the dashboard, such as backup; one about each waits at most
	Good   bool   `json:"good"`            // what was wrong before is over
	Again  bool   `json:"-"`               // it was told before, and goes on
	Title  string `json:"title"`           // in our own words, as Text is
	Reason string `json:"reason,omitzero"` // can have words from somewhere else
	Text   string `json:"text"`
	Link   string `json:"link,omitzero"` // set when it is sent
}

// Issue is how an issue was when it appeared, came back or reached another environment. Fields without a value are not
// known.
type Issue struct {
	ID          int64     `json:"id"`
	Class       string    `json:"class"`
	Message     string    `json:"message,omitzero"`
	Place       string    `json:"place,omitzero"`
	Environment string    `json:"environment,omitzero"`
	Release     string    `json:"release,omitzero"`
	CameBack    bool      `json:"came_back"`        // it was resolved
	Reached     bool      `json:"reached,omitzero"` // it was new or came back elsewhere, and now reached an environment that the connection chose
	FirstSeen   time.Time `json:"first_seen"`
	Count       int64     `json:"count"`
	Link        string    `json:"link,omitzero"` // set when it is sent, so that what waits gets the address of today

	// These are only for the rules and for counting.
	AlsoIn []Seen   `json:"-"` // where else it happened at the same moment, the newest first
	Before []string `json:"-"` // where it happened since it was new or came back, when this one or one of AlsoIn is another
}

// Seen is an environment in which an issue happened, and the release there.
type Seen struct{ Environment, Release string }

type Settings struct {
	Database string // its file: the key for the secrets is beside it
	WebURL   string // where people open the dashboard, such as https://lens.example.com; empty: notices have no links
	Kinds    []Kind
	// Numbers compares all issues with how often each had happened before, and names up to so many of the most frequent.
	// nil: no summaries are sent. Reader is for that: it does not hold up storing.
	Numbers func(ctx context.Context, tx *sql.Tx, before map[int64]int64, most int) (Numbers, error)
	Reader  *sql.DB
	// OnServer is only for the command that somebody runs on the server: what is added or moved may then reach this machine
	// and private networks. Never set it for the dashboard.
	OnServer bool
}

// Alerts is the connections, an outbox for each, and what empties these.
type Alerts struct {
	db       *sql.DB
	log      *slog.Logger
	settings Settings
	key      secret.KeyFile
	workers  map[string]*worker // by the id of their connection; only step uses it
	leftOut  map[string]string  // the rows of connections that the log has named, by id; only step uses it
	running  sync.WaitGroup     // the workers that are busy
	turn     sync.Mutex         // for the worker that reads or changes an outbox
	counting chan struct{}      // holds one: the numbers for a summary are being read
}

func New(store *sql.DB, log *slog.Logger, settings Settings) *Alerts {
	return &Alerts{db: store, log: log, settings: settings, workers: map[string]*worker{}, leftOut: map[string]string{}, counting: make(chan struct{}, 1),
		key: secret.Beside(settings.Database)}
}

// Note writes the issues to the outbox of each connection that wants to hear of them.
func (a *Alerts) Note(ctx context.Context, tx *sql.Tx, issues []Issue) error {
	connections, _, err := a.told(ctx, tx)
	if err != nil {
		return err
	}
	for _, c := range connections {
		if err := tallyUp(ctx, tx, c, issues); err != nil {
			return err
		}
		if err := a.noteFor(ctx, tx, c, issues); err != nil {
			return err
		}
	}
	return nil
}

func (a *Alerts) noteFor(ctx context.Context, tx *sql.Tx, c stored, issues []Issue) error {
	now := time.Now().UnixMilli()
	var notes []note
	for _, issue := range issues {
		if heard, ok := c.rules.heard(issue); ok {
			notes = append(notes, note{Since: now, Issue: heard.shortened()})
		}
	}
	if len(notes) == 0 {
		return nil
	}
	over, err := put(ctx, tx, c.ID, notes)
	if err != nil || over == 0 {
		return err
	}
	a.log.Error("alerts given up, too many are waiting", "connection", c.Name, "issues", over)
	if err := changeResult(ctx, tx, c, func(r result) result { r.GivenUp += over; return r }); err != nil {
		return err
	}
	return countGivenUp(tx, over)
}

// Tell writes a message to the outbox of each connection that hears of issues, whatever its rules choose. Only its quiet
// hours hold it back.
func (a *Alerts) Tell(ctx context.Context, tx *sql.Tx, m Message) error {
	connections, _, err := a.told(ctx, tx)
	if err != nil {
		return err
	}
	m.Reason = shorten(m.Reason, maxMessage)
	for _, c := range connections {
		if err := putMessage(ctx, tx, c.ID, note{Since: time.Now().UnixMilli(), Message: &m, Heard: m.Again || m.Good}); err != nil {
			return err
		}
	}
	return nil
}

// link is the page of an issue, or the list of them for 0.
func (a *Alerts) link(issue int64) string {
	if a.settings.WebURL == "" {
		return ""
	}
	link := a.settings.WebURL + "/?view=issues"
	if issue != 0 {
		link += fmt.Sprint("&issue=", issue)
	}
	return link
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
