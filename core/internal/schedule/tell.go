package schedule

import (
	"context"
	"database/sql"
	"encoding/json/v2"
	"errors"
	"fmt"
	"log/slog"
	"maps"
	"slices"
	"strings"
	"time"
)

const (
	keyTold    = "cron.told"
	checkEvery = time.Minute
	// settle is how long nothing is told after the start: what ran while lensd was off is still being read.
	settle    = 5 * time.Minute
	maxListed = 5
)

// What can be wrong with a task.
const (
	failing = "failing"
	missed  = "missed"
)

// News is what people have to hear who do not look at the page. It is about all tasks: what waits somewhere can be
// replaced by what is newer, and nothing gets lost.
type News struct {
	Good                bool // they all run again
	Again               bool // something was wrong before, and still is
	Title, Text, Reason string
}

// Tell is called inside a transaction. An error it returns undoes that, and it is told later.
type Tell func(ctx context.Context, tx *sql.Tx, news News) error

// Watch tells when a task fails or did not start, each time once, and when all are well again.
func (s *Schedule) Watch(ctx context.Context, tell Tell, log *slog.Logger) {
	for pause := settle; ; pause = checkEvery {
		select {
		case <-ctx.Done():
			return
		case <-time.After(pause):
		}
		if err := s.check(ctx, time.Now(), tell); err != nil && ctx.Err() == nil {
			log.Error("cannot tell how the scheduled tasks go", "error", err)
		}
	}
}

func (s *Schedule) check(ctx context.Context, now time.Time, tell Tell) error {
	tasks, err := s.Tasks(ctx, now)
	if err != nil {
		return err
	}
	before, err := s.told(ctx)
	if err != nil {
		return err
	}
	after, isWell := map[string]string{}, false
	var wrong []string
	isNew := map[string]bool{} // what is wrong that was not before
	for _, t := range tasks {
		what := t.trouble()
		if what == "" {
			isWell = isWell || before[t.Name] != ""
			continue
		}
		after[t.Name] = what
		isNew[what] = isNew[what] || before[t.Name] != what
		wrong = append(wrong, t.sentence(what))
	}
	if maps.Equal(before, after) {
		return nil
	}
	tx, err := s.db.BeginTx(ctx, nil)
	if err != nil {
		return err
	}
	defer tx.Rollback() // does nothing after Commit
	switch {
	case isNew[failing] || isNew[missed]:
		text := "You hear of it once, and again when all tasks are well."
		if slices.Contains(slices.Collect(maps.Values(after)), missed) {
			text = "Does the scheduler still run on the server? A task that was taken out of the schedule or got another time, and one that waits for the end of maintenance, look as if they did not start."
		}
		err = tell(ctx, tx, News{Again: len(before) > 0, Title: titleOf(isNew), Reason: list(wrong), Text: text})
	case len(after) == 0 && isWell: // and not only gone from the schedule
		err = tell(ctx, tx, News{Good: true, Title: "The scheduled tasks run again", Text: "None of them fails, and each has started when it had to."})
	}
	if err == nil {
		err = keepTold(ctx, tx, after)
	}
	if err != nil {
		return err
	}
	return tx.Commit()
}

func (t Task) trouble() string {
	switch {
	case !t.Missed.IsZero(): // also when it failed before: this is the newer news
		return missed
	case t.FailedRuns > 0:
		return failing
	}
	return ""
}

func (t Task) sentence(what string) string {
	if what == missed {
		return fmt.Sprintf("%s did not start at %s.", t.Name, t.Missed.Format("15:04 MST on 2 January"))
	}
	text := t.Name + " failed"
	if t.FailedRuns > 1 {
		text += fmt.Sprintf(" %d times in a row", t.FailedRuns)
	}
	if t.Error == "" {
		return text + "."
	}
	return text + ": " + strings.TrimRight(beginning(t.Error, 120), ". ") + "."
}

func titleOf(isNew map[string]bool) string {
	switch {
	case isNew[failing] && isNew[missed]:
		return "Scheduled tasks fail or did not start"
	case isNew[missed]:
		return "A scheduled task did not start"
	}
	return "A scheduled task failed"
}

func list(sentences []string) string {
	text := strings.Join(sentences[:min(maxListed, len(sentences))], " ") // a chat makes one line of it in any case
	if more := len(sentences) - maxListed; more > 0 {
		text += fmt.Sprintf(" And %d more.", more)
	}
	return text
}

func beginning(text string, letters int) string {
	if all := []rune(text); len(all) > letters {
		return string(all[:letters]) + "…"
	}
	return text
}

// told is what was wrong with each task when it was last told.
func (s *Schedule) told(ctx context.Context) (map[string]string, error) {
	var row []byte
	err := s.db.QueryRowContext(ctx, selectTask, keyTold).Scan(&row)
	if err != nil && !errors.Is(err, sql.ErrNoRows) {
		return nil, fmt.Errorf("read what was told about the scheduled tasks: %w", err)
	}
	told := map[string]string{}
	if err == nil && json.Unmarshal(row, &told) != nil {
		return map[string]string{}, nil // damaged: it is told once more
	}
	return told, nil
}

func keepTold(ctx context.Context, tx *sql.Tx, told map[string]string) error {
	if len(told) == 0 {
		_, err := tx.ExecContext(ctx, "DELETE FROM state WHERE key = ?", keyTold)
		return err
	}
	row, err := json.Marshal(told, json.Deterministic(true))
	if err != nil {
		return err
	}
	_, err = tx.ExecContext(ctx, upsertTask, keyTold, string(row))
	return err
}
