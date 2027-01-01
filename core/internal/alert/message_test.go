package alert

import (
	"database/sql"
	"errors"
	"fmt"
	"strings"
	"testing"
	"testing/synctest"
	"time"
)

var (
	broken = Message{About: "backup", Title: "No backup was made", Text: "None.", Reason: "the storage is full"}
	works  = Message{About: "backup", Good: true, Title: "Backups work again", Text: "One."}
)

func (x *test) tell(m Message) {
	x.Helper()
	x.inTransaction(func(tx *sql.Tx) error { return x.Tell(x.Context(), tx, m) })
}

// heard checks the titles since the last call, and the number of issues of other notices.
func (x *test) heard(want ...string) {
	x.Helper()
	var got []string
	for _, n := range x.service.got {
		if n.Message != nil {
			got = append(got, n.Message.Title)
		} else {
			got = append(got, fmt.Sprint(len(n.Issues)))
		}
	}
	if strings.Join(got, "|") != strings.Join(want, "|") {
		x.Errorf("sent %q, want %q", got, want)
	}
	x.service.got = nil
}

// It is no issue, so what somebody chose about issues says nothing about it.
func TestAMessageGoesToAll(t *testing.T) {
	x := setUp(t)
	other := x.add("other")
	x.rule(Rules{News: BackOnly, Environments: []string{"production"}})
	x.tell(broken)
	x.counts(2, 0, 0)
	x.after(0)
	if got := x.service.got[0].Message; got.Link != "https://lens.test/backup" || got.Reason != broken.Reason || got.Good || got.Text != "None. This is from Lens at lens.test." || len(x.service.got[0].Issues) != 0 {
		t.Errorf("sent %+v", got)
	}
	x.heard("No backup was made")
	if n := len(x.services["other"].got); n != 1 {
		t.Errorf("the other one got %d", n)
	}
	x.remove(other)
	x.after(time.Hour)
	x.tell(works)
	x.after(0)
	x.after(time.Hour)
	x.heard("Backups work again")
	x.counts(0, 3, 0)
}

// Quiet hours hold it back. When all is good again by then, there is nothing to tell.
func TestAMessageInQuietHours(t *testing.T) {
	synctest.Test(t, func(t *testing.T) {
		x := setUp(t)
		x.rule(night)
		x.at("2027-01-05", "04:00")
		x.tell(broken)
		x.tell(broken) // a week later, if it was so long
		x.after(time.Hour)
		x.heard()
		x.counts(1, 0, 0)
		x.at("2027-01-05", "08:00")
		x.after(0)
		x.heard("No backup was made")

		x.at("2027-01-06", "04:00")
		x.tell(broken)
		x.tell(works)
		x.counts(0, 1, 0)
		x.at("2027-01-06", "08:00")
		x.after(0)
		x.heard()
		x.tell(works) // the one before was told
		x.after(time.Minute)
		x.heard("Backups work again")
	})
}

// Somebody heard that it is broken, so that it works again comes too, whatever waits by then.
func TestAReminderThatWaits(t *testing.T) {
	x := setUp(t)
	x.tell(broken)
	x.after(time.Hour)
	x.heard("No backup was made")
	again := broken
	again.Again = true
	x.tell(again)
	x.tell(again)
	x.tell(works)
	x.tell(broken) // and once more before anything was sent
	x.tell(works)
	x.counts(1, 1, 0)
	x.after(time.Hour)
	x.heard("Backups work again")

	x.tell(broken)
	x.after(time.Hour)
	x.tell(works)
	x.tell(broken)
	x.tell(works)
	x.after(time.Hour)
	x.heard("No backup was made", "Backups work again")

	x.tell(broken) // nobody heard this one, also not through the reminder
	x.tell(again)
	x.tell(works)
	x.counts(0, 4, 0)
}

// A dead service gets it later, once, also when another lensd goes on. The issues beside it are not lost.
func TestAMessageToADeadService(t *testing.T) {
	x := setUp(t)
	x.service.answer = func(Notice) error { return errors.New("dead") }
	x.note(1, 1000) // there is always room for a message
	x.tell(broken)
	x.counts(1001, 0, 0)
	x.after(0)
	x.Alerts = New(x.db, x.log, x.settings)
	x.service.answer, x.service.got = nil, nil
	for range 5 {
		x.after(time.Minute)
	}
	x.heard("No backup was made", "20")
	x.counts(0, 1001, 0)

	long := broken
	long.Reason = strings.Repeat("ä", 5000)
	x.tell(long)
	x.after(time.Minute)
	if n := len(x.service.got[0].Message.Reason); n > maxMessage+3 {
		t.Errorf("the reason has %d bytes", n)
	}
}
