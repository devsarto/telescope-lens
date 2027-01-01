package alert

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"time"

	"lensd/internal/db"
)

// Summary is the numbers that come once a day, from all environments. The issues of its notice are those that happened
// most since then, with how often in Count, and not news.
type Summary struct {
	Since    time.Time `json:"since"` // the last one, or when it was asked for, in the time zone of the rules
	New      int64     `json:"new"`
	CameBack int64     `json:"came_back"`
	Open     int64     `json:"open"` // all of them, now
}

// Numbers are what a summary needs to be told by whoever knows all issues.
type Numbers struct {
	Open int64
	Most []Issue // the most frequent, with how often in Count
}

// maxMost is how many issues a summary lists.
const maxMost = 5

// summaryTimeout is for its numbers: a slow disk must not keep a connection from its alerts for long.
const summaryTimeout = 30 * time.Second

// tally is what happened since the last summary of a connection. What is new is counted when it is noted, because an issue
// does not say later when it came back.
type tally struct {
	Since int64 `json:"since"` // unix milliseconds
	Done  int64 `json:"done"`  // the hour up to which summaries were sent or given up, unix milliseconds
	New   int64 `json:"new"`
	Back  int64 `json:"back"`
}

// lastSummary is the newest hour for a summary that has come. In a night that has not that hour it is a little off, and in
// one that has it twice it is one of the two.
func (r Rules) lastSummary(now time.Time) (time.Time, error) {
	at, wrong := time.Parse(clockLayout, r.Summary)
	zone, err := time.LoadLocation(r.Zone)
	if err := errors.Join(wrong, err); err != nil {
		return time.Time{}, err
	}
	year, month, day := now.In(zone).Date()
	last := time.Date(year, month, day, at.Hour(), at.Minute(), 0, 0, zone)
	if last.After(now) {
		last = time.Date(year, month, day-1, at.Hour(), at.Minute(), 0, 0, zone)
	}
	return last, nil
}

// sendSummary does nothing when none is due. One that could not be sent is tried until the next one is due, which has its
// numbers too: no number is lost.
func (a *Alerts) sendSummary(ctx context.Context, now time.Time, c stored, p *progress) error {
	if c.rules.Summary == "" || a.settings.Numbers == nil {
		return nil
	}
	last, err := c.rules.lastSummary(now)
	if err != nil {
		return err
	}
	t, err := a.readTally(ctx, c, now)
	if err != nil || last.UnixMilli() <= t.Done {
		return err
	}
	p.next = now.Add(sendEvery) // also when the numbers cannot be read
	n, err := a.summary(ctx, t, last.Location())
	if err != nil {
		return err
	}
	channel, err := a.channel(c)
	if err == nil {
		err = channel.Send(ctx, n)
	}
	switch {
	case err == nil, isPartly(err):
		return a.sent(ctx, now, c, p, func(ctx context.Context) error { return a.endTally(ctx, c, t, now, last) }, err)
	case ctx.Err() != nil:
		return nil
	}
	pause := p.pause(now, err)
	if errors.Is(err, ErrRefused) {
		p.refusals++
	}
	if p.refusals < maxRefusals {
		a.log.Warn("cannot send a daily summary, trying again", "connection", c.Name, "reason", err, "again_in", pause)
		return a.keepResult(ctx, c, err, 0)
	}
	a.log.Error("a daily summary was refused, its numbers come with the next one", "connection", c.Name, "reason", err)
	*p = progress{to: p.to, next: now.Add(sendEvery)}
	return errors.Join(a.endTally(ctx, c, tally{}, time.UnixMilli(t.Since), last), a.keepResult(ctx, c, err, 0))
}

func (a *Alerts) summary(ctx context.Context, t tally, zone *time.Location) (Notice, error) {
	ctx, cancel := context.WithTimeout(ctx, summaryTimeout)
	defer cancel()
	since := time.UnixMilli(t.Since).In(zone)
	numbers, err := a.settings.Numbers(ctx, since, maxMost)
	if err != nil {
		return Notice{}, fmt.Errorf("read the numbers for a daily summary: %w", err)
	}
	n := Notice{Link: a.link(""), Summary: &Summary{Since: since, New: t.New, CameBack: t.Back, Open: numbers.Open}}
	for _, issue := range numbers.Most {
		issue = issue.shortened()
		issue.Link = a.link(fmt.Sprint("/", issue.ID))
		n.Issues = append(n.Issues, issue)
	}
	return n, nil
}

