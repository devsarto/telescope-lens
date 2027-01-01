package backup

import (
	"context"
	"fmt"
	"net/http"
	"os"
	"slices"
	"strings"
	"testing"
	"time"
)

// Two servers are set up while the folder is empty, so nothing is wrong with it yet. They have different recovery keys.
func TestTwoLensInOneFolder(t *testing.T) {
	t.Parallel()
	x, y := nightly(t, at4), setUpEmpty(t)
	y.server = x.server
	y.at("2027-01-04 12:00")
	y.set()
	y.plan(Plan{At: "04:00", Zone: "UTC", Keep: 1})
	for day := 5; day < 8; day++ {
		if n := x.night(fmt.Sprintf("2027-01-%02d 04:00", day)); n != 1 {
			t.Errorf("the first made %d", n)
		}
		if n := y.night(fmt.Sprintf("2027-01-%02d 04:01", day)); n != 0 {
			t.Errorf("the second made %d in the folder of the first", n)
		}
	}
	if n := len(x.server.Files()); n != 3 {
		t.Errorf("there is %v", x.server.Files())
	}
	if s := y.state(); !strings.Contains(s.Reason, "folder of its own") || s.Failed.IsZero() {
		t.Errorf("the page has %+v", s)
	}
	place := placeOf(x.server)
	place.Folder = "staging"
	if _, err := y.Set(t.Context(), place); err != nil {
		t.Fatal(err)
	}
	if x.night("2027-01-08 04:00") != 1 || y.night("2027-01-08 04:00") != 1 {
		t.Error("with a folder for each they do not both make one")
	}
}

// Both make their first one at the same moment, and then the second has the newest: it goes on, and leaves the other's.
func TestTwoFirstCopiesAtOnce(t *testing.T) {
	t.Parallel()
	x, y := nightly(t, at4), setUpEmpty(t)
	y.server = x.server
	y.at("2027-01-04 12:00")
	y.set()
	y.plan(Plan{At: "04:00", Zone: "UTC", Keep: 1})
	x.server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		if r.Method == "PUT" { // while the first is sent
			x.server.SetBefore(nil)
			y.night("2027-01-05 04:01")
		}
		return false
	})
	x.night("2027-01-05 04:00")
	first := x.state().Good.Name
	if first == "" || y.state().Good.Name == "" {
		t.Fatalf("there is %v", x.server.Files())
	}
	y.night("2027-01-06 04:00")
	if x.server.File("lens/"+first) == nil || !strings.Contains(y.state().NotDeleted, "clone of this server") {
		t.Errorf("there is %v, and the page has %+v", x.server.Files(), y.state())
	}
}

// clone is another server with the database and the key file of x.
func (x *test) clone() *test {
	x.Helper()
	y := setUpEmpty(x.T)
	y.server = x.server
	key, err := os.ReadFile(x.key.Path)
	if err == nil {
		err = os.WriteFile(y.key.Path, key, 0o600)
	}
	if err != nil {
		x.Fatal(err)
	}
	rows, err := x.store.Query("SELECT key, value FROM state WHERE " + ofBackup)
	if err != nil {
		x.Fatal(err)
	}
	defer rows.Close()
	for rows.Next() {
		var key, value any
		if err := rows.Scan(&key, &value); err != nil {
			x.Fatal(err)
		}
		y.exec("INSERT INTO state VALUES (?, ?)", key, value)
	}
	return y
}

// A clone has the same recovery key and the same folder. Nobody has told it that it is one.
func TestAClone(t *testing.T) {
	t.Parallel()
	for name, minutes := range map[string][2]int{"the clone is first": {1, 0}, "the clone is second": {0, 1}} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			x := nightly(t, Plan{At: "04:00", Zone: "UTC", Keep: 5})
			x.full(5)
			night := func(y *test, day, minute int) {
				y.night(moment(t, "2027-01-01 04:00").AddDate(0, 0, day).Add(time.Duration(minute) * time.Minute).Format("2006-01-02 15:04"))
			}
			for day := 4; day < 12; day++ {
				night(x, day, 0)
			}
			before := x.server.Files()
			y := x.clone()
			for day := 12; day < 30; day++ {
				for minute := range 2 {
					if minute == minutes[0] {
						night(x, day, minute)
					}
					if minute == minutes[1] {
						night(y, day, minute)
					}
				}
			}
			if gone := x.missing(before); len(gone) > 1 { // in the first night the other one cannot be seen yet
				t.Errorf("%d of %d copies from before are gone", len(gone), len(before))
			}
			if n := len(x.server.Files()); n < len(before)+2*18-1 {
				t.Errorf("there are only %d copies", n)
			}
			for _, one := range []*test{x, y} {
				if s := one.state(); !strings.Contains(s.NotDeleted, "clone of this server") || !s.Failed.IsZero() {
					t.Errorf("the page has %+v", s)
				}
			}
			// The clone gets a folder of its own.
			for day := 30; day < 33; day++ {
				night(x, day, 0)
			}
			if s := x.state(); s.NotDeleted != "" || len(s.Copies) != 5 {
				t.Errorf("without the clone there are %d, and %q", len(s.Copies), s.NotDeleted)
			}
		})
	}
}

// The number in a restored database can be an old one, or the server was away for long.
func TestARestoredServerKeepsWhatIsThere(t *testing.T) {
	t.Parallel()
	for name, goOn := range map[string]func(x *test) error{
		"go on": func(x *test) error { return x.GoOn(t.Context()) },
		"set": func(x *test) error {
			_, err := x.Set(t.Context(), placeOf(x.server))
			return err
		},
	} {
		x := nightly(t, Plan{At: "04:00", Zone: "UTC", Keep: 14})
		good := "lens/" + x.now().Name
		file := x.server.File(good)
		ours, _ := x.full(54)
		x.server.SetFile(ours[53], file)
		if err := HoldBack(t.Context(), x.store); err != nil {
			t.Fatal(err)
		}
		if err := goOn(x); err != nil {
			t.Fatal(name, err)
		}
		x.night("2027-01-05 04:00")
		if gone := x.missing(append(ours, good)); len(gone) > 1 {
			t.Errorf("%s: %d are gone", name, len(gone))
		}
		if s := x.state(); s.Plan.Keep < 55 || s.Plan.KeepAll || s.Plan.At != "04:00" {
			t.Errorf("%s: the page has %+v", name, s.Plan)
		}
		x.plan(Plan{At: "04:00", Zone: "UTC", Keep: 14}) // now somebody was told how many go
		x.night("2027-01-06 04:00")
		if n := len(x.state().Copies); n != 14 {
			t.Errorf("%s: %d are left", name, n)
		}
	}
}

func TestStoppedWhileItDeletes(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	ours, _ := x.full(10)
	ctx, stop := context.WithCancel(t.Context())
	x.server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
		if r.Method == "DELETE" && strings.HasSuffix(r.URL.Path, ours[3]) {
			stop()
			<-r.Context().Done()
			return true
		}
		return false
	})
	x.at("2027-01-05 04:00")
	_ = x.step(ctx)
	x.server.SetBefore(nil)
	if s, gone := x.state(), x.missing(ours); len(gone) != 3 || s.Deleted != 3 || !slices.Equal(gone, ours[:3]) || len(s.DeletedNames) != 3 {
		t.Errorf("%d are gone, and the page has %d", len(gone), s.Deleted)
	}
}
