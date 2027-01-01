package backup

import (
	"bytes"
	"encoding/xml"
	"fmt"
	"io"
	"log/slog"
	"math/rand/v2"
	"net/http"
	"slices"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"lensd/internal/s3/s3test"
)

func TestWhichAreOld(t *testing.T) {
	days := func(text string) (copies []Copy) {
		for name := range strings.FieldsSeq(text) {
			at, err := time.Parse("060102", name)
			if err != nil {
				t.Fatal(err)
			}
			copies = append(copies, Copy{Name: name, Time: at})
		}
		return copies
	}
	for _, test := range []struct {
		there, made string
		keep        int
		want        string
	}{
		{"270101 270102 270103 270104", "270104", 2, "270101 270102"},
		{"270101 270102 270103 270104", "270104", 4, ""},
		{"270101 270102 270103 270104", "270104", 9, ""},
		{"270101 270102", "270102", 1, "270101"},
		{"270102", "270102", 1, ""},
		{"270101 270102 400101", "270102", 1, "270101"},        // the one from the future stays
		{"270101 270102 400101 400102", "270102", 2, ""},       // and is not counted
		{"010101 270101 270102", "010101", 1, ""},              // the clock is years back
		{"270101 270102 270103 400101", "400101", 3, "270101"}, // or ahead: then one goes, as in any night
	} {
		if got := strings.Join(namesOf(old(days(test.there), days(test.made)[0], test.keep)), " "); got != test.want {
			t.Errorf("%+v: got %q", test, got)
		}
	}
}

// full is a folder with so many copies, one each night until 4 January 2027, and with files of others between them.
func (x *test) full(copies int) (ours, others []string) {
	x.Helper()
	for n := range copies {
		name := newName(moment(x.T, "2027-01-04 04:00").AddDate(0, 0, n-copies+1))
		ours = append(ours, "lens/"+name)
		others = append(others, "lens/"+name+".txt", "lens/old-"+name, "lens/"+strings.ToUpper(name), "other/"+name, "lens/more/"+name,
			"lens/"+strings.Replace(name, ".backup", ".backup.part", 1), fmt.Sprintf("lens/lensd-2020%04dT040000Z.backup", n))
	}
	for _, name := range slices.Concat(ours, others) {
		x.server.SetFile(name, []byte("x"))
	}
	return ours, others
}

func (x *test) missing(files []string) (gone []string) {
	there := x.server.Files()
	for _, file := range files {
		if !slices.Contains(there, file) {
			gone = append(gone, file)
		}
	}
	return gone
}

func TestTheOldestOf200Go(t *testing.T) {
	t.Parallel()
	x := nightly(t, Plan{At: "04:00", Zone: "UTC", Keep: 14})
	x.server.Page = 50
	ours, others := x.full(200)
	log := &strings.Builder{}
	x.Log = slog.New(slog.NewTextHandler(log, nil))
	x.at("2027-01-04 13:00")
	go x.List(t.Context()) // somebody reads it at the same time
	copies, err := x.List(t.Context())
	if err != nil || len(copies) != 200 {
		t.Fatalf("listed %d, %v", len(copies), err)
	}
	x.saw(copies)
	if n := x.state().WouldGo(14, x.clock()); n != 187 {
		t.Errorf("it is said that %d go", n)
	}
	if n := x.night("2027-01-05 04:00"); n != 1 {
		t.Fatalf("%d were made\n%s", n, log)
	}
	if gone := x.missing(ours); !slices.Equal(gone, ours[:187]) {
		t.Errorf("%d are gone, want the 187 oldest", len(gone))
	}
	if gone := x.missing(others); len(gone) > 0 {
		t.Errorf("files of others are gone: %v", gone)
	}
	if s := x.state(); s.Deleted != 187 || len(s.DeletedNames) != mostNames || "lens/"+s.DeletedNames[0] != ours[0] || s.NotDeleted != "" || len(s.Copies) != 14 {
		t.Errorf("the page has %d %d %q, and %d copies", s.Deleted, len(s.DeletedNames), s.NotDeleted, len(s.Copies))
	}
	if !strings.Contains(log.String(), "count=187") || !strings.Contains(log.String(), strings.TrimPrefix(ours[0], "lens/")) {
		t.Errorf("the log has\n%s", log)
	}
}

