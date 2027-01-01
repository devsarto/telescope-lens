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

// Summary is the numbers that come once a day, from all environments. They are about what was stored since then, also when
// it happened before. The issues of its notice are those that came most often, with how often in Count, and not news.
type Summary struct {
	Since    time.Time `json:"since"` // the last one, or when it was asked for, in the time zone of the rules
	New      int64     `json:"new"`
	CameBack int64     `json:"came_back"`
	Open     int64     `json:"open"` // all of them, now
}

// Numbers are what a summary needs to be told by whoever knows all issues.
type Numbers struct {
	New, Open int64
	Most      []Issue         // the most frequent, with how often in Count
	Counts    map[int64]int64 // how often each issue happened until now, by its id
}

const (
	maxMost = 5 // how many issues a summary lists
	// summaryTimeout is for its numbers, on a slow disk.
	summaryTimeout = 30 * time.Second
	// summaryAgain is how long one that could not be sent waits. News does not wait for that.
	summaryAgain = 10 * time.Minute
)

// tally is what is known since the last summary of a connection. How often each issue had happened then says what was
// stored since: the times in an error say when it happened, and it can arrive days later.
type tally struct {
	Since  int64           `json:"since"` // unix milliseconds
	Done   int64           `json:"done"`  // the hour of the last one that was sent, unix milliseconds
	Back   int64           `json:"back"`  // counted when it is noted: an issue does not say later when it came back
	Counts map[int64]int64 `json:"-"`     // in a row of its own, as it is long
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
	if now.Before(p.summary) {
		return nil
	}
	select {
	case a.counting <- struct{}{}: // one at a time: pages need the other connection for reading
	default:
		return nil // it is tried again in a second, and news does not wait
	}
	t, numbers, err := a.readSummary(ctx, c, last)
	<-a.counting
	if err != nil {
		p.summary = now.Add(summaryAgain)
		return err
	}
	if numbers.Counts == nil {
		return nil
	}
	kind, settings, err := a.opened(c)
	if err == nil {
		err = kind.Connect(settings, c.Near).Send(ctx, a.summary(t, numbers, last.Location()))
	}
	switch {
	case err == nil, isPartly(err):
		return a.sent(ctx, now, c, p, func(ctx context.Context) error {
			return a.endTally(ctx, c, t.Back, tally{Since: now.UnixMilli(), Done: last.UnixMilli(), Counts: numbers.Counts})
		}, err)
	case ctx.Err() != nil:
		return nil
	}
	p.next, p.summary = now.Add(pauseAfter(0, err)), now.Add(summaryAgain)
	a.log.Warn("cannot send a daily summary, trying again", "connection", c.Name, "reason", err, "again_in", summaryAgain)
	return a.keepResult(ctx, c, err, 0)
}

// readSummary returns no Counts when none is due. All is read in one transaction, so that the numbers belong together.
func (a *Alerts) readSummary(ctx context.Context, c stored, last time.Time) (t tally, n Numbers, err error) {
	ctx, cancel := context.WithTimeout(ctx, summaryTimeout)
	defer cancel()
	tx, err := a.settings.Reader.BeginTx(ctx, &sql.TxOptions{ReadOnly: true})
	if err != nil {
		return t, n, fmt.Errorf("begin to read a daily summary: %w", err)
	}
	defer tx.Rollback()
	t, ok, err := readTally(ctx, tx, c.ID)
	if err != nil || ok && last.UnixMilli() <= t.Done {
		return t, n, err
	}
	if ok {
		t.Counts, ok, err = readCounts(ctx, tx, c.ID)
	}
	if err != nil {
		return t, n, err
	}
	if !ok { // damaged
		tx.Rollback()
		return t, n, a.beginAgain(ctx, c)
	}
	n, err = a.settings.Numbers(ctx, tx, t.Counts, maxMost)
	return t, n, err
}

func (a *Alerts) summary(t tally, numbers Numbers, zone *time.Location) Notice {
	n := Notice{Link: a.link(""), Summary: &Summary{Since: time.UnixMilli(t.Since).In(zone), New: numbers.New, CameBack: t.Back, Open: numbers.Open}}
	for _, issue := range numbers.Most {
		issue = issue.shortened()
		issue.Link = a.link(fmt.Sprint("/", issue.ID))
		n.Issues = append(n.Issues, issue)
	}
	return n
}

