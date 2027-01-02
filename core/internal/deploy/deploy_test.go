package deploy

import (
	"cmp"
	"database/sql"
	"errors"
	"fmt"
	"math/rand/v2"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
)

const minute = int64(60_000)

// told is a history made of messages such as "A 0", which is a version and a minute.
func told(messages ...string) (h history) {
	for _, m := range messages {
		var name string
		var at int64
		if _, err := fmt.Sscan(m, &name, &at); err != nil {
			panic(err)
		}
		h.add(Version{Release: name}, at*minute)
	}
	return h
}

func (h history) String() string {
	var all []string
	for _, s := range h {
		all = append(all, fmt.Sprintf("%s %d-%d", s.Release, s.From/minute, s.To/minute))
	}
	return strings.Join(all, ", ")
}

func TestHistory(t *testing.T) {
	for name, c := range map[string]struct{ messages, want string }{
		"one version":                     {"A 0,A 1,A 20,A 21", "A 0-20"},
		"a deploy":                        {"A 0,A 30,B 31,B 50", "A 0-30, B 31-50"},
		"a quiet night is no deploy":      {"A 0,A 900", "A 0-900"},
		"two servers, minutes apart":      {"A 0,B 20,A 21,B 22,A 30,B 36,A 40", "A 0-40, B 20-36"},
		"a rollback":                      {"A 0,B 100,B 200,A 210", "A 0-0, B 100-200, A 210-210"},
		"a rollback, and then the fix":    {"A 0,B 100,A 210,C 300", "A 0-0, B 100-100, A 210-210, C 300-300"},
		"a worker with the old code":      {"A 0,B 20,A 50,B 51,A 100,B 101,A 150", "A 0-150, B 20-101"},
		"a late one of the version":       {"A 30,A 0", "A 0-30"},
		"a late one of the one before":    {"A 0,B 100,A 50", "A 0-50, B 100-100"},
		"late, and never heard of before": {"B 100,A 50", "A 50-50, B 100-100"},
		"late, from before a rollback":    {"A 300,B 200,A 100", "A 100-100, B 200-200, A 300-300"},
	} {
		if got := told(strings.Split(c.messages, ",")...).String(); got != c.want {
			t.Errorf("%s: got %s, want %s", name, got, c.want)
		}
	}
}

func TestAround(t *testing.T) {
	for name, c := range map[string]struct{ messages, asked, this, before string }{
		"a deploy":                   {"A 0,B 100", "B 110", "B 100-100", "A 0-0"},
		"the first one":              {"A 0,B 100", "A 50", "A 0-0", ""},
		"one that never ran":         {"A 0", "X 50", "", ""},
		"before the rollback":        {"A 0,B 100,A 200", "B 150", "B 100-100", "A 0-0"},
		"after the rollback":         {"A 0,B 100,A 200", "A 250", "A 200-200", "B 100-100"},
		"the first time":             {"A 0,B 100,A 200", "A 50", "A 0-0", ""},
		"the error came first":       {"A 0,B 100", "B 99", "B 100-100", "A 0-0"},
		"not the one that came next": {"A 0,B 100,C 101", "B 102", "B 100-100", "A 0-0"},
		"a rollback within the hour": {"A 0,A 49,B 50,B 66,A 71,A 87,C 101", "C 102", "C 101-101", "A 0-87"},
		"one that ran for a moment":  {"A 0,A 49,B 50,C 60", "C 61", "C 60-60", "B 50-50, A 0-49"},
		"a cron on an old server":    {"A 0,B 50,B 300,A 301,B 302,B 330,C 331", "C 332", "C 331-331", "B 50-330"},
		"two servers, both deployed": {"A 0,B 50,A 51,B 65,A 66,C 70,A 71,C 72", "C 73", "C 70-70", "A 0-71, B 50-65"},
		"two, and one for longer":    {"A 0,B 20,A 21,C 30,B 90,A 91", "C 95", "C 30-30", "A 0-21, B 20-20"},
		"a little after the error":   {"A 0,B 100", "B 86", "B 100-100", "A 0-0"},
		"long after the error":       {"A 0,B 100", "B 50", "", ""},
	} {
		var name2 string
		var at int64
		fmt.Sscan(c.asked, &name2, &at)
		got := told(strings.Split(c.messages, ",")...).around(Version{Release: name2}, at*minute)
		text := func(s *Stretch) string {
			if s == nil {
				return ""
			}
			return history{*s}.String()
		}
		if before := history(got.Before).String(); text(got.This) != c.this || before != c.before {
			t.Errorf("%s: got %q and before it %q, want %q and %q", name, text(got.This), before, c.this, c.before)
		}
		if got.This != nil && !slices.Contains(got.Near, *got.This) {
			t.Errorf("%s: %v does not have %v", name, got.Near, got.This)
		}
	}
}