// Nothing may go when it is not sure which copies there are, or whether the new one is good.
func TestNothingIsDeleted(t *testing.T) {
	t.Parallel()
	isList := func(r *http.Request) bool { return r.URL.Query().Get("list-type") == "2" }
	isPage := func(r *http.Request) bool { return isList(r) && r.URL.Query().Has("continuation-token") }
	answer := func(which func(*http.Request) bool, text string) func(*test) {
		return func(x *test) {
			x.server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
				if which(r) {
					fmt.Fprint(w, text)
				}
				return which(r)
			})
		}
	}
	for name, test := range map[string]struct {
		fault    func(x *test)
		wantMade bool
		want     string
	}{
		"a page of the list is refused": {func(x *test) { x.refuse(403, "AccessDenied", isPage) }, false, ""},
		"only after the copy was sent": {func(x *test) {
			var sent atomic.Bool
			x.server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
				if r.Method == "PUT" {
					sent.Store(true)
				}
				if sent.Load() && isPage(r) {
					s3test.Refuse(w, 500, "InternalError")
					return true
				}
				return false
			})
		}, true, "500"},
		"a page is cut": {answer(isPage, "<ListBucketResult><Contents><Key>lens/"), false, ""},
		"it says that there is more, and not where": {func(x *test) {
			answer(isList, "<ListBucketResult><IsTruncated>true</IsTruncated></ListBucketResult>")(x)
		}, false, ""},
		"the same page for ever": {answer(isList, "<ListBucketResult><IsTruncated>true</IsTruncated><NextContinuationToken>a</NextContinuationToken></ListBucketResult>"), false, ""},
		"the new copy is not in the list": {func(x *test) {
			var list bytes.Buffer // as it was before
			fmt.Fprint(&list, "<ListBucketResult>")
			for _, file := range x.server.Files() {
				fmt.Fprint(&list, "<Contents><Key>")
				_ = xml.EscapeText(&list, []byte(file))
				fmt.Fprint(&list, "</Key><Size>1</Size></Contents>")
			}
			answer(isList, list.String()+"</ListBucketResult>")(x)
		}, true, "does not list the copy"},
		"the new copy is another file there": {func(x *test) {
			x.server.SetKeep(func(data []byte, etag string) ([]byte, string) {
				data = bytes.Clone(data)
				data[len(data)/2] ^= 1
				return data, `"abc"`
			})
		}, false, ""},
		"the new copy cannot be checked": {func(x *test) { x.refuse(403, "AccessDenied", func(r *http.Request) bool { return r.Method == "HEAD" }) }, false, ""},
		"it cannot be sent":              {func(x *test) { x.refuse(507, "QuotaExceeded", func(r *http.Request) bool { return r.Method == "PUT" }) }, false, ""},
		"no number was chosen":           {func(x *test) { x.exec("DELETE FROM state WHERE key = 'backup.plan'"); x.Ask() }, true, ""},
		"the number is damaged": {func(x *test) {
			x.exec(`UPDATE state SET value = '{"at":"04:00","zone":"UTC","keep":0}' WHERE key = 'backup.plan'`)
			x.Ask()
		}, true, ""},
	} {
		t.Run(name, func(t *testing.T) {
			t.Parallel()
			x := nightly(t, at4)
			x.server.Page = 7
			ours, others := x.full(20)
			test.fault(x)
			x.at("2027-01-05 04:00")
			if err := x.step(t.Context()); err != nil {
				t.Fatal(err)
			}
			if gone := x.missing(append(ours, others...)); len(gone) > 0 {
				t.Errorf("gone: %v", gone)
			}
			s := x.state()
			if (s.Good.Name != "") != test.wantMade || (s.Reason == "") != test.wantMade || !strings.Contains(s.NotDeleted, test.want) || (test.want == "") != (s.NotDeleted == "") || s.Deleted != 0 {
				t.Errorf("the page has %+v", s)
			}
		})
	}
}

