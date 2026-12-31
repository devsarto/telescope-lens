package main

import (
	"io"
	"net/http"
	"os"
	"regexp"
	"strings"
	"testing"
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
	data, err := os.ReadFile("../../internal/intake/sentry/testdata/browser-error.envelope")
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

func TestBrowsersAreOffByDefault(t *testing.T) {
	t.Parallel()
	l := start(t, newPlace(t))
	l.waitFor(t, status{})
	if strings.Contains(l.log.String(), "over HTTP") {
		t.Errorf("it listens:\n%s", l.log)
	}
}
