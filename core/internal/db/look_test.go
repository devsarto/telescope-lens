package db

import (
	"database/sql"
	"fmt"
	"path/filepath"
	"testing"
	"time"
)

func TestWords(t *testing.T) {
	for _, test := range []struct {
		looked string
		texts  []string
		want   bool
	}{
		{"", []string{"a"}, true},
		{"  card   DECLINED ", []string{"The card was declined"}, true},
		{"declined card", []string{"Declined", "the card"}, true}, // in any order and any text
		{"card stolen", []string{"The card was declined"}, false},
		{"100%", []string{"100 of them"}, false},
		{"100%", []string{"at 100% now"}, true},
		{"order_id", []string{"orderXid"}, false},
		{"ÜBER straße", []string{"über die STRAßE"}, true},
		{"ab", []string{"a", "b"}, false}, // not across two texts
		{"فاتورة", []string{"لا توجد فاتورة"}, true},
		{"a\x00b", []string{"ab"}, false},
	} {
		if got := NewWords(test.looked).In(test.texts...); got != test.want {
			t.Errorf("%q in %q: %v", test.looked, test.texts, got)
		}
	}
}

func TestLook(t *testing.T) {
	store, err := Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	// The rows are 1 to 10, and those that can be divided by three match.
	look := func(stop Stop) string {
		t.Helper()
		l, err := Look(t.Context(), store, stop, func(rows *sql.Rows) (n int, matches bool, err error) {
			err = rows.Scan(&n)
			return n, n%3 == 0, err
		}, "WITH n (i) AS (VALUES (1) UNION ALL SELECT i + 1 FROM n WHERE i < ?) SELECT i FROM n LIMIT ?", 10)
		if err != nil {
			t.Fatal(err)
		}
		return fmt.Sprintf("%v older %d looked %d cut %v", l.List, l.Older, l.Looked, l.Cut)
	}
	for _, test := range []struct {
		stop Stop
		want string
	}{
		{Stop{5, 100, time.Hour}, "[3 6 9] older 0 looked 10 cut false"},
		{Stop{3, 10, time.Hour}, "[3 6 9] older 0 looked 10 cut false"},
		{Stop{2, 100, time.Hour}, "[3 6] older 6 looked 8 cut false"},
		{Stop{5, 7, time.Hour}, "[3 6] older 7 looked 7 cut true"},
		{Stop{5, 100, 0}, "[] older 1 looked 1 cut true"}, // no time, but one row all the same
	} {
		if got := look(test.stop); got != test.want {
			t.Errorf("%+v: got %s, want %s", test.stop, got, test.want)
		}
	}
}