// What cannot be deleted stays, is said, and goes the next time.
func TestDeletingThatDoesNotWork(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	ours, _ := x.full(10) // 8 go
	var deleted atomic.Int64
	isCopy := func(r *http.Request) bool {
		return r.Method == "DELETE" && strings.Contains(r.URL.Path, "/"+nameBegin+"20")
	}
	x.refuse(403, "AccessDenied", func(r *http.Request) bool {
		return isCopy(r) && deleted.Add(1) > 3
	})
	if n := x.night("2027-01-05 04:00"); n != 1 {
		t.Fatalf("%d were made", n)
	}
	if s := x.state(); s.Deleted != 3 || len(s.DeletedNames) != 3 || !strings.Contains(s.NotDeleted, "does not allow deleting") || !s.Failed.IsZero() {
		t.Errorf("the page has %+v", s)
	}
	if gone := x.missing(ours); !slices.Equal(gone, ours[:3]) {
		t.Errorf("gone: %v", gone)
	}
	// One that only says that it did it.
	x.server.SetBefore(func(w http.ResponseWriter, r *http.Request) bool {
		if isCopy(r) {
			w.WriteHeader(204)
		}
		return isCopy(r)
	})
	x.night("2027-01-06 04:00")
	if s := x.state(); !strings.Contains(s.NotDeleted, "still lists") {
		t.Errorf("the page has %+v", s)
	}
	x.server.SetBefore(nil)
	x.night("2027-01-07 04:00")
	if s := x.state(); s.NotDeleted != "" || len(x.missing(ours)) != 10 || len(s.Copies) != 3 {
		t.Errorf("the page has %+v", s)
	}
}

// Files that nobody knows to be good take no place of one that is, and go only after the next good one.
func TestCopiesThatWereNeverChecked(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	for day := 5; day <= 7; day++ {
		x.night(fmt.Sprintf("2027-01-%02d 04:00", day))
	}
	good := x.server.Files()
	x.refuse(403, "AccessDenied", func(r *http.Request) bool { return r.Method == "HEAD" })
	for _, at := range []string{"04:00", "04:10", "04:40", "05:40", "07:40"} {
		x.night("2027-01-08 " + at)
	}
	s := x.state()
	if len(s.Unchecked) != 5 || len(x.missing(good)) != 0 || len(x.server.Files()) != 8 {
		t.Errorf("%d are not checked, and there is %v", len(s.Unchecked), x.server.Files())
	}
	x.server.SetBefore(nil)
	x.night("2027-01-09 04:00")
	if s := x.state(); len(s.Copies) != 3 || len(x.missing(good)) != 1 || len(s.Unchecked) != 5 && len(s.Unchecked) != 0 {
		t.Errorf("afterwards there is %v", x.server.Files())
	}
	x.night("2027-01-10 04:00")
	if s := x.state(); len(s.Copies) != 3 || len(s.Unchecked) != 0 {
		t.Errorf("%v are not checked, and there is %v", s.Unchecked, x.server.Files())
	}
}

// The line breaks somewhere, each time at another request, and lensd is stopped with it. Whatever is left, the last good
// copy is there, and a good night puts all in order.
func TestCutAtAnyRequest(t *testing.T) {
	t.Parallel()
	x := nightly(t, at4)
	x.full(6)
	day := moment(t, "2027-01-05 04:00")
	for range 40 {
		var left atomic.Int64
		left.Store(rand.Int64N(14))
		x.server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
			if left.Add(-1) < 0 {
				_, _ = io.Copy(io.Discard, r.Body)
				s3test.Cut()
			}
			return false
		})
		x.night(day.Format("2006-01-02 15:04"))
		if s := x.state(); s.Good.Name != "" && x.server.File("lens/"+s.Good.Name) == nil {
			t.Fatalf("the last good copy is gone after %v", day)
		}
		day = day.AddDate(0, 0, 1)
	}
	x.server.SetBefore(nil)
	for range 2 {
		x.night(day.Format("2006-01-02 15:04"))
		day = day.AddDate(0, 0, 1)
	}
	if s := x.state(); len(s.Copies) != 3 || len(s.Unchecked) != 0 || x.server.Unfinished() != 0 || s.Reason != "" || s.NotDeleted != "" {
		t.Errorf("in the end there is %+v", s)
	}
}