// beginTally is for a connection that gets summaries from now on, or whose tally is damaged.
func (a *Alerts) beginTally(ctx context.Context, tx *sql.Tx, id string) error {
	t := tally{Since: time.Now().UnixMilli(), Done: time.Now().UnixMilli()}
	if a.settings.Numbers != nil {
		n, err := a.settings.Numbers(ctx, tx, nil, 0)
		if err != nil {
			return err
		}
		t.Counts = n.Counts
	}
	return errors.Join(storeTally(ctx, tx, id, t), storeCounts(ctx, tx, id, t.Counts))
}

func (a *Alerts) beginAgain(ctx context.Context, c stored) error {
	a.turn.Lock()
	defer a.turn.Unlock()
	a.log.Error("the numbers for a daily summary are damaged, they begin again", "connection", c.Name)
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		if _, err := readConnection(ctx, tx, c.ID); err != nil { // it was removed
			return err
		}
		return a.beginTally(ctx, tx, c.ID)
	})
}

// endTally begins the next day. What came back since the summary was read stays counted.
func (a *Alerts) endTally(ctx context.Context, c stored, told int64, next tally) error {
	a.turn.Lock()
	defer a.turn.Unlock()
	return inTransaction(ctx, a.db, func(tx *sql.Tx) error {
		t, ok, err := readTally(ctx, tx, c.ID)
		if err != nil || !ok { // it was removed, or wants no summaries any more
			return err
		}
		next.Back = max(0, t.Back-told)
		return errors.Join(storeTally(ctx, tx, c.ID, next), storeCounts(ctx, tx, c.ID, next.Counts))
	})
}

// changeTally follows the rules: another hour counts from now on, and the numbers stay.
func (a *Alerts) changeTally(ctx context.Context, tx *sql.Tx, id string, before, after Rules, now time.Time) error {
	if after.Summary == "" {
		return deleteTally(ctx, tx, id)
	}
	t, ok, err := readTally(ctx, tx, id)
	switch {
	case err != nil:
		return err
	case !ok:
		return a.beginTally(ctx, tx, id)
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

// readCounts returns false when there are none that can be read.
func readCounts(ctx context.Context, from db.Querier, id string) (counts map[int64]int64, ok bool, err error) {
	var row string
	err = from.QueryRowContext(ctx, "SELECT value FROM state WHERE key = ?", keyCounts+id).Scan(&row)
	if err != nil && !errors.Is(err, sql.ErrNoRows) {
		return nil, false, fmt.Errorf("read how often issues had happened: %w", err)
	}
	return counts, json.Unmarshal([]byte(row), &counts) == nil && counts != nil, nil
}

func storeCounts(ctx context.Context, tx *sql.Tx, id string, counts map[int64]int64) error {
	row, err := json.Marshal(counts)
	if err != nil {
		return fmt.Errorf("write how often issues happened as JSON: %w", err)
	}
	if _, err := tx.ExecContext(ctx, upsert, keyCounts+id, string(row)); err != nil {
		return fmt.Errorf("store how often issues happened: %w", err)
	}
	return nil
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
const addToTally = `UPDATE state SET value = json_set(value, '$.back', value->>'back' + ?) WHERE key = ? AND json_valid(value)`

// tallyUp counts what came back for the next summary, whatever the other rules say. One that came back before, and now
// reaches another environment, was counted then.
func tallyUp(ctx context.Context, tx *sql.Tx, c stored, issues []Issue) error {
	if c.rules.Summary == "" {
		return nil
	}
	back := 0
	for _, issue := range issues {
		if issue.CameBack && len(issue.Before) == 0 {
			back++
		}
	}
	if back == 0 {
		return nil
	}
	if _, err := tx.ExecContext(ctx, addToTally, back, keySummary+c.ID); err != nil {
		return fmt.Errorf("count for a daily summary: %w", err)
	}
	return nil
}

func deleteTally(ctx context.Context, tx *sql.Tx, id string) error {
	if _, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key IN (?, ?)", keySummary+id, keyCounts+id); err != nil {
		return fmt.Errorf("delete the numbers for a daily summary: %w", err)
	}
	return nil
}