// newTally is for a connection that gets summaries from now on, or whose tally is damaged.
func newTally(now time.Time) tally { return tally{Since: now.UnixMilli(), Done: now.UnixMilli()} }

func (a *Alerts) readTally(ctx context.Context, c stored, now time.Time) (t tally, err error) {
	a.turn.Lock()
	defer a.turn.Unlock()
	t, ok, err := readTally(ctx, a.db, c.ID)
	if err != nil || ok {
		return t, err
	}
	t = newTally(now)
	return t, inTransaction(ctx, a.db, func(tx *sql.Tx) error { return storeTally(ctx, tx, c.ID, t) })
}

// endTally takes the numbers that were sent off those that were counted: there can be more since.
func (a *Alerts) endTally(ctx context.Context, c stored, sent tally, since, done time.Time) error {
	a.turn.Lock()
	defer a.turn.Unlock()
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		t, ok, err := readTally(ctx, tx, c.ID)
		if err != nil || !ok { // it was removed, or wants no summaries any more
			return err
		}
		return storeTally(ctx, tx, c.ID, tally{Since: since.UnixMilli(), Done: done.UnixMilli(), New: max(0, t.New-sent.New), Back: max(0, t.Back-sent.Back)})
	})
}

// changeTally follows the rules: another hour counts from now on, and the numbers stay.
func changeTally(ctx context.Context, tx *sql.Tx, id string, before, after Rules, now time.Time) error {
	if after.Summary == "" {
		return deleteTally(ctx, tx, id)
	}
	t, ok, err := readTally(ctx, tx, id)
	switch {
	case err != nil:
		return err
	case !ok:
		t = newTally(now)
	case before.Summary == after.Summary && before.Zone == after.Zone:
		return nil
	}
	t.Done = now.UnixMilli()
	return storeTally(ctx, tx, id, t)
}

// readTally returns false when there is none that can be read.
func readTally(ctx context.Context, from db.Querier, id string) (t tally, ok bool, err error) {
	var row string
	err = from.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", keySummary+id).Scan(&row)
	if errors.Is(err, sql.ErrNoRows) {
		return t, false, nil
	}
	if err != nil {
		return t, false, fmt.Errorf("read the numbers for a daily summary: %w", err)
	}
	if json.Unmarshal([]byte(row), &t) != nil || t.Since == 0 {
		return tally{}, false, nil
	}
	return t, true, nil
}

func storeTally(ctx context.Context, tx *sql.Tx, id string, t tally) error {
	row, err := json.Marshal(t)
	if err != nil {
		return fmt.Errorf("write the numbers for a daily summary as JSON: %w", err)
	}
	if _, err := tx.ExecContext(ctx, upsert, keySummary+id, string(row)); err != nil {
		return fmt.Errorf("store the numbers for a daily summary: %w", err)
	}
	return nil
}

// addToTally leaves a damaged row alone: it must not keep an error from being stored.
const addToTally = `UPDATE state SET value = json_set(value, '$.new', value->>'new' + ?, '$.back', value->>'back' + ?) WHERE key = ? AND json_valid(value)`

// tallyUp counts news for the next summary, whatever the other rules say.
func tallyUp(ctx context.Context, tx *sql.Tx, c stored, issues []Issue) error {
	if c.rules.Summary == "" {
		return nil
	}
	back := 0
	for _, issue := range issues {
		if issue.CameBack {
			back++
		}
	}
	if _, err := tx.ExecContext(ctx, addToTally, len(issues)-back, back, keySummary+c.ID); err != nil {
		return fmt.Errorf("count for a daily summary: %w", err)
	}
	return nil
}

func deleteTally(ctx context.Context, tx *sql.Tx, id string) error {
	if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keySummary+id); err != nil {
		return fmt.Errorf("delete the numbers for a daily summary: %w", err)
	}
	return nil
}