// Random deploys to two servers that are minutes apart, rollbacks, and an old queue worker that is not restarted: what
// really sent the last message before a version began is always among those that are named, and mostly it is the only one.
func TestWhatReallyRanBefore(t *testing.T) {
	asked, sure := 0, 0 // where there is one server and no worker: nothing is unsure then
	for seed := range uint64(2000) {
		random := rand.New(rand.NewPCG(seed, 2))
		type message struct {
			version string
			at      int64
		}
		var all []message
		lag := [3]int64{0, random.Int64N(10), random.Int64N(200)} // of each server, in minutes
		const deploys = 7
		starts, versions := []int64{0}, []int{0} // of each deploy: a version can be there for a few minutes only
		for n := range deploys {
			versions = append(versions, n+1)
			if n > 0 && random.IntN(3) == 0 {
				versions[n+1] = versions[n-1]
			}
			starts = append(starts, starts[len(starts)-1]+(17+random.Int64N(90))*minute)
		}
		isPlain := seed%4 == 0
		for server, late := range lag {
			if server > 0 && isPlain {
				break
			}
			pause := 1 + random.Int64N(10*minute)
			for at := random.Int64N(pause); at < starts[deploys]; at += 1 + random.Int64N(2*pause) {
				deploy := int64(-1)
				for _, start := range starts {
					if start == 0 || start+late*minute <= at {
						deploy++
					}
				}
				all = append(all, message{version: string(rune('A' + versions[deploy])), at: at})
			}
		}
		slices.SortFunc(all, func(a, b message) int { return cmp.Compare(a.at, b.at) })
		var h history
		for i, m := range all {
			h.add(Version{Release: m.version}, m.at)
			if i == 0 || all[i-1].version == m.version {
				continue
			}
			got := h.around(Version{Release: m.version}, m.at)
			really, when, lastOf := "", int64(0), map[string]int64{}
			for _, other := range slices.Backward(all[:i]) {
				if other.version == m.version || other.at >= got.This.From {
					continue
				}
				if really == "" {
					really, when = other.version, other.at
				}
				if lastOf[other.version] == 0 {
					lastOf[other.version] = other.at
				}
				if other.at < when-2*step {
					break
				}
			}
			if really == "" {
				continue
			}
			for _, s := range got.Before {
				if isPlain && got.Before[0].To <= got.This.From && lastOf[s.Release] < when-2*step {
					t.Fatalf("seed %d: before %s it says %s, which had ended long before %s, in %s", seed, m.version, s.Release, really, h)
				}
			}
			if isPlain {
				asked++
				if len(got.Before) == 1 {
					sure++
				}
			}
			if !slices.ContainsFunc(got.Before, func(s Stretch) bool { return s.Release == really }) {
				t.Fatalf("seed %d: before %s it says %s, and it was %s, in %s", seed, m.version, history(got.Before), really, h)
			}
		}
	}
	t.Logf("sure %d times of %d", sure, asked)
	if asked < 500 || sure < asked*9/10 {
		t.Errorf("sure only %d times of %d", sure, asked)
	}
}

// Whatever comes in whatever order, the list stays in order and within its limit.
func TestHistoryOfAnything(t *testing.T) {
	for seed := range uint64(200) {
		random := rand.New(rand.NewPCG(seed, 1))
		var h history
		for range 500 {
			v, at := Version{Release: string(rune('A' + random.IntN(8)))}, random.Int64N(20_000*minute)
			h.add(v, at)
		}
		last := int64(-1)
		for _, s := range h {
			if s.From < last || s.To < s.From {
				t.Fatalf("seed %d: %s", seed, h)
			}
			last = s.From
		}
		if len(h) > maxStretches {
			t.Fatalf("seed %d: %d stretches", seed, len(h))
		}
	}
}

func opened(t *testing.T) *sql.DB {
	t.Helper()
	store, err := db.Open(filepath.Join(t.TempDir(), "lens.sqlite"))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { store.Close() })
	return store
}

