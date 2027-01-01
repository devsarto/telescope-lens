package main

import (
	"fmt"
	"log/slog"
	"math/rand/v2"
	"regexp"
	"strings"
	"testing"
	"time"

	"lensd/internal/alert"
	"lensd/internal/db"
)

// setRules changes them as the dashboard does, while lensd runs.
func (p place) setRules(t *testing.T, id string, rules alert.Rules) {
	t.Helper()
	store, err := db.Open(p.database)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()
	alerts := alert.New(store, slog.New(slog.DiscardHandler), alert.Settings{Database: p.database, Kinds: kinds(), Numbers: numbers})
	if err := alerts.SetRules(t.Context(), id, rules); err != nil {
		t.Fatal(err)
	}
}

// quietNow are quiet hours that began an hour ago and end in some hours, whatever the time is.
func quietNow() alert.Rules {
	now := time.Now().UTC()
	return alert.Rules{Quiet: alert.QuietHours{From: now.Add(-time.Hour).Format("15:04"), To: now.Add(5 * time.Hour).Format("15:04")}, Zone: "UTC"}
}

// What was noted in quiet hours is there after each kill, and comes as one notice.
func TestKilledInQuietHours(t *testing.T) {
	t.Parallel()
	const rounds = 20
	p, h := newPlace(t), &hook{}
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	id := p.connect(t, "webhook", "hook", h.serve(t))
	rules := quietNow()
	rules.Environments = []string{"production"}
	p.setRules(t, id, rules)
	for round := range rounds {
		p.putError(t, newID(0, round), fmt.Sprint("Error", round))
		if round%2 == 0 {
			time.Sleep(time.Duration(rand.IntN(100_000)) * time.Microsecond)
		} else {
			l.waitFor(t, status{Stored: int64(round + 1)})
		}
		l.kill(t)
		l = start(t, p)
	}
	elsewhere := strings.Replace(message(newID(1, 0)), `"production"`, `"staging"`, 1)
	if err := p.put(inboxFile, "\n"+strings.Replace(elsewhere, "RuntimeException", "Elsewhere", 1)+"\n"); err != nil {
		t.Fatal(err)
	}
	l.waitFor(t, status{Stored: rounds + 1})
	l.waitForPage(t, "alerts_waiting", float64(rounds))
	if out, err := lensdConnection(p, "", "list"); err != nil || !strings.Contains(out, "in the environment production or an unknown one, but not from") {
		t.Errorf("got %v %s", err, out)
	}
	if got := h.notices(); len(got) != 0 {
		t.Errorf("sent in quiet hours: %+v", got)
	}
	if out, err := lensdConnection(p, "", "try", id); err != nil || !strings.Contains(out, "Quiet hours are on until") || len(h.notices()) != 1 {
		t.Errorf("a test: got %v %s", err, out)
	}

	p.setRules(t, id, alert.Rules{})
	l.waitForPage(t, "alerts_sent", float64(rounds))
	got := h.notices()
	if len(got) != 2 || len(got[1].Issues) != rounds || got[1].More != 0 {
		t.Errorf("got %+v", got)
	}
	l.stop(t)
}

// The server takes one of two receivers.
func TestAReceiverThatIsRefusedIsNamed(t *testing.T) {
	t.Parallel()
	p := newPlace(t)
	port, mails := serveMail(t)
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	settings := []string{"127.0.0.1", port, "none", "", "", "lens@example.com", "team@example.com, gone@example.com"}
	id := p.connect(t, "mail", "Team", strings.Join(settings, "\n"))
	const missed = "the mail server did not take it for gone@example.com (550 5.1.1)"
	if out, err := lensdConnection(p, "", "try", id); err == nil || !strings.Contains(out, "it took the made-up issue, but not for everybody: "+missed) || len(mails) != 1 {
		t.Errorf("got %v %s", err, out)
	}
	p.putError(t, newID(0, 0), "First")
	l.waitForPage(t, "alerts_sent", 1.0)
	l.waitForLog(t, missed)
	l.stop(t)
	if len(mails) != 2 {
		t.Errorf("%d mails", len(mails))
	}
}

// putOldError leaves an error that happened three days ago.
func (p place) putOldError(t *testing.T, id, class string) {
	t.Helper()
	at := regexp.MustCompile(`"time":\d+`)
	old := fmt.Sprintf(`"time":%d`, time.Now().Add(-72*time.Hour).UnixMilli())
	if err := p.put(inboxFile, "\n"+at.ReplaceAllString(strings.Replace(message(id), "RuntimeException", class, 1), old)+"\n"); err != nil {
		t.Fatal(err)
	}
}

// The numbers of a summary are there after each kill, and it comes when its hour was missed. What is stored now happened
// three days ago, as when lensd did not run: it counts from when it is stored.
func TestTheDailySummary(t *testing.T) {
	t.Parallel()
	const rounds = 10
	p, h := newPlace(t), &hook{}
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	id := p.connect(t, "webhook", "hook", h.serve(t))
	p.putError(t, newID(1, 0), "Before")
	l.waitForPage(t, "alerts_sent", 1.0)
	p.setRules(t, id, alert.Rules{Environments: []string{"none"}, Summary: "09:00", Zone: "UTC"})
	for round := range rounds {
		p.putOldError(t, newID(0, round), fmt.Sprint("Error", round%4))
		if round%2 == 0 {
			time.Sleep(time.Duration(rand.IntN(100_000)) * time.Microsecond)
		} else {
			l.waitFor(t, status{Stored: int64(round + 2)})
		}
		l.kill(t)
		l = start(t, p)
	}
	l.waitFor(t, status{Stored: rounds + 1})
	l.kill(t)
	p.change(t, "UPDATE state SET value = json_set(value, '$.done', 1000) WHERE key LIKE 'alert.summary.%'") // in 1970
	l = start(t, p)
	got := h.waitForNotices(t, l, 2)[1]
	if got.Summary.New != 4 || got.Summary.Open != 5 || len(got.Issues) != 4 || got.Issues[0].Class != "Error1" || got.Issues[0].Count != 3 {
		t.Errorf("got %+v", got)
	}
	l.stop(t)
	if len(h.notices()) != 2 {
		t.Errorf("got %+v", h.notices())
	}
}
