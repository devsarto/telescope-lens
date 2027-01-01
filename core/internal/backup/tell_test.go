package backup

import (
	"context"
	"database/sql"
	"errors"
	"fmt"
	"net/http"
	"os"
	"slices"
	"strings"
	"testing"
	"time"

	"lensd/internal/s3/s3test"
)

// listen notes the day of each news.
func (x *test) listen() *[]string {
	var heard []string
	x.Tell = func(_ context.Context, _ *sql.Tx, n News) error {
		what := "bad"
		if n.Good {
			what = "good"
		}
		heard = append(heard, x.clock().UTC().Format("2 15:04 ")+what)
		return nil
	}
	return &heard
}

// through looks each 10 minutes of a night and each hour of a day, and begins as another lensd each time.
func (x *test) through(from, to string) {
	x.Helper()
	for now := moment(x.T, from); now.Before(moment(x.T, to)); {
		x.live = newLive()
		x.night(now.Format("2006-01-02 15:04"))
		if h := now.UTC().Hour(); h >= 4 && h < 8 {
			now = now.Add(10 * time.Minute)
		} else {
			now = now.Truncate(time.Hour).Add(time.Hour)
		}
	}
}

func wantHeard(t *testing.T, heard *[]string, want ...string) {
	t.Helper()
	if !slices.Equal(*heard, want) {
		t.Errorf("heard %q, want %q", *heard, want)
	}
	*heard = nil
}

// The storage is dead for more than two weeks of a month.
func TestAMonthWithFailures(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	heard := x.listen()
	x.through("2027-01-04 13:00", "2027-01-08 00:00")
	wantHeard(t, heard) // all is good
	dead := func(http.ResponseWriter, *http.Request) bool { s3test.Cut(); return true }
	x.server.SetBefore(dead)
	x.through("2027-01-08 00:00", "2027-01-08 07:40")
	wantHeard(t, heard) // it is still tried
	x.through("2027-01-08 07:40", "2027-01-25 00:00")
	wantHeard(t, heard, "8 07:40 bad", "15 07:40 bad", "22 07:40 bad")
	x.server.SetBefore(nil)
	x.through("2027-01-25 00:00", "2027-01-30 00:00")
	wantHeard(t, heard, "25 04:00 good")

	// A try that fails and works later in the same night is nobody's trouble.
	x.server.SetBefore(dead)
	x.through("2027-01-30 00:00", "2027-01-30 05:00")
	x.server.SetBefore(nil)
	x.through("2027-01-30 05:00", "2027-01-31 00:00")
	wantHeard(t, heard)
}

// No try has failed, and there is no copy all the same.
func TestNoCopyForDays(t *testing.T) {
	t.Parallel()
	for name, test := range map[string]struct {
		begin func(x *test)
		want  []string
	}{
		"lensd was ended during each try": {func(x *test) {
			for day := 5; day < 9; day++ {
				night := moment(x.T, fmt.Sprintf("2027-01-%02d 04:00", day))
				if err := x.noteTry(x.Context(), night, 1, night); err != nil {
					x.Fatal(err)
				}
			}
			x.server.SetBefore(func(http.ResponseWriter, *http.Request) bool { return false })
			unlock, err := x.lock() // and another one holds it up now
			if err != nil {
				x.Fatal(err)
			}
			x.Cleanup(unlock)
		}, []string{"7 12:00 bad", "14 12:00 bad"}},
		"the plan is damaged": {func(x *test) { x.exec("UPDATE state SET value = 'x' WHERE key = 'backup.plan'") }, []string{"7 12:00 bad", "14 12:00 bad"}},
		"the key file is gone": {func(x *test) {
			x.exec("UPDATE state SET value = json_set(value, '$.secrets', 'AAAA') WHERE key = 'backup.storage'")
		}, []string{"5 07:40 bad", "12 07:40 bad"}},
		"nobody wants one":            {func(x *test) { x.plan(Plan{Keep: 3}) }, nil},
		"the storage was removed":     {func(x *test) { x.exec("DELETE FROM state WHERE " + ofBackup) }, nil},
		"somebody makes them by hand": {func(x *test) { x.plan(Plan{Keep: 3}); x.now() }, nil},
		"it is restored and nobody has said more": {func(x *test) {
			if err := HoldBack(x.Context(), x.store); err != nil {
				x.Fatal(err)
			}
			x.exec("UPDATE state SET value = ? WHERE key = 'backup.restored'", moment(x.T, "2027-01-06 12:00").UnixMilli()) // it has a clock of its own
		}, []string{"9 12:00 bad", "16 12:00 bad"}},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			x := nightly(t, at4)
			heard := x.listen()
			test.begin(x)
			x.through("2027-01-04 12:00", "2027-01-18 00:00")
			wantHeard(t, heard, test.want...)
		})
	}
}