// stored is how many rows a batch wrote.
func stored(t *testing.T, d *Deploys, batch ...event.Event) (rows int) {
	t.Helper()
	tx, err := d.db.BeginTx(t.Context(), nil)
	if err != nil {
		t.Fatal(err)
	}
	defer tx.Rollback()
	var before, after int
	if err := tx.QueryRow("SELECT total_changes()").Scan(&before); err != nil {
		t.Fatal(err)
	}
	if err := d.Process(t.Context(), tx, batch); err != nil {
		t.Fatal(err)
	}
	if err := tx.QueryRow("SELECT total_changes()").Scan(&after); err != nil {
		t.Fatal(err)
	}
	if err := tx.Commit(); err != nil {
		t.Fatal(err)
	}
	return after - before
}

var (
	now    = time.Date(2027, 1, 1, 12, 0, 0, 0, time.UTC)
	one    = strings.Repeat("1", 40)
	two    = strings.Repeat("2", 40)
	inProd = func(commit string, after time.Duration) event.Event {
		return event.Event{Kind: event.Request, Time: now.Add(after).UnixMilli(), App: event.App{Commit: commit, Environment: "production"}}
	}
)

func deploysAt(t *testing.T, at time.Time) *Deploys {
	d := New(opened(t))
	d.now = func() time.Time { return at }
	return d
}

func TestNothingIsWrittenWhenNothingIsNew(t *testing.T) {
	d := deploysAt(t, now.Add(time.Hour))
	for _, c := range []struct {
		after time.Duration
		hash  string
		want  int
	}{{0, one, 1}, {time.Second, one, 0}, {14 * time.Minute, one, 0}, {15 * time.Minute, one, 1}, {16 * time.Minute, one, 0}, {17 * time.Minute, two, 1}, {18 * time.Minute, one, 1}, {19 * time.Minute, one, 0}, {20 * time.Minute, two, 0}} {
		if rows := stored(t, d, inProd(c.hash, c.after), inProd(c.hash, c.after)); rows != c.want {
			t.Errorf("%s after %s: wrote %d rows, want %d", c.hash[:1], c.after, rows, c.want)
		}
	}
}

func TestWhatCounts(t *testing.T) {
	d := deploysAt(t, now)
	stranger := inProd(two, 0)
	stranger.Kind = event.Failure
	nothing := inProd("", 0)
	if rows := stored(t, d, stranger, nothing); rows != 0 {
		t.Errorf("an error on its own, or a message without a version, wrote %d rows", rows)
	}
	ahead, other := inProd(one, 9*time.Hour), inProd(two, -time.Minute)
	other.App.Environment = "PRODUCTION"
	stored(t, d, other, ahead) // the clock of the server is nine hours ahead
	got, err := d.Around(t.Context(), "Production", Version{Commit: one}, now)
	if err != nil || got.This == nil || got.This.From != now.UnixMilli() || len(got.Before) != 1 || got.Before[0].Commit != two {
		t.Errorf("%+v %v", got, err)
	}
	if v := VersionOf(event.App{Release: one}); v != (Version{Commit: one}) {
		t.Errorf("a release that is a commit: %+v", v)
	}
}

func TestEnvironmentsHaveALimit(t *testing.T) {
	d := deploysAt(t, now.Add(time.Hour))
	in := func(n int, after time.Duration) event.Event {
		e := inProd(one, after)
		e.App.Environment = fmt.Sprint("branch-", n)
		return e
	}
	for n := range maxEnvironments {
		stored(t, d, in(n, time.Duration(n)*time.Second))
	}
	stored(t, d, in(5, 20*time.Minute)) // one is heard of again, and no other goes for it
	count := func() (n int) {
		if err := d.db.QueryRow("SELECT count(*) FROM state WHERE key GLOB ?", keyEnvironment+"*").Scan(&n); err != nil {
			t.Fatal(err)
		}
		return n
	}
	if n := count(); n != maxEnvironments {
		t.Errorf("%d environments, want %d", n, maxEnvironments)
	}
	stored(t, d, in(maxEnvironments, 30*time.Minute))
	for n, want := range map[int]bool{0: false, 1: true, 5: true, maxEnvironments: true} {
		got, err := d.Around(t.Context(), fmt.Sprint("branch-", n), Version{Commit: one}, now.Add(time.Hour))
		if err != nil || (got.This != nil) != want {
			t.Errorf("branch-%d is there: %t, want %t, %v", n, got.This != nil, want, err)
		}
	}
	if n := count(); n != maxEnvironments {
		t.Errorf("%d environments, want %d", n, maxEnvironments)
	}
}

