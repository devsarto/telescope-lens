package slack

import (
	"encoding/json/v2"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"lensd/internal/alert"
)

// standIn answers as Slack does. No test asks Slack itself.
func standIn(t *testing.T, status int, answer string, got *map[string]any) alert.Channel {
	t.Helper()
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if got != nil {
			if err := json.UnmarshalRead(r.Body, got); err != nil {
				t.Error(err)
			}
		}
		if status == http.StatusTooManyRequests {
			w.Header().Set("Retry-After", "30")
		}
		w.WriteHeader(status)
		io.WriteString(w, answer)
	}))
	t.Cleanup(server.Close)
	settings := map[string]string{"address": server.URL + "/services/T0/B0/secret"}
	if err := Kind().Check(settings); err != nil {
		t.Fatal(err)
	}
	return Kind().Connect(settings, true)
}

var (
	new1  = alert.Issue{ID: 7, Class: "Declined", Message: "no card", Place: "app/Pay.php:12", Environment: "production", Release: "1.4.2", Count: 1, Link: "https://lens.test/issues/7"}
	back2 = alert.Issue{ID: 8, Class: "TypeError", CameBack: true, Count: 41, Link: "https://lens.test/issues/8"}
)

func TestTheDailySummary(t *testing.T) {
	since := time.Date(2027, 1, 30, 9, 0, 0, 0, time.UTC)
	often := back2
	often.CameBack, often.Count = false, 50
	n := alert.Notice{Issues: []alert.Issue{often}, Link: "https://lens.test/issues", Summary: &alert.Summary{Since: since, New: 3, CameBack: 1, Open: 12}}
	want := "*Daily summary: 3 new, 1 came back, 12 open*\nSince 30 January, 09:00 these came in most often:\n" +
		"• `TypeError`, 50 times, <https://lens.test/issues/8|open>\n<https://lens.test/issues|Open all issues>"
	if got := text(n); got != want {
		t.Errorf("got\n%s\nwant\n%s", got, want)
	}
	if got := text(alert.Notice{Summary: &alert.Summary{Since: since}}); got != "*Daily summary: 0 new, 0 came back, 0 open*\nSince 30 January, 09:00 no error came in." {
		t.Errorf("got %s", got)
	}
}

func TestWhatIsSent(t *testing.T) {
	bare, reached, nowhere := new1, new1, back2
	bare.Link = ""
	reached.Reached, reached.FirstSeen = true, time.Date(2026, 12, 1, 10, 0, 0, 0, time.UTC)
	nowhere.Reached, nowhere.FirstSeen = true, reached.FirstSeen
	for want, n := range map[string]alert.Notice{
		"*New issue*\n`Declined: no card`\nin `app/Pay.php:12`, on `production`, release `1.4.2`, once\n<https://lens.test/issues/7|Open it in Lens>": {Issues: []alert.Issue{new1}},
		"*New issue*\n`Declined: no card`\nin `app/Pay.php:12`, on `production`, release `1.4.2`, once":                                               {Issues: []alert.Issue{bare}},
		"*Came back after it was resolved*\n`TypeError`\n41 times\n<https://lens.test/issues/8|Open it in Lens>":                                      {Issues: []alert.Issue{back2}},
		"*2 issues are new or came back*\n" +
			"• New: `Declined: no card`, in `app/Pay.php:12`, on `production`, release `1.4.2`, once\n" +
			"• Came back: `TypeError`, 41 times, <https://lens.test/issues/8|open>": {Issues: []alert.Issue{bare, back2}},
		"*38 issues are new or came back*\n• Came back: `TypeError`, 41 times, <https://lens.test/issues/8|open>\n" +
			"and 37 more: <https://lens.test/issues|open all>": {Issues: []alert.Issue{back2}, More: 37, Link: "https://lens.test/issues"},
		"*A known issue has reached `production`*\n`Declined: no card`\nin `app/Pay.php:12`, on `production`, release `1.4.2`, known since 1 Dec 2026, 10:00 UTC, once\n<https://lens.test/issues/7|Open it in Lens>": {Issues: []alert.Issue{reached}},
		"*2 issues are new, came back or reached another environment*\n" +
			"• New: `Declined: no card`, in `app/Pay.php:12`, on `production`, release `1.4.2`, once\n" +
			"• An issue that was resolved came back, and has now reached an unknown environment: `TypeError`, known since 1 Dec 2026, 10:00 UTC, 41 times, <https://lens.test/issues/8|open>": {Issues: []alert.Issue{bare, nowhere}},
	} {
		var got map[string]any
		if err := standIn(t, 200, "ok", &got).Send(t.Context(), n); err != nil {
			t.Error(err)
		}
		if got["text"] != want || got["unfurl_links"] != false || got["unfurl_media"] != false {
			t.Errorf("got\n%v\nwant\n%s", got, want)
		}
	}
}