func TestWhatIsToldWithAWrongClock(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	heard := x.listen()
	x.through("2027-01-05 03:00", "2027-01-06 03:00")
	x.through("2040-06-01 05:00", "2040-06-01 06:00")
	x.through("2027-01-06 03:30", "2027-01-08 00:00")
	x.through("2001-06-01 05:00", "2001-06-01 06:00")
	x.through("2027-01-08 00:00", "2027-01-10 00:00")
	wantHeard(t, heard) // there was always a good copy

	x.refuse(503, "SlowDown", func(*http.Request) bool { return true })
	x.through("2027-01-10 00:00", "2027-01-11 00:00")
	wantHeard(t, heard, "10 07:40 bad")
	x.through("2040-06-01 05:00", "2040-06-02 03:00")
	x.through("2027-01-11 00:00", "2027-01-13 00:00")
	wantHeard(t, heard, "1 05:00 bad", "11 07:40 bad") // once for each jump, and not more
	x.server.SetBefore(nil)
	x.through("2027-01-13 00:00", "2027-01-14 00:00")
	if !slices.Equal(*heard, []string{"13 00:00 good"}) && !slices.Equal(*heard, []string{"13 04:00 good"}) {
		t.Errorf("heard %q", *heard)
	}

	// It was told on a day that is far ahead, and works on the right one.
	*heard = nil
	x.refuse(503, "SlowDown", func(*http.Request) bool { return true })
	x.through("2040-07-01 04:00", "2040-07-01 05:00")
	x.server.SetBefore(nil)
	x.through("2027-01-14 03:00", "2027-01-15 00:00")
	if len(*heard) != 2 || (*heard)[0] != "1 04:00 bad" || !strings.HasSuffix((*heard)[1], "good") {
		t.Errorf("heard %q", *heard)
	}
}

// The key file is there and cannot be read, so each step fails before a try begins. A link to itself does that for root too.
func TestNoTryCanBegin(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	var heard []News
	x.Tell = func(_ context.Context, _ *sql.Tx, n News) error { heard = append(heard, n); return nil }
	x.through("2027-01-05 00:00", "2027-01-06 00:00")
	if err := errors.Join(os.Rename(x.key.Path, x.key.Path+".away"), os.Symlink(x.key.Path, x.key.Path)); err != nil {
		t.Fatal(err)
	}
	for now := moment(t, "2027-01-06 04:00"); now.Before(moment(t, "2027-01-17 00:00")); now = now.Add(4 * time.Hour) {
		x.at(now.Format("2006-01-02 15:04"))
		if err := x.step(t.Context()); err == nil {
			t.Fatal("the log says nothing")
		}
	}
	if len(heard) != 2 || heard[0].Again || !heard[1].Again || !strings.Contains(heard[0].Reason, "no copy can be begun: the key for secrets cannot be read: ") ||
		!strings.Contains(heard[0].Text, "everything since then is lost") {
		t.Errorf("heard %+v", heard)
	}
	if err := os.Rename(x.key.Path+".away", x.key.Path); err != nil {
		t.Fatal(err)
	}
	x.through("2027-01-17 00:00", "2027-01-18 00:00")
	if len(heard) != 3 || !heard[2].Good {
		t.Errorf("heard %+v", heard)
	}
}

// What was told and that it was told are written together.
func TestTellingThatDoesNotWork(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	x.refuse(503, "SlowDown", func(*http.Request) bool { return true })
	tries := 0
	x.Tell = func(ctx context.Context, tx *sql.Tx, n News) error {
		if _, err := tx.ExecContext(ctx, "INSERT INTO state VALUES ('heard', ?)", n.Reason); err != nil {
			return err
		}
		if tries++; tries < 3 {
			return errors.New("the disk is full")
		}
		return nil
	}
	for _, at := range []string{"04:00", "04:10", "04:40", "05:40", "07:40", "07:41", "07:42", "07:43"} {
		x.at("2027-01-05 " + at)
		if err := x.step(t.Context()); (err != nil) != (at == "07:40" || at == "07:41") {
			t.Errorf("%s: got %v", at, err)
		}
	}
	if tries != 3 {
		t.Errorf("it was told %d times", tries)
	}
}

// A storage can say anything. What people read are words of our own.
func TestTheReasonHasNothingOfTheStorage(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	var news News
	x.Tell = func(_ context.Context, _ *sql.Tx, n News) error { news = n; return nil }
	x.server.SetBefore(func(w http.ResponseWriter, _ *http.Request) bool {
		w.WriteHeader(403)
		fmt.Fprintf(w, "<Error><Code>AccessDenied</Code><Message>&lt;https://evil.test|log in&gt; %s %s</Message></Error>", s3test.Secret, strings.Repeat("x", 9000))
		return true
	})
	x.through("2027-01-05 04:00", "2027-01-05 08:00")
	if news.Title != "No backup was made" || !strings.Contains(news.Reason, "right to list") || strings.Contains(fmt.Sprint(news), s3test.Secret) || strings.Contains(fmt.Sprint(news), "evil") {
		t.Errorf("told %+v", news)
	}
	if !strings.Contains(news.Text, "no good copy of its database yet. If this server is lost now") {
		t.Errorf("told %+v", news)
	}
}
