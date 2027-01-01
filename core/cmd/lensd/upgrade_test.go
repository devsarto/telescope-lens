package main

import (
	"fmt"
	"os"
	"testing"
	"time"

	"lensd/internal/alert"
	"lensd/internal/db"
)

// version1 was made by a lensd that did not note the environments of an issue. It has WasOnBoth, WasOnStaging,
// WasResolved (on production) and WasUnknown, each from errorIn.
const version1 = "testdata/version1.sqlite"

func errorIn(n int, class, environment string) string {
	return fmt.Sprintf(`{"v":1,"id":"%s","kind":"error","time":%d,"app":{"release":"1.4.2","environment":"%s","sdk":{"name":"lens-test","version":"1"}},`+
		`"errors":[{"class":"%s","message":"no card","frames":[{"file":"app/Pay.php","line":12,"function":"pay","in_app":true}]}]}`,
		newID(0, n), time.Now().UnixMilli(), environment, class)
}

// On the day of the upgrade everybody would be told of all issues as new on production, if Lens guessed where they happened.
// One that was resolved and comes back is like any other from then on.
func TestAnUpgradeTellsNothingOfOldIssues(t *testing.T) {
	t.Parallel()
	p, h := newPlace(t), &hook{}
	data, err := os.ReadFile(version1)
	if err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(p.database, data, 0o600); err != nil {
		t.Fatal(err)
	}
	l := start(t, p)
	l.waitForLog(t, "lensd started")
	id := p.connect(t, "webhook", "hook", h.serve(t))
	rules := quietNow() // so that all of it comes as one notice
	rules.Environments = []string{"production"}
	p.setRules(t, id, rules)

	stored := l.page(t)["stored"].(float64)
	for n, e := range []struct{ class, environment string }{
		{"WasOnBoth", "production"}, {"WasOnStaging", "production"}, {"WasUnknown", "production"}, {"WasResolved", "staging"}, {"WasResolved", "production"},
		{"Fresh", "staging"}, {"Fresh", "production"}, {"Fresh", "production"},
	} {
		if err := p.put(inboxFile, "\n"+errorIn(n, e.class, e.environment)+"\n"); err != nil {
			t.Fatal(err)
		}
		l.waitForPage(t, "stored", stored+float64(n+1)) // each in a batch of its own
	}
	l.waitForPage(t, "alerts_waiting", 2.0)
	p.setRules(t, id, alert.Rules{Environments: rules.Environments})
	got := h.waitForNotices(t, l, 1)
	l.stop(t)
	if len(got) != 1 || len(got[0].Issues) != 2 {
		t.Fatalf("got %+v", got)
	}
	if old := got[0].Issues[0]; old.Class != "WasResolved" || old.Environment != "production" || !old.CameBack || !old.Reached {
		t.Errorf("got %+v", old)
	}
	if fresh := got[0].Issues[1]; fresh.Class != "Fresh" || fresh.Environment != "production" || fresh.CameBack || !fresh.Reached {
		t.Errorf("got %+v", fresh)
	}
}

// Killed while it upgrades, a database is either as before or whole.
func TestKilledWhileUpgrading(t *testing.T) {
	t.Parallel()
	data, err := os.ReadFile(version1)
	if err != nil {
		t.Fatal(err)
	}
	for round := range 20 {
		p := newPlace(t)
		if err := os.WriteFile(p.database, data, 0o600); err != nil {
			t.Fatal(err)
		}
		l := start(t, p)
		time.Sleep(time.Duration(round) * 2 * time.Millisecond)
		l.kill(t)
		store, err := db.Open(p.database)
		if err != nil {
			t.Fatal(err)
		}
		var check string
		var issues int
		if err := store.QueryRow("SELECT integrity_check, (SELECT count(*) FROM issues WHERE environments IS NULL) FROM pragma_integrity_check").Scan(&check, &issues); err != nil || check != "ok" || issues != 4 {
			t.Errorf("round %d: %s, %d issues, %v", round, check, issues, err)
		}
		store.Close()
	}
}