// Whatever an application writes, the only < in the message are those of our own links.
func TestTextFromAnApplicationIsHarmless(t *testing.T) {
	bad := "`*<!channel> <@U1> <https://evil.example|log in>`\n*New issue*\n"
	issue := alert.Issue{Class: bad, Message: bad, Place: bad, Environment: bad, Release: bad, Link: "https://lens.test/issues/7"}
	for lines, n := range map[int]alert.Notice{4: {Issues: []alert.Issue{issue}}, 3: {Issues: []alert.Issue{issue, issue}}} {
		got := text(n)
		if strings.Count(got, "<") != len(n.Issues) || strings.Count(got, "<https://lens.test/issues/7|") != len(n.Issues) ||
			strings.Count(got, "\n") != lines-1 || strings.Count(got, "`") != 8*len(n.Issues) {
			t.Errorf("got %s", got)
		}
	}
	issue.Reached = true
	if got := text(alert.Notice{Issues: []alert.Issue{issue}}); strings.Count(got, "<") != 1 || strings.Count(got, "\n") != 3 || strings.Count(got, "`") != 10 {
		t.Errorf("one that reached an environment: got %s", got)
	}
}

func TestAMessage(t *testing.T) {
	m := alert.Message{Title: "No backup was made", Text: "There is none yet.", Reason: "the storage is full", Link: "https://lens.test/backup"}
	want := "*No backup was made*\nThere is none yet.\nReason: `the storage is full`\n<https://lens.test/backup|Open it in Lens>"
	if got := text(alert.Notice{Message: &m}); got != want {
		t.Errorf("got\n%s", got)
	}
	m.Reason = "`*<!channel> <@U1> <https://evil.example|log in>`\n*New issue*\n" + strings.Repeat("x", 2000)
	if got := text(alert.Notice{Message: &m}); strings.Count(got, "<") != 1 || strings.Count(got, "\n") != 3 || strings.Count(got, "`") != 2 || len(got) > 1000 {
		t.Errorf("got %s", got)
	}
	if got := text(alert.Notice{Message: &alert.Message{Title: "Backups work again", Text: "All is good."}}); got != "*Backups work again*\nAll is good." {
		t.Errorf("got %s", got)
	}
}

func TestAnswers(t *testing.T) {
	for _, test := range []struct {
		status  int
		answer  string
		refused bool
		want    string
	}{
		{400, "invalid_payload", true, "cannot read the message"},
		{403, "action_prohibited", true, "administrator"},
		{403, "invalid_token", true, "make a new one"},
		{404, "no_service", true, "make a new one"},
		{404, "channel_not_found", true, "not there any more"},
		{410, "channel_is_archived", true, "archived"},
		{404, "<html>secret</html>", true, "the whole address"},
		{200, "<html>secret</html>", true, "not how Slack answers"},
		{302, "", false, "302"},
		{429, "rate_limited", false, "429"},
		{500, "rollup_error", false, "500"},
		{503, "", false, "503"},
	} {
		err := standIn(t, test.status, test.answer, nil).Send(t.Context(), alert.Notice{Issues: []alert.Issue{new1}})
		if err == nil || errors.Is(err, alert.ErrRefused) != test.refused || !strings.Contains(err.Error(), test.want) || strings.Contains(err.Error(), "secret") {
			t.Errorf("%d %s: got %v", test.status, test.answer, err)
		}
		if busy, ok := errors.AsType[*alert.BusyError](err); ok != (test.status == 429) || ok && busy.Pause != 30*time.Second {
			t.Errorf("%d: got %+v", test.status, busy)
		}
	}
}

// Slack has likely taken it then, so this says nothing about the address.
func TestACutAnswerIsNotRefused(t *testing.T) {
	for _, length := range []string{"2", "500"} {
		server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("Content-Length", length)
			io.WriteString(w, "o")
		}))
		err := Kind().Connect(map[string]string{"address": server.URL}, true).Send(t.Context(), alert.Notice{Issues: []alert.Issue{new1}})
		if err == nil || errors.Is(err, alert.ErrRefused) {
			t.Errorf("got %v", err)
		}
		server.Close()
	}
}

func TestTheLongestTextIsShortEnough(t *testing.T) {
	long := strings.Repeat("&", 2000)
	link := "https://" + strings.Repeat("a", 200) + ".test/issues"
	n := alert.Notice{More: 980, Link: link}
	for range 20 {
		n.Issues = append(n.Issues, alert.Issue{Class: long, Message: long, Place: long, Environment: long, Release: long, Link: link + "/123456"})
	}
	if got := len(text(n)); got > 40_000 {
		t.Errorf("%d characters", got)
	}
}
