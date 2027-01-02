package metric

import (
	"testing"

	"lensd/internal/event"
)

func TestMerge(t *testing.T) {
	m, store := setUp(t)
	process(t, m, run(event.Job, "a", 0, 10, event.OK), run(event.Job, "b", 0, 30, event.Failed), run(event.Job, "b", 1, 7, event.OK))
	tx, err := store.Begin()
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	if err := Merge(t.Context(), tx, "job", "b", "a"); err != nil {
		t.Fatal(err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
	var names, count, failed int
	var longest float64
	if err := store.QueryRow("SELECT count(DISTINCT key), sum(count), sum(failed), max(max_ms) FROM metrics WHERE kind = 'job'").Scan(&names, &count, &failed, &longest); err != nil || names != 1 || count != 3 || failed != 1 || longest != 30 {
		t.Errorf("%d names, %d, %d failed, %v ms %v", names, count, failed, longest, err)
	}
}