func TestBeginnings(t *testing.T) {
	d := deploysAt(t, now)
	note := func(issue int64, b Beginning) {
		t.Helper()
		tx, err := d.db.Begin()
		if err != nil {
			t.Fatal(err)
		}
		defer tx.Rollback()
		if err := d.NoteIssue(t.Context(), tx, issue, b); err != nil {
			t.Fatal(err)
		}
		if err := tx.Commit(); err != nil {
			t.Fatal(err)
		}
	}
	first, back := Beginning{Version{Commit: one}, "production", 5, false, false}, Beginning{Version{two, "1.4"}, "staging", 9, true, true}
	note(7, first)
	if got, noted, err := d.Began(t.Context(), 7); got != first || !noted || err != nil {
		t.Errorf("%+v %t %v", got, noted, err)
	}
	note(7, back)
	if got, _, _ := d.Began(t.Context(), 7); got != back {
		t.Errorf("%+v", got)
	}
	ahead := first
	ahead.At = now.Add(5 * time.Hour).UnixMilli()
	note(7, ahead)
	if got, _, _ := d.Began(t.Context(), 7); got.At != now.UnixMilli() {
		t.Errorf("a clock that is ahead: %+v", got)
	}
	if _, noted, err := d.Began(t.Context(), 8); noted || err != nil {
		t.Errorf("one from before: %t %v", noted, err)
	}
	note(7+maxIssues, first)
	if _, noted, _ := d.Began(t.Context(), 7); noted {
		t.Error("the oldest is still there")
	}
}

// What a batch wrote can be undone, and the next one must not take it for written.
func TestATransactionThatIsUndone(t *testing.T) {
	d := deploysAt(t, now.Add(time.Hour))
	stored(t, d, inProd(one, 0))
	tx, err := d.db.Begin()
	if err != nil {
		t.Fatal(err)
	}
	for range 2 { // the second one finds it there
		if err := d.Process(t.Context(), tx, []event.Event{inProd(two, time.Minute)}); err != nil {
			t.Fatal(err)
		}
	}
	if err := tx.Rollback(); err != nil {
		t.Fatal(err)
	}
	if rows := stored(t, d, inProd(two, time.Minute)); rows != 1 {
		t.Errorf("wrote %d rows, want 1", rows)
	}
}

// A value that somebody changed by hand does not stop the messages.
func TestDamagedValue(t *testing.T) {
	d := deploysAt(t, now)
	if _, err := d.db.Exec(upsertValue, keyOf("production"), `[{"from":"x"`); err != nil {
		t.Fatal(err)
	}
	stored(t, d, inProd(one, 0))
	if got, err := d.Around(t.Context(), "production", Version{Commit: one}, now); err != nil || got.This == nil {
		t.Errorf("%+v %v", got, err)
	}
}

// What it costs to note the version of each message: batches as the pipeline has them, of one that is known.
func BenchmarkProcess(b *testing.B) {
	store, err := db.Open(filepath.Join(b.TempDir(), "lens.sqlite"))
	if err != nil {
		b.Fatal(err)
	}
	defer store.Close()
	d := New(store)
	d.now = func() time.Time { return now.Add(time.Hour) }
	for _, size := range []int{1, 100} {
		b.Run(fmt.Sprint("batch of ", size), func(b *testing.B) {
			batch := slices.Repeat([]event.Event{inProd(one, 0)}, size)
			tx, err := store.Begin()
			if err != nil {
				b.Fatal(err)
			}
			defer tx.Rollback()
			for n := range maxStretches {
				if err := d.Process(b.Context(), tx, []event.Event{inProd(fmt.Sprintf("%040x", n), time.Duration(-n)*time.Hour)}); err != nil {
					b.Fatal(err)
				}
			}
			if err := errors.Join(d.Process(b.Context(), tx, batch), tx.Commit()); err != nil {
				b.Fatal(err)
			}
			if tx, err = store.Begin(); err != nil {
				b.Fatal(err)
			}
			defer tx.Rollback()
			for b.Loop() {
				if err := d.Process(b.Context(), tx, batch); err != nil {
					b.Fatal(err)
				}
			}
		})
	}
}
