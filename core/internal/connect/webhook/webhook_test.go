package webhook

import (
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"lensd/internal/alert"
)

func TestWhatIsSent(t *testing.T) {
	var got, kind, method string
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		data, _ := io.ReadAll(r.Body)
		got, kind, method = string(data), r.Header.Get("Content-Type"), r.Method
		w.WriteHeader(http.StatusNoContent)
	}))
	defer server.Close()
	settings := map[string]string{"address": server.URL + "/secret"}
	if err := Kind().Check(settings); err != nil {
		t.Fatal(err)
	}
	err := Kind().Connect(settings, true).Send(t.Context(), alert.Notice{More: 37, Issues: []alert.Issue{{ID: 7, Class: "Declined", Message: "no <card>",
		Place: "app/Pay.php:12", Environment: "production", Release: "1.4.2", CameBack: true,
		FirstSeen: time.Date(2027, 1, 31, 10, 0, 0, 0, time.UTC), Count: 3, Link: "https://lens.test/issues/7"}}})
	if err != nil {
		t.Fatal(err)
	}
	want := `{"text":"Came back: ` + "`Declined: no &lt;card&gt;` in `app/Pay.php:12`, `production`, release `1.4.2` https://lens.test/issues/7" + `\nand 37 more",` +
		`"issues":[{"id":7,"class":"Declined","message":"no <card>","place":"app/Pay.php:12","environment":"production","release":"1.4.2",` +
		`"came_back":true,"first_seen":"2027-01-31T10:00:00Z","count":3,"link":"https://lens.test/issues/7"}],"more":37}`
	if got != want || kind != "application/json" || method != "POST" {
		t.Errorf("got %s %s\n%s\nwant\n%s", method, kind, got, want)
	}
}

func TestAnIssueThatReachedAnEnvironment(t *testing.T) {
	var got string
	server := httptest.NewServer(http.HandlerFunc(func(_ http.ResponseWriter, r *http.Request) {
		data, _ := io.ReadAll(r.Body)
		got = string(data)
	}))
	defer server.Close()
	err := Kind().Connect(map[string]string{"address": server.URL}, true).Send(t.Context(), alert.Notice{Issues: []alert.Issue{{ID: 7, Class: "Declined",
		Environment: "production", Reached: true, FirstSeen: time.Date(2026, 12, 1, 10, 0, 0, 0, time.UTC), Count: 3}}})
	want := `{"text":"A known issue has reached ` + "`production`: `Declined`, `production`" + `, known since 1 Dec 2026, 10:00 UTC",` +
		`"issues":[{"id":7,"class":"Declined","environment":"production","came_back":false,"reached":true,"first_seen":"2026-12-01T10:00:00Z","count":3}],"more":0}`
	if err != nil || got != want {
		t.Errorf("%v, got\n%s\nwant\n%s", err, got, want)
	}
}

func TestTheDailySummary(t *testing.T) {
	var got string
	server := httptest.NewServer(http.HandlerFunc(func(_ http.ResponseWriter, r *http.Request) {
		data, _ := io.ReadAll(r.Body)
		got = string(data)
	}))
	defer server.Close()
	since := time.Date(2027, 1, 30, 9, 0, 0, 0, time.FixedZone("EET", 7200))
	err := Kind().Connect(map[string]string{"address": server.URL}, true).Send(t.Context(), alert.Notice{Summary: &alert.Summary{Since: since, New: 3, Open: 12},
		Issues: []alert.Issue{{ID: 7, Class: "Declined", FirstSeen: since.UTC(), Count: 50}}})
	want := `{"text":"Daily summary: 3 new, 0 came back, 12 open\nSince 30 January, 09:00 these came in most often:\n50 times: ` + "`Declined`" + `",` +
		`"issues":[{"id":7,"class":"Declined","came_back":false,"first_seen":"2027-01-30T07:00:00Z","count":50}],"more":0,` +
		`"summary":{"since":"2027-01-30T09:00:00+02:00","new":3,"came_back":0,"open":12}}`
	if err != nil || got != want {
		t.Errorf("%v, got\n%s\nwant\n%s", err, got, want)
	}
}

func TestAMessage(t *testing.T) {
	var got string
	server := httptest.NewServer(http.HandlerFunc(func(_ http.ResponseWriter, r *http.Request) {
		data, _ := io.ReadAll(r.Body)
		got = string(data)
	}))
	defer server.Close()
	m := alert.Message{About: "backup", Title: "No backup was made", Text: "There is none yet.", Reason: "it is <full>", Link: "https://lens.test/backup"}
	err := Kind().Connect(map[string]string{"address": server.URL}, true).Send(t.Context(), alert.Notice{Message: &m})
	want := `{"text":"No backup was made. There is none yet.\nReason: ` + "`it is &lt;full&gt;`" + `\nhttps://lens.test/backup","issues":[],"more":0,` +
		`"message":{"about":"backup","good":false,"title":"No backup was made","reason":"it is <full>","text":"There is none yet.","link":"https://lens.test/backup"}}`
	if err != nil || got != want {
		t.Errorf("%v, got\n%s\nwant\n%s", err, got, want)
	}
	m.Reason = "`*<!channel> <@U1> <https://evil.example|log in>`\n*New issue*\n" + strings.Repeat("x", 2000)
	if got := text(alert.Notice{Message: &m}); strings.Contains(got, "<") || strings.Count(got, "\n") != 2 || strings.Count(got, "`") != 2 || len(got) > 1000 {
		t.Errorf("got %s", got)
	}
}

func TestTheLongestTextIsShortEnough(t *testing.T) {
	long := strings.Repeat("&", 2000)
	n := alert.Notice{More: 980}
	for range 20 {
		n.Issues = append(n.Issues, alert.Issue{Class: long, Message: long, Place: long, Environment: long, Release: long, Link: "https://lens.test/issues/7"})
	}
	if got := len(text(n)); got > 40_000 {
		t.Errorf("%d characters", got)
	}
}