// Nobody was told that copies go which are in a folder already.
func TestSetKeepsWhatIsThere(t *testing.T) {
	t.Parallel()
	x := setUpEmpty(t)
	x.set()
	x.now()
	good := x.server.File("lens/" + x.state().Good.Name)
	for n := range 30 {
		x.server.SetFile("lens/"+newName(time.Now().AddDate(0, 0, -n)), good)
		x.server.SetFile("other/"+newName(time.Now().AddDate(0, 0, -n)), good)
	}
	x.plan(at4)
	done, err := x.Set(t.Context(), placeOf(x.server)) // the same folder: the number was chosen for it
	if err != nil || done.Plan.Keep != 3 || done.Plan.At != "04:00" || done.Copies != 31 {
		t.Errorf("got %+v %v", done, err)
	}
	place := placeOf(x.server)
	place.Folder = "other"
	if done, err = x.Set(t.Context(), place); err != nil || done.Plan.Keep != 30 || done.Plan.At != "04:00" {
		t.Errorf("another folder: got %+v %v", done, err)
	}
	if s := x.state(); s.Good.Name != "" {
		t.Errorf("the page says that %v is the last good copy here", s.Good)
	}
	x.exec("DELETE FROM state WHERE key = 'backup.plan'") // as an older lensd has it
	if done, err = x.Set(t.Context(), place); err != nil || done.Plan.Keep != 30 || done.Plan.At != defaultAt {
		t.Errorf("without a plan: got %+v %v", done, err)
	}
}

// A restored server does nothing in the folder of the old one until somebody has said so.
func TestARestoredServerWaits(t *testing.T) {
	t.Parallel()
	for name, decide := range map[string]func(x *test) error{
		"go on": func(x *test) error { return x.GoOn(t.Context()) },
		"the same folder entered again": func(x *test) error {
			_, err := x.Set(t.Context(), placeOf(x.server))
			return err
		},
	} {
		x := nightly(t, at4)
		x.night("2027-01-05 04:00")
		if err := HoldBack(t.Context(), x.store); err != nil {
			t.Fatal(err)
		}
		files := x.server.Files()
		x.server.SetBefore(func(_ http.ResponseWriter, r *http.Request) bool {
			if r.Method != "GET" && r.Method != "HEAD" {
				t.Errorf("%s: %s %s", name, r.Method, r.URL)
			}
			return false
		})
		x.Ask()
		for day := 6; day < 9; day++ {
			x.night(fmt.Sprintf("2027-01-%02d 04:00", day))
		}
		if _, err := x.Now(t.Context()); err != ErrRestored {
			t.Errorf("%s: got %v", name, err)
		}
		if s := x.state(); !s.Restored || s.Good.Name != "" || !s.Next.IsZero() || !slices.Equal(files, x.server.Files()) {
			t.Errorf("%s: the page has %+v", name, s)
		}
		x.server.SetBefore(nil)
		if err := decide(x); err != nil {
			t.Fatal(err)
		}
		if x.night("2027-01-09 04:00") != 1 || x.state().Restored {
			t.Errorf("%s: no copy was made afterwards", name)
		}
	}
	// One without a storage has nothing to wait for.
	x := setUpEmpty(t)
	if err := HoldBack(t.Context(), x.store); err != nil {
		t.Fatal(err)
	}
	if held, err := isRestored(t.Context(), x.store); held || err != nil {
		t.Errorf("held %v %v", held, err)
	}
}

// Who can log in to the dashboard must not get into the network behind it, by an address that is entered there.
func TestThePageReachesNothingNear(t *testing.T) {
	t.Parallel()
	x := setUpEmpty(t)
	var asked atomic.Int64
	x.server.SetBefore(func(http.ResponseWriter, *http.Request) bool { asked.Add(1); return false })
	_, err := x.SetFromPage(t.Context(), placeOf(x.server))
	if err == nil || !strings.Contains(err.Error(), "lensd backup set") || asked.Load() != 0 {
		t.Errorf("asked %d times, and got %v", asked.Load(), err)
	}
	x.set() // with the command
	if _, err := x.SetFromPage(t.Context(), placeOf(x.server)); err != nil {
		t.Errorf("the address of the command is refused: %v", err)
	}
	x.now()
	place := placeOf(x.server)
	place.Address = strings.Replace(place.Address, "127.0.0.1", "localhost", 1)
	if _, err := x.SetFromPage(t.Context(), place); err == nil {
		t.Error("another near address was taken")
	}
}
