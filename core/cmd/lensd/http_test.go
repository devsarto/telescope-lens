package main

import (
	"io"
	"net/http"
	"os"
	"reflect"
	"regexp"
	"strings"
	"testing"
	"time"

	"lensd/internal/db"
	"lensd/internal/event"
	"lensd/internal/intake/sentry"
	"lensd/internal/issue"
)

const browserOrigin = "https://shop.example.com"

// forBrowsers is a lensd that browsers can send to.
type forBrowsers struct {
	*lensd
	url string
}

func startForBrowsers(t *testing.T, p place, more ...string) forBrowsers {
	t.Helper()
	l := start(t, p, append([]string{"-http-address", "127.0.0.1:0", "-http-keys", "other, " + browserKey, "-http-origins", browserOrigin}, more...)...)
	l.waitForLog(t, "listening for messages over HTTP")
	_, address, _ := strings.Cut(l.log.String(), "listening for messages over HTTP\" address=")
	return forBrowsers{l, "http://" + strings.Fields(address)[0] + "/api/1/envelope/?sentry_version=7&sentry_key=" + browserKey}
}

// post returns the status, 0 when there was no answer.
func (b forBrowsers) post(t *testing.T, text string) int {
	t.Helper()
	r, err := http.NewRequest("POST", b.url, strings.NewReader(text))
	if err != nil {
		t.Error(err)
		return 0
	}
	r.Header.Set("Origin", browserOrigin)
	answer, err := http.DefaultClient.Do(r)
	if err != nil {
		t.Error(err)
		return 0
	}
	_, _ = io.Copy(io.Discard, answer.Body)
	answer.Body.Close()
	return answer.StatusCode
}

func recordedError(t *testing.T) string {
	t.Helper()
	return recorded(t, "error")
}

func recorded(t *testing.T, name string) string {
	t.Helper()
	data, err := os.ReadFile("../../internal/intake/sentry/testdata/browser-" + name + ".envelope")
	if err != nil {
		t.Fatal(err)
	}
	return string(data)
}

var eventID = regexp.MustCompile(`"event_id":"[0-9a-f]{32}"`)

func withID(envelope, id string) string {
	return eventID.ReplaceAllString(envelope, `"event_id":"`+id+`"`)
}

// What was answered with 200 is stored, and is not counted again when the SDK sends it once more, also
// after a kill.
func TestBrowserErrorIsStoredOnce(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	b := startForBrowsers(t, p)
	text := recordedError(t)
	for range 2 {
		if got := b.post(t, text); got != 200 {
			t.Fatalf("status %d\n%s", got, b.log)
		}
	}
	b.kill(t)

	b = startForBrowsers(t, p)
	if got := b.post(t, text); got != 200 {
		t.Errorf("status %d", got)
	}
	b.waitFor(t, status{Stored: 1})
	if got := b.post(t, withID(text, newID(0, 1))); got != 200 {
		t.Errorf("status %d", got)
	}
	b.waitFor(t, status{Stored: 2})
	b.stop(t)
}

// Each is one issue, with the errors that led to it and the steps before it.
func TestBrowserErrorBecomesAnIssue(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	b := startForBrowsers(t, p)
	names := map[string]string{"Error": "error", "AggregateError": "aggregateerror"}
	for _, name := range names {
		if got := b.post(t, recorded(t, name)); got != 200 {
			t.Fatalf("status %d\n%s", got, b.log)
		}
	}
	b.waitFor(t, status{Stored: 2})
	b.stop(t)

	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	issues := issue.New(store, nil)
	list, err := issues.List(t.Context(), issue.Open, issue.Position{}, 10)
	if err != nil || len(list) != 2 {
		t.Fatalf("got %+v, %v", list, err)
	}
	for _, found := range list {
		// The clock is the test's: only the time an old message gets depends on it.
		sent, _, err := sentry.Read(strings.NewReader(recorded(t, names[found.Class])), time.Now())
		if err != nil {
			t.Fatal(err)
		}
		for _, failure := range sent.Errors {
			for i := range failure.Frames {
				failure.Frames[i].NoMap = event.NoMapThere // nobody gave lensd a map
				failure.Frames[i].OwnHost = false          // only for finding one, and not stored
			}
		}
		kept, err := issues.Occurrences(t.Context(), found.ID)
		if err != nil || len(kept) != 1 || found.Count != 1 {
			t.Fatalf("%+v: got %+v, %v", found, kept, err)
		}
		if len(sent.Timeline) == 0 || !reflect.DeepEqual(kept[0].Timeline, sent.Timeline) || !reflect.DeepEqual(kept[0].Errors, sent.Errors) {
			t.Errorf("%s: got %+v, want %+v", found.Class, kept[0], sent)
		}
	}
}

func TestBrowsersAreOffByDefault(t *testing.T) {
	t.Parallel()
	l := start(t, newPlace(t))
	l.waitFor(t, status{})
	if strings.Contains(l.log.String(), "over HTTP") {
		t.Errorf("it listens:\n%s", l.log)
	}
}
