package lensd

import (
	"encoding/json/v2"
	"os"
	"path/filepath"
	"testing"

	"lensd/internal/db"
	"lensd/internal/event"
)

// SQLite refuses JSON nested too deep, and one such row fails every query that looks inside data. It
// is tested here because event and db must not import each other.
func TestSQLiteReadsTheDeepestMessage(t *testing.T) {
	line, err := os.ReadFile("../protocol/valid/input-deepest.json")
	if err != nil {
		t.Fatal(err)
	}
	e, err := event.Parse(line)
	if err != nil {
		t.Fatal(err)
	}
	if e.Input == nil {
		t.Fatal("the input was dropped")
	}
	data, err := json.Marshal(e)
	if err != nil {
		t.Fatal(err)
	}

	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	if _, err := store.Exec("INSERT INTO events (kind, message_id, time, data) VALUES ('request', ?, ?, ?)", e.ID, e.Time, string(data)); err != nil {
		t.Fatal(err)
	}
	var name string
	if err := store.QueryRow("SELECT data->>'name' FROM events").Scan(&name); err != nil {
		t.Fatal(err)
	}
	if name != e.Name {
		t.Errorf("got %q, want %q", name, e.Name)
	}
}
